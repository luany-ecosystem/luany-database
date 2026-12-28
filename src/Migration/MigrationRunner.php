<?php

namespace Luany\Database\Migration;

/**
 * MigrationRunner
 *
 * Executes pending migrations and handles rollbacks.
 * Pure engine — knows nothing about CLI, HTTP, or the framework.
 * Reports progress via an optional output callback.
 *
 * The CLI MigrateCommand calls this class directly.
 *
 * Usage:
 *   $runner = new MigrationRunner($pdo, '/path/to/database/migrations');
 *   $runner->run(function (string $name, string $status) {
 *       echo "  [{$status}] {$name}\n";
 *   });
 */
class MigrationRunner
{
    private MigrationRepository $repository;

    /**
     * Loaded migration instances keyed by real file path. Static because a
     * file can only be required once per process (require_once).
     *
     * @var array<string, Migration>
     */
    private static array $instances = [];

    public function __construct(
        private \PDO $pdo,
        private string $migrationsPath
    ) {
        $this->repository = new MigrationRepository($pdo);
    }

    /**
     * Run all pending migrations.
     *
     * @param callable|null $output  fn(string $name, string $status): void
     * @return int  Number of migrations run
     */
    public function run(?callable $output = null): int
    {
        return $this->locked(function () use ($output): int {
            $this->repository->ensureTable();

            $ran     = $this->repository->getRan();
            $files   = $this->getFiles();
            $pending = array_filter($files, fn($f) => !in_array($this->nameFromFile($f), $ran, true));

            if (empty($pending)) {
                $output && $output('', 'nothing');
                return 0;
            }

            $batch = $this->repository->getLastBatch() + 1;
            $count = 0;

            foreach ($pending as $file) {
                $name      = $this->nameFromFile($file);
                $migration = $this->resolve($file);

                $this->runInTransaction(function () use ($migration, $name, $batch): void {
                    $migration->up($this->pdo);
                    $this->repository->record($name, $batch);
                });

                $output && $output($name, 'migrated');
                $count++;
            }

            return $count;
        });
    }

    /**
     * Roll back the last batch of migrations ($steps batches).
     *
     * @param callable|null $output  fn(string $name, string $status): void
     * @param int           $steps   Number of batches (see rollbackLast() for migrations)
     * @return int  Number of migrations rolled back
     */
    public function rollback(?callable $output = null, int $steps = 1): int
    {
        return $this->locked(function () use ($output, $steps): int {
            $this->repository->ensureTable();

            $count = 0;

            for ($i = 0; $i < max(1, $steps); $i++) {
                $lastBatch = $this->repository->getLastBatch();

                if ($lastBatch === 0) {
                    break;
                }

                foreach ($this->repository->getBatch($lastBatch) as $name) {
                    $this->rollbackOne($name, $output);
                    $count++;
                }
            }

            if ($count === 0) {
                $output && $output('', 'nothing');
            }

            return $count;
        });
    }

    /**
     * Roll back the last $migrations migrations, newest first, regardless
     * of batches (e.g. `migrate:rollback --step=2`).
     *
     * @param callable|null $output  fn(string $name, string $status): void
     * @return int  Number of migrations rolled back
     * @throws \InvalidArgumentException When $migrations < 1
     */
    public function rollbackLast(int $migrations, ?callable $output = null): int
    {
        return $this->locked(function () use ($migrations, $output): int {
            if ($migrations < 1) {
                throw new \InvalidArgumentException('The number of migrations to roll back must be at least 1.');
            }

            $this->repository->ensureTable();

            $count = 0;
            foreach ($this->repository->getLast($migrations) as $name) {
                $this->rollbackOne($name, $output);
                $count++;
            }

            if ($count === 0) {
                $output && $output('', 'nothing');
            }

            return $count;
        });
    }

    private function rollbackOne(string $name, ?callable $output): void
    {
        $file = $this->migrationsPath . '/' . $name . '.php';

        if (!file_exists($file)) {
            throw new \RuntimeException(
                "Migration file not found for rollback: [{$file}]."
            );
        }

        $migration = $this->resolve($file);

        $this->runInTransaction(function () use ($migration, $name): void {
            $migration->down($this->pdo);
            $this->repository->delete($name);
        });

        $output && $output($name, 'rolled back');
    }

    /**
     * Roll back every batch that has run.
     */
    public function reset(?callable $output = null): int
    {
        $this->repository->ensureTable();
        return $this->rollback($output, PHP_INT_MAX);
    }

    /**
     * Return pending migration names without running them.
     *
     * @return string[]
     */
    public function pending(): array
    {
        $this->repository->ensureTable();
        $ran   = $this->repository->getRan();
        $files = $this->getFiles();
        return array_values(array_map(
            fn($f) => $this->nameFromFile($f),
            array_filter($files, fn($f) => !in_array($this->nameFromFile($f), $ran, true))
        ));
    }

    /**
     * Return the status of all migrations — ran or pending.
     *
     * @return array<int, array{name: string, ran: bool, batch: int|null}>
     */
    public function status(): array
    {
        $this->repository->ensureTable();

        $ran    = $this->repository->getRan();
        $files  = $this->getFiles();
        $result = [];

        // Build a map of name → batch from the repository
        $batches = $this->repository->getBatches();

        foreach ($files as $file) {
            $name      = $this->nameFromFile($file);
            $hasRun    = in_array($name, $ran, true);
            $result[]  = [
                'name'  => $name,
                'ran'   => $hasRun,
                'batch' => $hasRun ? ($batches[$name] ?? null) : null,
            ];
        }

        return $result;
    }

    /**
     * Drop all user tables from the database.
     * Used by migrate:fresh — wipes the schema before re-running all migrations.
     */
    public function dropAll(\PDO $pdo): void
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        $tables = match ($driver) {
            // sqlite_sequence & co. are internal and cannot be dropped.
            'sqlite' => $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")
                            ->fetchAll(\PDO::FETCH_COLUMN),
            'pgsql'  => $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = current_schema()")
                            ->fetchAll(\PDO::FETCH_COLUMN),
            default  => $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN),
        };

        $views = match ($driver) {
            'sqlite' => "SELECT name FROM sqlite_master WHERE type = 'view'",
            'pgsql'  => 'SELECT viewname FROM pg_views WHERE schemaname = current_schema()',
            default  => 'SELECT table_name FROM information_schema.views WHERE table_schema = DATABASE()',
        };
        // Names that come from the database are quoted, not validated: `my-table` is a table too.
        $q     = $driver === 'pgsql' ? '"' : '`';
        $quote = static fn (string $name): string => $q . str_replace($q, $q . $q, $name) . $q;

        $views  = $pdo->query($views)->fetchAll(\PDO::FETCH_COLUMN);
        $tables = array_diff($tables, $views); // SHOW TABLES lists views as well
        foreach ($views as $view) {
            $pdo->exec('DROP VIEW IF EXISTS ' . $quote((string) $view) . ($driver === 'pgsql' ? ' CASCADE' : ''));
        }

        if (empty($tables)) {
            return;
        }

        if ($driver === 'mysql') {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        } elseif ($driver === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = OFF');
        }

        try {
            foreach ($tables as $table) {
                $suffix = $driver === 'pgsql' ? ' CASCADE' : '';
                $pdo->exec('DROP TABLE IF EXISTS ' . $quote((string) $table) . $suffix);
            }
        } finally {
            if ($driver === 'mysql') {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            } elseif ($driver === 'sqlite') {
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Return all .php migration files sorted by filename (= chronological order).
     *
     * @return string[]
     */
    private function getFiles(): array
    {
        if (!is_dir($this->migrationsPath)) {
            return [];
        }
        $files = glob($this->migrationsPath . '/*.php') ?: [];
        sort($files);
        return $files;
    }

    /**
     * Derive the migration name from a full file path.
     * e.g. /path/to/2026_01_01_000000_create_users_table.php
     *   →  2026_01_01_000000_create_users_table
     */
    private function nameFromFile(string $file): string
    {
        return basename($file, '.php');
    }

    /**
     * Convert a migration filename to a class name.
     * e.g. 2026_01_01_000000_create_users_table → CreateUsersTable
     *
     * Strips every leading all-digit segment (any timestamp format), then
     * PascalCases the rest.
     */
    private function classFromName(string $name): string
    {
        $parts = explode('_', $name);
        while ($parts !== [] && ctype_digit($parts[0])) {
            array_shift($parts);
        }
        return str_replace(' ', '', ucwords(implode(' ', $parts)));
    }

    /**
     * Load a migration file and return its instance.
     *
     * Supports both styles:
     *   - anonymous:  return new class extends Migration { ... };   (recommended — no name collisions)
     *   - named:      class CreateUsersTable extends Migration { ... }
     */
    private function resolve(string $file): Migration
    {
        $key = realpath($file) ?: $file;

        if (isset(self::$instances[$key])) {
            return self::$instances[$key];
        }

        $className = $this->classFromName($this->nameFromFile($file));

        if (class_exists($className, false)) {
            $declaredIn = (new \ReflectionClass($className))->getFileName();
            if ($declaredIn !== false && realpath($declaredIn) !== $key) {
                throw new \RuntimeException(
                    "Migration class [{$className}] in [{$file}] is already declared in [{$declaredIn}]. "
                    . 'Rename one of the classes or use an anonymous migration (return new class extends Migration { ... };).'
                );
            }
        }

        $returned = require_once $file;

        if ($returned instanceof Migration) {
            return self::$instances[$key] = $returned;
        }

        if (!class_exists($className)) {
            throw new \RuntimeException(
                "Migration class [{$className}] not found in file [{$file}]. "
                . 'Declare it, or return an anonymous class extending Migration.'
            );
        }

        if (!is_subclass_of($className, Migration::class)) {
            throw new \RuntimeException(
                "[{$className}] must extend Luany\\Database\\Migration\\Migration."
            );
        }

        return self::$instances[$key] = new $className();
    }

    /**
     * Run a migration step atomically where the driver supports
     * transactional DDL (SQLite, PostgreSQL). MySQL commits DDL implicitly,
     * so wrapping it would only hide errors.
     */
    private function runInTransaction(callable $step): void
    {
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        if (!in_array($driver, ['sqlite', 'pgsql'], true) || $this->pdo->inTransaction()) {
            $step();
            return;
        }

        // SQLite: dropping a table deletes its rows, and with foreign keys on that
        // cascades. Rebuilding a table (the way to change one) would empty its
        // children. The pragma does nothing inside a transaction, so it is
        // switched off here, and what the migration left is checked before the commit.
        $foreignKeys = $driver === 'sqlite' && (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
        $broken      = [];
        $unchecked   = [];
        if ($foreignKeys) {
            $broken = $this->brokenReferences($unchecked);
            $this->pdo->exec('PRAGMA foreign_keys = OFF');
        }

        try {
            $this->pdo->beginTransaction();
            $step();
            if ($foreignKeys && ($new = array_diff_key($this->brokenReferences($unchecked), $broken)) !== []) {
                throw new \RuntimeException(
                    'The migration left ' . count($new) . ' row(s) that reference a missing row (' . implode(', ', array_slice(array_values($new), 0, 3))
                    . '). ON DELETE rules do not run inside a SQLite migration: delete the child rows in it too. Nothing was changed.'
                );
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            // The migration itself may have committed/rolled back already.
            if ($this->pdo->inTransaction()) { // @phpstan-ignore if.alwaysFalse
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            if ($foreignKeys) {
                $this->pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /**
     * Each row whose foreign key matches nothing, table by table: SQLite cannot
     * check a table that references a column without a unique index ("foreign
     * key mismatch"), which a later migration may add. Such a table is left out,
     * now and in the next calls, because its old rows cannot be told from new ones.
     *
     * @param array<string, true> $unchecked tables left out
     * @return array<string, string> key => description
     */
    private function brokenReferences(array &$unchecked): array
    {
        $broken = [];
        /** @var list<string> $tables */
        $tables = $this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            if (isset($unchecked[$table])) {
                continue;
            }
            try {
                $rows = $this->pdo->query('PRAGMA foreign_key_check("' . str_replace('"', '""', $table) . '")')->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\PDOException $e) {
                if (!str_contains($e->getMessage(), 'foreign key mismatch')) {
                    throw $e;
                }
                $unchecked[$table] = true;
                continue;
            }
            foreach ($rows as $row) {
                $broken[implode('|', [$row['table'], $row['rowid'], $row['parent']])] = "{$row['table']} #{$row['rowid']} → {$row['parent']}";
            }
        }

        return $broken;
    }

    /**
     * One runner at a time: two servers deployed together both start
     * `luany migrate`, and the second must see what the first one ran.
     * (SQLite: one machine, and a write lock on the file.)
     *
     * @param \Closure(): int $work
     */
    private function locked(\Closure $work): int
    {
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver, ['mysql', 'pgsql'], true)) {
            return $work();
        }

        if ($driver === 'mysql') {
            $name = "CONCAT('luany_migrate_', MD5(DATABASE()))";
            if ((int) $this->pdo->query("SELECT GET_LOCK({$name}, 300)")->fetchColumn() !== 1) {
                throw new \RuntimeException('Another process has been running migrations for 5 minutes. Nothing was changed.');
            }
            $release = "SELECT RELEASE_LOCK({$name})";
        } else {
            $key = "hashtext('luany_migrate_' || current_schema())";
            $this->pdo->query("SELECT pg_advisory_lock({$key})")->fetchColumn();
            $release = "SELECT pg_advisory_unlock({$key})";
        }

        try {
            return $work();
        } finally {
            $this->pdo->query($release)->fetchColumn();
        }
    }
}