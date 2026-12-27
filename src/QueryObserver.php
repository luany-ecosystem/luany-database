<?php

namespace Luany\Database;

/**
 * Sees every statement a Connection runs: Connection::observe($observer).
 *
 * querying() runs before the statement and queried() after it succeeds; a
 * failed statement only gets querying(). luany/framework's page cache uses it
 * to record what a page read and to invalidate what a write changed.
 */
interface QueryObserver
{
    /** @param array<int|string, mixed> $bindings */
    public function querying(string $sql, array $bindings, Connection $connection): void;

    /** @param array<int|string, mixed> $bindings */
    public function queried(string $sql, array $bindings, Connection $connection): void;
}
