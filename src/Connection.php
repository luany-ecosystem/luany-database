<?php

namespace Luany\Database;

/**
 * Connection
 *
 * PDO connection factory and wrapper.
 * Does NOT enforce singleton — that responsibility belongs to
 * the application's DatabaseServiceProvider.
 *
 * Usage:
 *   $connection = Connection::make([
 *       'host'     => '127.0.0.1',
 *       'port'     => '3306',
 *       'database' => 'myapp',
 *       'username' => 'root',
 *       'password' => '',
 *       'charset'  => 'utf8mb4',
 *   ]);
 *
 *   $pdo = $connection->getPdo();
 */
class Connection
{
    private \PDO $pdo;

    private ?Grammar $grammar = null;

    /** @var (\Closure(): \PDO)|null Builds a new PDO after a lost connection */
    private ?\Closure $reconnector = null;

    private int $reconnects = 0;

    private ?QueryObserver $observer = null;

    /** @var array<int, callable(): void> run when the outermost transaction commits */
    private array $afterCommit = [];

    private function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Create a new Connection from a configuration array.
     *
     * SQLite connections enforce foreign keys (PRAGMA foreign_keys = ON)
     * unless 'foreign_keys' => false is given.
     *
     * @throws \RuntimeException on connection failure
     */
    /** @param array<string, mixed> $config */
    public static function make(array $config): static
    {
        $driver  = (string) ($config['driver'] ?? 'mysql');
        $host    = $config['host']     ?? '127.0.0.1';
        $name    = $config['database'] ?? '';
        $user    = $config['username'] ?? ($driver === 'mysql' ? 'root' : null);
        $pass    = $config['password'] ?? ($driver === 'sqlite' ? null : '');

        $dsn = match ($driver) {
            'mysql'  => sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                $host,
                $config['port'] ?? '3306',
                $name,
                $config['charset'] ?? 'utf8mb4'
            ),
            'pgsql'  => sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $host,
                $config['port'] ?? '5432',
                $name
            ),
            'sqlite' => 'sqlite:' . ($name === '' ? ':memory:' : $name),
            default  => throw new \InvalidArgumentException(
                "Unsupported database driver [{$driver}]. Supported: mysql, pgsql, sqlite."
            ),
        };

        $connect = static fn (): \PDO => self::open($dsn, $user, $pass, $driver === 'sqlite' && ($config['foreign_keys'] ?? true));

        $connection = new static($connect());
        $connection->reconnector = $connect;

        return $connection;
    }

    private static function open(string $dsn, ?string $user, ?string $pass, bool $sqliteForeignKeys): \PDO
    {
        try {
            $pdo = new \PDO($dsn, $user, $pass, [
                \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES   => false,
                \PDO::ATTR_STRINGIFY_FETCHES   => false,
            ]);
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                'Database connection failed: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }

        // SQLite ships with foreign key enforcement off per connection; turn it
        // on so REFERENCES / ON DELETE behave as on MySQL and PostgreSQL.
        if ($sqliteForeignKeys) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }

        return $pdo;
    }

    /**
     * Create a Connection from an existing PDO instance.
     * Useful for testing with an in-memory SQLite PDO. The PDO's settings
     * (including SQLite's PRAGMA foreign_keys) are left untouched.
     *
     * @param (callable(): \PDO)|null $reconnector builds a new PDO when the connection is lost (see execute())
     */
    public static function fromPdo(\PDO $pdo, ?callable $reconnector = null): static
    {
        $connection = new static($pdo);
        $connection->reconnector = $reconnector === null ? null : \Closure::fromCallable($reconnector);

        return $connection;
    }

    /**
     * Replace the PDO with a fresh one (connections made with make(), or
     * fromPdo() with a reconnector). Any open transaction is lost.
     *
     * @throws \RuntimeException without a reconnector
     */
    public function reconnect(): void
    {
        if ($this->reconnector === null) {
            throw new \RuntimeException('This connection cannot reconnect: it was created from a PDO without a reconnector.');
        }
        $this->pdo = ($this->reconnector)();
        $this->transactionLevel = 0;
        $this->afterCommit = []; // the transaction they waited for is gone
        $this->reconnects++;
    }

    /** How many times the connection was reopened after being lost. */
    public function reconnects(): int
    {
        return $this->reconnects;
    }

    /**
     * Whether $e means the server closed the connection: MySQL's wait_timeout
     * ("server has gone away", "Lost connection"), a restarted database,
     * PostgreSQL terminating the backend.
     */
    public static function causedByLostConnection(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());
        foreach ([
            'server has gone away',
            'lost connection',
            'no connection to the server',
            'error while sending',
            'decryption failed or bad record mac',
            'ssl connection has been closed unexpectedly',
            'server closed the connection unexpectedly',
            'terminating connection',
            'connection reset by peer',
            'broken pipe',
            'is dead or not enabled',
            'error writing data to the connection',
            'connection timed out',
        ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Roll back every open level (savepoints included) and return how many
     * there were. The framework calls it at the end of a request in worker mode.
     */
    public function rollBackAll(): int
    {
        $levels = max($this->transactionLevel, $this->pdo->inTransaction() ? 1 : 0);
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->transactionLevel = 0;
        $this->afterCommit = [];

        return $levels;
    }

    /**
     * Get the underlying PDO instance.
     */
    public function getPdo(): \PDO
    {
        return $this->pdo;
    }

    /**
     * PDO driver name ("mysql", "sqlite", "pgsql", ...).
     */
    public function getDriverName(): string
    {
        return (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    /**
     * Grammar used to quote identifiers for this connection's driver.
     */
    public function getGrammar(): Grammar
    {
        return $this->grammar ??= new Grammar($this->getDriverName());
    }

    /**
     * Execute a prepared statement and return the statement.
     */
    /** @param array<int|string, mixed> $bindings */
    public function execute(string $sql, array $bindings = []): \PDOStatement
    {
        if ($this->observer === null) {
            return $this->executeUnobserved($sql, $bindings);
        }

        $this->observer->querying($sql, $bindings, $this);
        $stmt = $this->executeUnobserved($sql, $bindings);
        $this->observer->queried($sql, $bindings, $this);

        return $stmt;
    }

    /**
     * Watch every statement: QueryObserver::querying() before it runs,
     * queried() after it succeeds. One observer per connection; null removes it.
     */
    public function observe(?QueryObserver $observer): void
    {
        $this->observer = $observer;
    }

    public function observer(): ?QueryObserver
    {
        return $this->observer;
    }

    /**
     * Run $callback once the data is committed: right away outside a
     * transaction, after the outermost commit inside one. A rollback of the
     * outermost transaction drops it (nothing was changed).
     */
    public function afterCommit(callable $callback): void
    {
        if ($this->transactionLevel === 0 && !$this->pdo->inTransaction()) {
            $callback();
            return;
        }

        $this->afterCommit[] = $callback;
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    private function executeUnobserved(string $sql, array $bindings): \PDOStatement
    {
        try {
            return $this->run($sql, $bindings);
        } catch (\PDOException $e) {
            // A long-lived process (worker mode, a queue) finds the connection
            // closed by the server after a quiet period: reopen it once and
            // repeat the statement. Never inside a transaction: the work done
            // before the loss is gone, so repeating it would be wrong.
            if ($this->reconnector === null || $this->transactionLevel > 0 || !self::causedByLostConnection($e)) {
                throw $e;
            }
            $this->reconnect();

            return $this->run($sql, $bindings);
        }
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    private function run(string $sql, array $bindings): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);

        if (!$this->typedIntegers()) {
            $stmt->execute($bindings);
            return $stmt;
        }

        // Bind integers as integers: SQLite compares an INTEGER with a TEXT
        // parameter as text (SUM(x) > '10' is always false).
        $position = 0;
        foreach ($bindings as $key => $value) {
            $parameter = is_int($key) ? ++$position : (str_starts_with((string) $key, ':') ? (string) $key : ':' . $key);
            $type = match (true) {
                is_int($value)  => \PDO::PARAM_INT,
                is_null($value) => \PDO::PARAM_NULL,
                default         => \PDO::PARAM_STR,
            };
            $stmt->bindValue($parameter, is_bool($value) ? (int) $value : $value, is_bool($value) ? \PDO::PARAM_INT : $type);
        }

        $stmt->execute();
        return $stmt;
    }

    /**
     * PostgreSQL infers parameter types from context (and rejects integers
     * for BOOLEAN columns), so typed integer binding is limited to MySQL and
     * SQLite.
     */
    private function typedIntegers(): bool
    {
        return in_array($this->getDriverName(), ['sqlite', 'mysql'], true);
    }

    /**
     * Get the last inserted row ID.
     */
    public function lastInsertId(): string
    {
        return $this->pdo->lastInsertId();
    }

    // ── Transactions ───────────────────────────────────────────────────────────

    /** Current transaction nesting level (0 = none). */
    private int $transactionLevel = 0;

    /**
     * Begin a transaction, or a SAVEPOINT when one is already active.
     */
    public function beginTransaction(): bool
    {
        if ($this->transactionLevel === 0) {
            $ok = $this->pdo->inTransaction() ? true : $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT ' . $this->savepoint($this->transactionLevel + 1));
            $ok = true;
        }

        $this->transactionLevel++;
        return $ok;
    }

    /**
     * Commit the transaction, or release the innermost SAVEPOINT.
     */
    public function commit(): bool
    {
        if ($this->transactionLevel <= 1) {
            $this->transactionLevel = 0;
            $ok = $this->pdo->inTransaction() ? $this->pdo->commit() : true;
            $this->runAfterCommit();
            return $ok;
        }

        $this->pdo->exec('RELEASE SAVEPOINT ' . $this->savepoint($this->transactionLevel));
        $this->transactionLevel--;
        return true;
    }

    /**
     * Roll back the transaction, or to the innermost SAVEPOINT.
     */
    public function rollBack(): bool
    {
        if ($this->transactionLevel <= 1) {
            $this->transactionLevel = 0;
            $this->afterCommit = [];
            return $this->pdo->inTransaction() ? $this->pdo->rollBack() : true;
        }

        $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $this->savepoint($this->transactionLevel));
        $this->transactionLevel--;
        return true;
    }

    /**
     * Current nesting level (0 when no transaction is active).
     */
    public function transactionLevel(): int
    {
        return $this->transactionLevel;
    }

    /**
     * Run $callback inside a transaction. Nested calls use savepoints, so an
     * inner failure only undoes the inner work when the caller catches it.
     *
     * The original exception is always rethrown — a failure while rolling
     * back (e.g. after an implicit DDL commit on MySQL) never masks it.
     */
    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            try {
                $this->rollBack();
            } catch (\Throwable) {
                // Keep the original exception; the transaction is already gone.
                $this->transactionLevel = max(0, $this->transactionLevel - 1);
                if ($this->transactionLevel === 0) {
                    $this->afterCommit = [];
                }
            }
            throw $e;
        }
    }

    private function runAfterCommit(): void
    {
        while (($callback = array_shift($this->afterCommit)) !== null) {
            $callback();
        }
    }

    private function savepoint(int $level): string
    {
        return 'luany_sp_' . $level;
    }

    /**
     * Check if currently inside a transaction.
     */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }
}