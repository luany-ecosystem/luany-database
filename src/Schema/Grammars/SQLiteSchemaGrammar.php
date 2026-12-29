<?php

namespace Luany\Database\Schema\Grammars;

use Luany\Database\Schema\Blueprint;
use Luany\Database\Schema\ColumnDefinition;
use Luany\Database\Schema\TableRebuild;

final class SQLiteSchemaGrammar extends SchemaGrammar
{
    private const SAVEPOINT = 'luany_add_column';

    protected function type(ColumnDefinition $column): string
    {
        $o = $column->options;

        return match ($column->type) {
            'string', 'enum' => 'VARCHAR(' . (int) ($o['length'] ?? 255) . ')',
            'char'         => 'CHAR(' . (int) $o['length'] . ')',
            'text', 'longText', 'json' => 'TEXT',
            'uuid'         => 'CHAR(36)',
            'integer', 'bigInteger', 'smallInteger', 'tinyInteger', 'boolean' => 'INTEGER',
            'decimal'      => 'NUMERIC',
            'float', 'double' => 'REAL',
            'date'         => 'DATE',
            'dateTime', 'timestamp' => 'DATETIME',
            'time'         => 'TIME',
            'binary'       => 'BLOB',
            default        => throw new \InvalidArgumentException("Unknown column type [{$column->type}]."),
        };
    }

    /** SQLite requires exactly "INTEGER PRIMARY KEY" for rowid aliasing. */
    protected function autoIncrementColumn(ColumnDefinition $column): string
    {
        return $this->grammar->wrap($column->name) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
    }

    /**
     * SQLite refuses DEFAULT CURRENT_TIMESTAMP on a new column when the table
     * has rows. The column is added with a constant, the rows get the current
     * time, and the default is then changed in the stored definition, as
     * https://www.sqlite.org/lang_altertable.html describes for a DEFAULT. No
     * table is dropped, so nothing cascades to the child rows.
     */
    protected function addColumn(Blueprint $blueprint, ColumnDefinition $column): string
    {
        if (!$column->useCurrent || !$this->hasRows($blueprint->table)) {
            return parent::addColumn($blueprint, $column);
        }

        $table  = $this->table($blueprint->table);
        $name   = $this->grammar->wrap($column->name);
        $marker = $this->quote($this->quote('luany:current_timestamp')); // with its quotes
        $plain  = clone $column;
        $plain->useCurrent = false;
        $plain->hasDefault = true;
        $plain->default    = 'luany:current_timestamp';

        return implode(";\n", [
            'SAVEPOINT ' . self::SAVEPOINT,
            "ALTER TABLE {$table} ADD COLUMN " . $this->column($plain),
            "UPDATE {$table} SET {$name} = CURRENT_TIMESTAMP",
            'PRAGMA writable_schema = ON',
            "UPDATE sqlite_master SET sql = replace(sql, {$marker}, 'CURRENT_TIMESTAMP') WHERE type = 'table' AND lower(name) = lower({$this->quote($blueprint->table)})",
            'PRAGMA writable_schema = RESET',
            'RELEASE ' . self::SAVEPOINT,
        ]);
    }

    public function failed(): void
    {
        foreach (['PRAGMA writable_schema = OFF', 'ROLLBACK TO ' . self::SAVEPOINT, 'RELEASE ' . self::SAVEPOINT] as $sql) {
            try {
                $this->pdo->exec($sql);
            } catch (\PDOException) {
                // no savepoint open: another statement failed
            }
        }
    }

    private function hasRows(string $table): bool
    {
        try {
            return (bool) $this->pdo->query("SELECT EXISTS (SELECT 1 FROM {$this->table($table)})")->fetchColumn();
        } catch (\PDOException) {
            return false; // toSql() of a table that does not exist
        }
    }

    protected function compileDropIndex(Blueprint $blueprint, string $name): array
    {
        return ['DROP INDEX ' . $this->grammar->wrap($name)];
    }

    protected function compileDropForeign(Blueprint $blueprint, array $names): array
    {
        return [new TableRebuild($this->pdo, $blueprint->table, dropForeign: $names)];
    }

    protected function compileAddForeign(Blueprint $blueprint, array $keys): array
    {
        return [new TableRebuild($this->pdo, $blueprint->table, addForeign: array_map($this->foreignKey(...), $keys))];
    }

    protected function compileChange(Blueprint $blueprint, array $columns): array
    {
        $definitions = [];
        foreach ($columns as $column) {
            $definitions[$column->name] = $this->column($column);
        }

        return [new TableRebuild($this->pdo, $blueprint->table, columns: $definitions)];
    }
}
