<?php

namespace Luany\Database\Schema;

/**
 * Changes columns and foreign keys of a SQLite table, which ALTER TABLE cannot
 * do: a new table is made from the stored definition with the changes, the rows
 * are copied and it takes the place of the old one
 * (https://www.sqlite.org/lang_altertable.html#otheralter).
 *
 * Indexes, triggers, the AUTOINCREMENT counter and every part of the definition
 * that is not changed are kept. If anything fails, the table stays as it was.
 *
 * @internal
 */
final class TableRebuild
{
    private const NEW_TABLE = 'luany_rebuild';
    private const SAVEPOINT = 'luany_rebuild';

    /** One token: a string, a quoted name, a comment, a bracket, a comma or other text. */
    private const TOKEN = '~\'(?:[^\']++|\'\')*+\'|"(?:[^"]++|"")*+"|`(?:[^`]++|``)*+`|\[[^\]]*+\]|--[^\n]*+|/\*.*?\*/|[(),]|[^\'"`\[\-/(),]++|.~s';

    /** A balanced (…), strings included. */
    private const GROUP = '(\((?:[^()\'"]++|\'(?:[^\']++|\'\')*+\'|"(?:[^"]++|"")*+"|(?1))*+\))';

    /**
     * @param array<string, string> $columns column => its new definition
     * @param list<string>          $addForeign constraints to add
     * @param list<string>          $dropForeign names of the constraints to drop
     */
    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $table,
        private readonly array $columns = [],
        private readonly array $addForeign = [],
        private readonly array $dropForeign = [],
    ) {}

    public function run(): void
    {
        $enforced = $this->foreignKeysOn();
        if ($enforced) {
            // Dropping the old table deletes its rows, which would cascade to its children.
            $this->pdo->exec('PRAGMA foreign_keys = OFF'); // does nothing inside a transaction
            if ($this->foreignKeysOn() && $this->children() !== []) {
                throw new \LogicException(
                    "SQLite cannot change the table [{$this->table}] inside a transaction while other rows reference it: "
                    . 'do it in a migration, or outside the transaction.'
                );
            }
        }

        $legacy = (int) $this->pdo->query('PRAGMA legacy_alter_table')->fetchColumn();
        try {
            $before = $enforced ? $this->orphans() : [];
            $this->pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
            try {
                // Without it, the rename fails when a view uses the table.
                $this->pdo->exec('PRAGMA legacy_alter_table = ON');
                foreach ($this->statements() as $sql) {
                    $this->pdo->exec($sql);
                }
                if ($enforced) {
                    $this->checkOrphans($before);
                }
                $this->pdo->exec('RELEASE ' . self::SAVEPOINT);
            } catch (\Throwable $e) {
                $this->pdo->exec('ROLLBACK TO ' . self::SAVEPOINT);
                $this->pdo->exec('RELEASE ' . self::SAVEPOINT);
                throw $e;
            }
        } finally {
            $this->pdo->exec('PRAGMA legacy_alter_table = ' . $legacy);
            if ($enforced) {
                $this->pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /**
     * @return list<string>
     */
    public function statements(): array
    {
        $stored = $this->select("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND lower(name) = lower(?)", [$this->table])[0] ?? null;
        if ($stored === null) {
            throw new \InvalidArgumentException("Table [{$this->table}] does not exist.");
        }
        $table = self::quote((string) $stored['name']);
        $new   = self::quote(self::NEW_TABLE);

        $columns = [];
        foreach ($this->select('SELECT name, hidden FROM pragma_table_xinfo(?)', [$stored['name']]) as $column) {
            if ((int) $column['hidden'] === 0) { // not a generated column
                $columns[] = self::quote((string) $column['name']);
            }
        }
        $list = implode(', ', $columns);

        $statements = [
            $this->newDefinition((string) $stored['sql']),
            "INSERT INTO {$new} ({$list}) SELECT {$list} FROM {$table}",
        ];
        if (preg_match('/\bAUTOINCREMENT\b/i', (string) $stored['sql']) === 1) {
            // Ids of deleted rows must not be used again.
            $statements[] = 'DELETE FROM sqlite_sequence WHERE name = ' . $this->pdo->quote(self::NEW_TABLE);
            $statements[] = 'INSERT INTO sqlite_sequence (name, seq) SELECT ' . $this->pdo->quote(self::NEW_TABLE)
                . ', seq FROM sqlite_sequence WHERE name = ' . $this->pdo->quote((string) $stored['name']);
        }
        $statements[] = "DROP TABLE {$table}";
        $statements[] = "ALTER TABLE {$new} RENAME TO {$table}";

        $others = $this->select(
            "SELECT sql FROM sqlite_master WHERE type IN ('index', 'trigger') AND lower(tbl_name) = lower(?) AND sql IS NOT NULL ORDER BY rowid",
            [$this->table]
        );
        foreach ($others as $other) {
            $statements[] = (string) $other['sql'];
        }

        return $statements;
    }

    private function newDefinition(string $sql): string
    {
        [$parts, $options] = self::split($sql);
        $changes = [];
        foreach ($this->columns as $name => $definition) {
            $changes[strtolower($name)] = $definition;
        }
        $drops = array_flip(array_map('strtolower', $this->dropForeign));

        foreach ($parts as $i => $part) {
            [$name, $isConstraint] = self::nameOf($part);
            $key = strtolower($name);
            if ($isConstraint) {
                if (isset($drops[$key]) && preg_match('/\bFOREIGN\s+KEY\b/i', $part) === 1) {
                    unset($drops[$key], $parts[$i]);
                }
                continue;
            }
            if (isset($changes[$key])) {
                $parts[$i] = $changes[$key] . $this->kept($name, $part);
                unset($changes[$key]);
            }
        }
        if ($changes !== []) {
            throw new \InvalidArgumentException("Table [{$this->table}] has no column [" . array_key_first($changes) . '] to change.');
        }
        if ($drops !== []) {
            throw new \InvalidArgumentException("Table [{$this->table}] has no foreign key [" . array_key_first($drops) . '] to drop.');
        }

        return 'CREATE TABLE ' . self::quote(self::NEW_TABLE) . " (\n    "
            . implode(",\n    ", [...array_values($parts), ...$this->addForeign]) . "\n)" . $options;
    }

    /**
     * What a column written in raw SQL has and a new definition does not say.
     * The list of an enum() is part of the definition, so it is replaced.
     */
    private function kept(string $column, string $part): string
    {
        $words = preg_replace(['~\'(?:[^\']++|\'\')*+\'|"(?:[^"]++|"")*+"|`[^`]*+`|\[[^\]]*+\]~', '~' . self::GROUP . '~'], ' ', $part);
        $found = preg_match_all('~\bCHECK\s*' . self::GROUP . '~i', $part, $checks);
        if ($words === null || $found === false) {
            throw new \RuntimeException("The definition of [{$column}] in [{$this->table}] could not be read: " . preg_last_error_msg() . '. Nothing was changed.');
        }
        if (preg_match('/\b(PRIMARY\s+KEY|REFERENCES|GENERATED|AS)\b/i', $words, $m) === 1) {
            throw new \LogicException("The column [{$column}] of [{$this->table}] cannot be changed: it is defined with " . strtoupper($m[1]) . '. Recreate the table instead.');
        }

        $kept = preg_match('/\bUNIQUE\b/i', $words) === 1 ? ' UNIQUE' : '';
        if (preg_match('/\bCOLLATE\s+(\w+)/i', $words, $m) === 1) {
            $kept .= " COLLATE {$m[1]}";
        }
        foreach ($checks[1] as $check) {
            if (preg_match('~^\(\s*["`\[]?' . preg_quote($column, '~') . '["`\]]?\s+IN\s*' . self::GROUP . '\s*\)$~i', $check) !== 1) {
                $kept .= " CHECK {$check}";
            }
        }

        return $kept;
    }

    /**
     * @return array{list<string>, string} the columns and constraints, and what follows them
     */
    private static function split(string $sql): array
    {
        if (preg_match_all(self::TOKEN, $sql, $tokens) === false) {
            throw new \RuntimeException('The definition of the table could not be read: ' . preg_last_error_msg() . '.');
        }
        $parts = [];
        $part  = '';
        $depth = 0;
        $end   = null;

        foreach ($tokens[0] as $token) {
            if ($end !== null) {
                $end .= $token;
                continue;
            }
            if (str_starts_with($token, '--') || str_starts_with($token, '/*')) {
                $token = ' ';
            }
            if ($token === '(' && $depth++ === 0) {
                $part = ''; // drops CREATE TABLE and the name
                continue;
            }
            if ($token === ')' && --$depth === 0) {
                $parts[] = trim($part);
                $end     = '';
                continue;
            }
            if ($token === ',' && $depth === 1) {
                $parts[] = trim($part);
                $part    = '';
                continue;
            }
            $part .= $token;
        }
        if ($end === null || preg_match('/^\s*CREATE\s+VIRTUAL\b/i', $sql) === 1) {
            throw new \LogicException('This SQLite table cannot be changed: its definition is not a plain CREATE TABLE.');
        }

        return [$parts, $end];
    }

    /**
     * @return array{string, bool} the name of the column or constraint, and whether it is a constraint
     */
    private static function nameOf(string $part): array
    {
        $name = '("(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^\]]*\]|[^\s("`\[]+)';
        if (preg_match('/^CONSTRAINT\s*' . $name . '/i', $part, $m) === 1) {
            return [self::unquote($m[1]), true];
        }
        if (preg_match('/^(PRIMARY|UNIQUE|CHECK|FOREIGN)\b/i', $part) === 1) {
            return ['', true];
        }

        return [preg_match('/^' . $name . '/', $part, $m) === 1 ? self::unquote($m[1]) : '', false];
    }

    private static function unquote(string $name): string
    {
        return match ($name[0]) {
            '"'     => str_replace('""', '"', substr($name, 1, -1)),
            '`'     => str_replace('``', '`', substr($name, 1, -1)),
            '['     => substr($name, 1, -1),
            default => $name,
        };
    }

    private static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private function foreignKeysOn(): bool
    {
        return (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    }

    /**
     * @return list<string> the tables with a foreign key to this one, itself included
     */
    private function children(): array
    {
        return array_column($this->select(
            "SELECT DISTINCT m.name FROM sqlite_master m, pragma_foreign_key_list(m.name) f WHERE m.type = 'table' AND lower(f.\"table\") = lower(?)",
            [$this->table]
        ), 'name');
    }

    /**
     * Rows that reference a missing row, by table. Null when SQLite cannot tell,
     * because the referenced column has no unique index.
     *
     * @return array<string, int|null>
     */
    private function orphans(): array
    {
        $orphans = [];
        foreach (array_unique([$this->table, ...$this->children()]) as $table) {
            try {
                $orphans[$table] = count($this->select('SELECT 1 FROM pragma_foreign_key_check(?)', [$table]));
            } catch (\PDOException $e) {
                if (!str_contains($e->getMessage(), 'foreign key mismatch')) {
                    throw $e;
                }
                $orphans[$table] = null;
            }
        }

        return $orphans;
    }

    /**
     * @param array<string, int|null> $before
     */
    private function checkOrphans(array $before): void
    {
        foreach ($this->orphans() as $table => $count) {
            $old = $before[$table] ?? null;
            if ($count === null && $old !== null) {
                throw new \RuntimeException("A foreign key of [{$table}] references a column without a unique index. Nothing was changed.");
            }
            if ($count !== null && $old !== null && $count > $old) {
                throw new \RuntimeException(($count - $old) . " row(s) of [{$table}] reference a missing row. Nothing was changed.");
            }
        }
    }

    /**
     * @param list<mixed> $bindings
     * @return list<array<string, mixed>>
     */
    private function select(string $sql, array $bindings): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
