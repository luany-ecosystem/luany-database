<?php

namespace Luany\Database\Cache;

/**
 * Reads a SQL statement and tells which tables (and rows) it reads or writes.
 *
 *   SqlDependencies::analyse('SELECT * FROM "posts" WHERE "id" = ? LIMIT 1', [42])
 *     → reads [row:posts:42, rows:posts]
 *   SqlDependencies::analyse('UPDATE "posts" SET "title" = ? WHERE "id" = ?', ['Hi', 42])
 *     → invalidates [table:posts, row:posts:42]
 *
 * Any statement works, not only the ones QueryBuilder writes: string literals and
 * comments are skipped, subqueries and joins are followed, and a table that is
 * mentioned anywhere is a dependency. When in doubt it chooses the wider tag;
 * a statement it cannot analyse (DDL, CALL, MERGE…) invalidates everything.
 *
 * Row tags need the key column to be "id" (the ORM default); other keys fall
 * back to table tags.
 */
final class SqlDependencies
{
    private const TOKENS = <<<'REGEX'
        ~
          (?<skip> --[^\n]* | /\*.*?\*/ | \s+ )
        | (?<string> '(?:[^']|'')*' | \$(?<dq>[A-Za-z_]*)\$.*?\$\k<dq>\$ )
        | (?<ident> "(?:[^"]|"")*" | `(?:[^`]|``)*` | \[[^\]]*\] )
        | (?<sym2> :: | <> | != | <= | >= | \|\| )
        | (?<param> \? )
        | (?<named> :[A-Za-z_]\w* | \$\d+ )
        | (?<num> \d+(?:\.\d+)? )
        | (?<word> [A-Za-z_][A-Za-z0-9_$]* )
        | (?<sym> . )
        ~xs
        REGEX;

    /** Words that end a table reference or a WHERE clause. */
    private const KEYWORDS = [
        'where', 'join', 'inner', 'left', 'right', 'full', 'cross', 'natural', 'outer', 'on', 'using',
        'group', 'order', 'limit', 'offset', 'having', 'union', 'intersect', 'except', 'set', 'values',
        'select', 'for', 'window', 'returning', 'lateral', 'straight_join', 'fetch', 'of', 'nowait', 'skip',
        'as', 'default', 'only', 'with', 'partition', 'force', 'ignore', 'use', 'index', 'key', 'from', 'into',
    ];

    private const WHERE_END = [
        'group', 'order', 'limit', 'offset', 'having', 'for', 'union', 'intersect', 'except',
        'returning', 'window', 'fetch', 'on',
    ];

    private const NEUTRAL = [
        'begin', 'start', 'commit', 'rollback', 'savepoint', 'release', 'set', 'show', 'explain',
        'describe', 'desc', 'pragma', 'lock', 'unlock', 'use',
    ];

    private const MEMO_SIZE = 512;

    /** @var array<string, array<string, mixed>> statement text → structure, without the bindings */
    private static array $memo = [];

    /** @param array<int|string, mixed> $bindings */
    public static function analyse(string $sql, array $bindings = []): Dependencies
    {
        // cursor(stream: true) on PostgreSQL: what it reads is in the SELECT.
        $sql = (string) preg_replace('/^DECLARE \w+ NO SCROLL CURSOR FOR (?=SELECT\b)/', '', $sql);

        $shape = self::$memo[$sql] ??= self::shape($sql);
        if (count(self::$memo) > self::MEMO_SIZE) {
            self::$memo = [$sql => $shape];
        }

        $keys = static function (?array $ordinals) use ($bindings): ?array {
            if ($ordinals === null || !array_is_list($bindings)) {
                return null;
            }
            $keys = [];
            foreach ($ordinals as $i) {
                $value = $bindings[$i] ?? null;
                if (is_int($value) || (is_string($value) && $value !== '' && strlen($value) <= 64)) {
                    $keys[] = (string) $value;
                    continue;
                }
                return null;
            }
            return $keys;
        };

        switch ($shape['kind']) {
            case 'read':
                $reads = [];
                $rowKeys = $keys($shape['rowParams']);
                foreach ($shape['tables'] as $table) {
                    if ($rowKeys !== null && $table === $shape['rowTable']) {
                        foreach ($rowKeys as $key) {
                            $reads[] = Dependencies::row($table, $key);
                        }
                        $reads[] = Dependencies::rows($table);
                        continue;
                    }
                    $reads[] = Dependencies::table($table);
                }
                return new Dependencies(reads: array_values(array_unique($reads)));

            case 'write':
                $tags = [];
                $rowKeys = $keys($shape['rowParams']);
                $insertedInto = null;
                foreach ($shape['tables'] as $table) {
                    $tags[] = Dependencies::table($table);
                    if ($shape['insertOnly'] && $table === $shape['rowTable']) {
                        // A new row changes listings and the pages that looked its key up
                        // before it existed — not the pages of other rows.
                        if ($shape['rowParams'] === []) {
                            $insertedInto = $table; // key known after the insert
                        } elseif ($rowKeys !== null) {
                            foreach ($rowKeys as $key) {
                                $tags[] = Dependencies::row($table, $key);
                            }
                        } else {
                            $tags[] = Dependencies::rows($table);
                        }
                        continue;
                    }
                    if ($rowKeys !== null && $table === $shape['rowTable']) {
                        foreach ($rowKeys as $key) {
                            $tags[] = Dependencies::row($table, $key);
                        }
                        continue;
                    }
                    $tags[] = Dependencies::rows($table);
                }
                return new Dependencies(invalidates: array_values(array_unique($tags)), writes: true, insertedInto: $insertedInto);

            case 'neutral':
                return new Dependencies();

            default:
                return new Dependencies(invalidates: [Dependencies::EVERYTHING], writes: true, tracked: false);
        }
    }

    /** Forget the remembered statements (tests). */
    public static function flush(): void
    {
        self::$memo = [];
    }

    /**
     * The structure of a statement: its kind, the tables it touches and, when it
     * reads or writes rows by key, which bindings hold the keys.
     *
     * @return array{kind: string, tables: array<int, string>, rowTable: ?string, rowParams: ?array<int, int>, insertOnly: bool}
     */
    private static function shape(string $sql): array
    {
        $tokens = self::tokens($sql);
        $unknown = ['kind' => 'unknown', 'tables' => [], 'rowTable' => null, 'rowParams' => null, 'insertOnly' => false];
        if ($tokens === null || $tokens === []) {
            return $tokens === [] ? ['kind' => 'neutral'] + $unknown : $unknown;
        }

        $first = null;
        foreach ($tokens as $t) {
            if ($t[0] === 'word') {
                $first = $t[1];
                break;
            }
        }
        $kind = $first;
        if ($first === 'with') {
            $kind = null;
            foreach ($tokens as $t) {
                if ($t[0] === 'word' && $t[2] === 0 && in_array($t[1], ['select', 'insert', 'update', 'delete', 'replace'], true)) {
                    $kind = $t[1];
                    break;
                }
            }
        }

        if ($kind === null) {
            return $unknown;
        }
        if (in_array($kind, self::NEUTRAL, true)) {
            return ['kind' => 'neutral'] + $unknown;
        }

        $refs = self::tableReferences($tokens);
        $tables = array_values(array_unique(array_column($refs, 'table')));
        $named = false;
        foreach ($tokens as $t) {
            $named = $named || $t[0] === 'named';
        }

        if ($kind === 'select' || $kind === 'values' || $kind === 'table') {
            if (self::modifiesData($tokens)) {
                return $unknown; // e.g. WITH x AS (DELETE … RETURNING *) SELECT …
            }
            $shape = ['kind' => 'read', 'tables' => $tables, 'rowTable' => null, 'rowParams' => null, 'insertOnly' => false];
            $top = array_values(array_filter($refs, static fn (array $r): bool => $r['depth'] === 0));
            if (!$named && count($top) === 1 && !self::hasTopLevel($tokens, ['join', 'union', 'intersect', 'except'])) {
                $params = self::keyCondition($tokens, self::topLevelWhere($tokens));
                if ($params !== null) {
                    $shape['rowTable'] = $top[0]['table'];
                    $shape['rowParams'] = $params;
                }
            }
            return $shape;
        }

        if ($kind === 'insert' || $kind === 'replace') {
            $target = null;
            foreach ($refs as $r) {
                if ($r['keyword'] === 'into' && $r['depth'] === 0) {
                    $target = $r['table'];
                    break;
                }
            }
            if ($target === null) {
                return $unknown;
            }
            // INSERT … SELECT reads other tables, but only the target is written.
            $upsert = $kind === 'replace' || self::hasTopLevel($tokens, ['conflict', 'duplicate']);
            return ['kind' => 'write', 'tables' => [$target], 'rowTable' => $target,
                'rowParams' => $upsert || $named ? null : self::insertedKey($tokens), 'insertOnly' => !$upsert];
        }

        if ($kind === 'update' || $kind === 'delete') {
            $top = array_values(array_filter($refs, static fn (array $r): bool => $r['depth'] === 0));
            if ($top === []) {
                return $unknown;
            }
            // Every table named at the top level may be written (UPDATE a JOIN b SET b.x…).
            $written = array_values(array_unique(array_column($top, 'table')));
            $shape = ['kind' => 'write', 'tables' => $written, 'rowTable' => null, 'rowParams' => null, 'insertOnly' => false];
            if (!$named && count($written) === 1 && !self::hasTopLevel($tokens, ['join', 'using'])) {
                $params = self::keyCondition($tokens, self::topLevelWhere($tokens));
                if ($params !== null) {
                    $shape['rowTable'] = $written[0];
                    $shape['rowParams'] = $params;
                }
            }
            return $shape;
        }

        return $unknown;
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: int}>|null [type, value, depth]; words lower-cased
     */
    private static function tokens(string $sql): ?array
    {
        if (preg_match_all(self::TOKENS, $sql, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            return null;
        }

        $tokens = [];
        $depth = 0;
        foreach ($matches as $m) {
            if ($m['skip'] !== null || $m['string'] !== null) {
                continue;
            }
            if ($m['ident'] !== null) {
                $tokens[] = ['ident', strtolower(substr($m['ident'], 1, -1)), $depth];
            } elseif ($m['word'] !== null) {
                $tokens[] = ['word', strtolower($m['word']), $depth];
            } elseif ($m['param'] !== null) {
                $tokens[] = ['param', '?', $depth];
            } elseif ($m['named'] !== null) {
                $tokens[] = ['named', $m['named'], $depth];
            } elseif ($m['num'] !== null) {
                $tokens[] = ['num', $m['num'], $depth];
            } else {
                $sym = $m['sym2'] ?? (string) $m['sym'];
                if ($sym === ')') {
                    $depth = max(0, $depth - 1);
                }
                $tokens[] = ['sym', $sym, $depth];
                if ($sym === '(') {
                    $depth++;
                }
            }
        }

        return $tokens;
    }

    /**
     * Tables after FROM, JOIN, INTO, UPDATE and USING, at any depth.
     *
     * @param array<int, array{0: string, 1: string, 2: int}> $tokens
     * @return array<int, array{table: string, depth: int, keyword: string}>
     */
    private static function tableReferences(array $tokens): array
    {
        $refs = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            [$type, $value, $depth] = $tokens[$i];
            if ($type !== 'word' || !in_array($value, ['from', 'join', 'into', 'update', 'using'], true)) {
                continue;
            }
            $previous = $tokens[$i - 1][1] ?? '';
            if ($value === 'update' && in_array($previous, ['for', 'key', 'do'], true)) {
                continue; // FOR UPDATE, ON DUPLICATE KEY UPDATE, DO UPDATE
            }

            $j = $i + 1;
            do {
                while (isset($tokens[$j]) && $tokens[$j][0] === 'word' && in_array($tokens[$j][1], ['only', 'lateral', 'ignore', 'low_priority', 'quick'], true)) {
                    $j++;
                }
                [$name, $j] = self::qualifiedName($tokens, $j);
                if ($name === null) {
                    break;
                }
                if (($tokens[$j][1] ?? '') === '(' && $value !== 'into') {
                    break; // a function: FROM json_each(…); after INTO it is the column list
                }
                $refs[] = ['table' => $name, 'depth' => $depth, 'keyword' => $value];
                // Skip an alias: AS x, or a bare name that is not a keyword.
                if (($tokens[$j][1] ?? '') === 'as') {
                    $j += 2;
                } elseif (isset($tokens[$j]) && in_array($tokens[$j][0], ['word', 'ident'], true)
                    && !($tokens[$j][0] === 'word' && in_array($tokens[$j][1], self::KEYWORDS, true))) {
                    $j++;
                }
                $more = $value === 'from' || $value === 'using' || $value === 'update';
                $comma = $more && ($tokens[$j][1] ?? '') === ',' && $tokens[$j][0] === 'sym';
                $j++;
            } while ($comma);
        }

        return $refs;
    }

    /**
     * A table name, possibly schema-qualified (only the last part is kept).
     *
     * @param array<int, array{0: string, 1: string, 2: int}> $tokens
     * @return array{0: ?string, 1: int} [name, index after it]
     */
    private static function qualifiedName(array $tokens, int $j): array
    {
        $name = null;
        while (isset($tokens[$j])) {
            [$type, $value] = $tokens[$j];
            $isName = $type === 'ident' || ($type === 'word' && !in_array($value, self::KEYWORDS, true));
            if (!$isName) {
                break;
            }
            $name = $value;
            $j++;
            if (($tokens[$j][1] ?? '') !== '.' || ($tokens[$j][0] ?? '') !== 'sym') {
                break;
            }
            $j++;
        }

        return [$name, $j];
    }

    /**
     * The tokens of the top-level WHERE clause, or null when there is none.
     *
     * @param array<int, array{0: string, 1: string, 2: int}> $tokens
     * @return array<int, int>|null token indexes
     */
    private static function topLevelWhere(array $tokens): ?array
    {
        $start = null;
        foreach ($tokens as $i => $t) {
            if ($t[0] === 'word' && $t[1] === 'where' && $t[2] === 0) {
                $start = $i + 1;
                break;
            }
        }
        if ($start === null) {
            return null;
        }

        $indexes = [];
        for ($i = $start, $n = count($tokens); $i < $n; $i++) {
            [$type, $value, $depth] = $tokens[$i];
            if ($depth === 0 && (($type === 'word' && in_array($value, self::WHERE_END, true)) || ($type === 'sym' && $value === ';'))) {
                break;
            }
            $indexes[] = $i;
        }

        return $indexes;
    }

    /**
     * When the WHERE clause selects rows by key only — `id = ?` or `id IN (?, …)`,
     * plus any `col IS [NOT] NULL` (soft deletes) — the ordinals of the bindings
     * holding the keys. Anything else (OR, other filters, subqueries): null.
     *
     * @param array<int, array{0: string, 1: string, 2: int}> $tokens
     * @param array<int, int>|null $where
     * @return array<int, int>|null
     */
    private static function keyCondition(array $tokens, ?array $where): ?array
    {
        if ($where === null || $where === []) {
            return null;
        }

        // ordinal of each ? in the whole statement
        $ordinal = [];
        $count = 0;
        foreach ($tokens as $i => $t) {
            if ($t[0] === 'param') {
                $ordinal[$i] = $count++;
            }
        }

        $conditions = [[]];
        foreach ($where as $i) {
            [$type, $value, $depth] = $tokens[$i];
            if ($depth === 0 && $type === 'word' && $value === 'or') {
                return null;
            }
            if ($depth === 0 && $type === 'word' && $value === 'and') {
                $conditions[] = [];
                continue;
            }
            $conditions[count($conditions) - 1][] = $i;
        }

        $params = null;
        foreach ($conditions as $condition) {
            $c = array_map(static fn (int $i): array => $tokens[$i], $condition);
            // column reference: name ( . name )*
            $k = 0;
            $column = null;
            while (isset($c[$k]) && in_array($c[$k][0], ['word', 'ident'], true)) {
                $column = $c[$k][1];
                $k++;
                if (($c[$k][1] ?? '') === '.' && $c[$k][0] === 'sym') {
                    $k++;
                    continue;
                }
                break;
            }
            if ($column === null) {
                return null;
            }
            $rest = array_map(static fn (array $t): string => $t[0] === 'param' ? '?' : $t[1], array_slice($c, $k));

            if ($rest === ['is', 'null'] || $rest === ['is', 'not', 'null']) {
                continue;
            }
            if ($column !== 'id' || $params !== null) {
                return null;
            }
            if ($rest === ['=', '?']) {
                $params = [$ordinal[$condition[$k + 1]]];
                continue;
            }
            // id IN ( ? , ? … )
            if (count($rest) >= 4 && $rest[0] === 'in' && $rest[1] === '(' && end($rest) === ')') {
                $inner = array_slice($rest, 2, -1);
                $found = [];
                foreach ($inner as $p => $piece) {
                    if ($p % 2 === 0 ? $piece !== '?' : $piece !== ',') {
                        return null;
                    }
                    if ($piece === '?') {
                        $found[] = $ordinal[$condition[$k + 2 + $p]];
                    }
                }
                if ($found === [] || count($inner) % 2 === 0) {
                    return null;
                }
                $params = $found;
                continue;
            }
            return null;
        }

        return $params;
    }

    /**
     * For a one-row INSERT … (cols) VALUES (…): [] when the key column is not
     * given (the database picks it), [ordinal] when "id" is bound to a ?, and
     * null for anything else (several rows, INSERT … SELECT, DEFAULT VALUES).
     *
     * @param array<int, array{0: string, 1: string, 2: int}> $tokens
     * @return array<int, int>|null
     */
    private static function insertedKey(array $tokens): ?array
    {
        $n = count($tokens);
        $i = 0;
        while ($i < $n && !($tokens[$i][0] === 'word' && $tokens[$i][1] === 'into')) {
            $i++;
        }
        // skip the table name
        [, $i] = self::qualifiedName($tokens, $i + 1);

        $columns = [];
        if (($tokens[$i][1] ?? '') === '(') {
            for ($i++; $i < $n && $tokens[$i][1] !== ')'; $i++) {
                if (in_array($tokens[$i][0], ['word', 'ident'], true)) {
                    $columns[] = $tokens[$i][1];
                }
            }
            $i++;
        }
        if (!(($tokens[$i][0] ?? '') === 'word' && in_array($tokens[$i][1], ['values', 'value'], true)) || ($tokens[$i + 1][1] ?? '') !== '(') {
            return null;
        }

        // exactly one tuple, then the end (or RETURNING)
        $ordinal = 0;
        foreach ($tokens as $k => $t) {
            if ($k >= $i) {
                break;
            }
            $ordinal += $t[0] === 'param' ? 1 : 0;
        }
        // One tuple: each comma-separated value at depth 1 is a group of tokens.
        $groups = [];
        $depth = 0;
        $closed = false;
        for ($j = $i + 1; $j < $n; $j++) {
            [$type, $value] = $tokens[$j];
            if ($closed) {
                if ($type === 'word' && $value === 'returning') {
                    break;
                }
                return null; // another tuple, ON CONFLICT, …
            }
            if ($type === 'sym' && $value === '(') {
                $depth++;
                if ($depth === 1) {
                    $groups = [[]];
                    continue;
                }
            } elseif ($type === 'sym' && $value === ')') {
                $depth--;
                if ($depth === 0) {
                    $closed = true;
                    continue;
                }
            } elseif ($depth === 1 && $type === 'sym' && $value === ',') {
                $groups[] = [];
                continue;
            }
            $groups[count($groups) - 1][] = $type === 'param' ? $ordinal++ : null;
        }
        if (!$closed) {
            return null;
        }

        $position = array_search('id', $columns, true);
        if ($position === false) {
            return [];
        }
        $group = $groups[$position] ?? null;

        return $group !== null && count($group) === 1 && is_int($group[0]) ? [$group[0]] : null;
    }

    /** @param array<int, array{0: string, 1: string, 2: int}> $tokens */
    private static function modifiesData(array $tokens): bool
    {
        foreach ($tokens as $i => $t) {
            if ($t[0] !== 'word') {
                continue;
            }
            if (in_array($t[1], ['insert', 'delete', 'merge', 'truncate', 'replace'], true)
                && ($tokens[$i + 1][1] ?? '') !== '(') {
                return true; // REPLACE(...) and friends are functions
            }
            if ($t[1] === 'update' && !in_array($tokens[$i - 1][1] ?? '', ['for', 'key', 'do'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: int}> $tokens
     * @param array<int, string> $words
     */
    private static function hasTopLevel(array $tokens, array $words): bool
    {
        foreach ($tokens as $t) {
            if ($t[0] === 'word' && $t[2] === 0 && in_array($t[1], $words, true)) {
                return true;
            }
        }

        return false;
    }
}
