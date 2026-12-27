<?php

namespace Luany\Database\Cache;

/**
 * What one SQL statement reads and what it changes, as cache tags.
 *
 *   table:{name}       the table as a whole: listings, counts, joins, any filter
 *   row:{name}:{id}    one row, read by its key (WHERE id = ? / id IN (…))
 *   rows:{name}        every row of the table: bumped by writes that are not by key
 *   *                  everything: statements that cannot be analysed (DDL, CALL…)
 *
 * A page that read row:posts:42 also depends on rows:posts, so an UPDATE
 * without a key still reaches it. Writes return the tags to invalidate.
 */
final class Dependencies
{
    public const EVERYTHING = '*';

    /**
     * @param array<int, string> $reads       tags the statement read
     * @param array<int, string> $invalidates tags the statement may have changed
     * @param bool               $writes      true for INSERT, UPDATE, DELETE and unknown statements
     * @param bool               $tracked     false when the statement could not be analysed
     * @param string|null        $insertedInto a one-row INSERT without an explicit key: the new
     *                                         row's key is the connection's lastInsertId(), and
     *                                         row:{table}:{that id} must be invalidated too (a
     *                                         page may have looked that key up before it existed)
     */
    public function __construct(
        public readonly array $reads = [],
        public readonly array $invalidates = [],
        public readonly bool $writes = false,
        public readonly bool $tracked = true,
        public readonly ?string $insertedInto = null,
    ) {}

    /**
     * The tags to invalidate once the statement ran, with the new row's key
     * when it is known only now (one-row INSERT). Without a key, every row.
     *
     * @return array<int, string>
     */
    public function invalidatesAfter(?string $lastInsertId): array
    {
        if ($this->insertedInto === null) {
            return $this->invalidates;
        }
        $tag = $lastInsertId !== null && $lastInsertId !== '' && $lastInsertId !== '0'
            ? self::row($this->insertedInto, $lastInsertId)
            : self::rows($this->insertedInto);

        return array_values(array_unique([...$this->invalidates, $tag]));
    }

    public static function table(string $table): string
    {
        return 'table:' . self::name($table);
    }

    public static function row(string $table, int|string $key): string
    {
        return 'row:' . self::name($table) . ':' . $key;
    }

    public static function rows(string $table): string
    {
        return 'rows:' . self::name($table);
    }

    /** Table names are compared lower-case: two spellings only cost an extra invalidation. */
    public static function name(string $table): string
    {
        return strtolower($table);
    }
}
