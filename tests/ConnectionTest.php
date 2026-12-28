<?php

namespace Luany\Database\Tests;

use Luany\Database\Connection;

class ConnectionTest extends TestCase
{
    public function test_fromPdo_returns_connection_instance(): void
    {
        $this->assertInstanceOf(Connection::class, $this->connection);
    }

    public function test_getPdo_returns_the_pdo_instance(): void
    {
        $this->assertSame($this->pdo, $this->connection->getPdo());
    }

    public function test_execute_runs_a_prepared_statement(): void
    {
        $this->pdo->exec('CREATE TABLE t (v TEXT)');
        $stmt = $this->connection->execute('INSERT INTO t (v) VALUES (?)', ['hello']);
        $this->assertSame(1, $stmt->rowCount());
    }

    public function test_execute_select_returns_statement_with_rows(): void
    {
        $this->pdo->exec('CREATE TABLE t (v TEXT)');
        $this->pdo->exec("INSERT INTO t VALUES ('a'), ('b')");
        $stmt = $this->connection->execute('SELECT * FROM t');
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows);
    }

    public function test_lastInsertId_returns_string(): void
    {
        $this->pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT)');
        $this->connection->execute('INSERT INTO t (v) VALUES (?)', ['x']);
        $this->assertSame('1', $this->connection->lastInsertId());
    }

    public function test_make_throws_on_invalid_dsn(): void
    {
        $this->expectException(\RuntimeException::class);
        Connection::make([
            'host'     => '127.0.0.1',
            'port'     => '9999',
            'database' => 'nonexistent_db_xyz',
            'username' => 'baduser',
            'password' => 'badpass',
        ]);
    }

    public function test_execute_with_no_bindings_works(): void
    {
        $this->pdo->exec('CREATE TABLE t (v TEXT)');
        $stmt = $this->connection->execute('SELECT * FROM t');
        $this->assertInstanceOf(\PDOStatement::class, $stmt);
    }

    public function test_fromPdo_preserves_existing_connection(): void
    {
        $pdo  = $this->pdo;
        $conn = Connection::fromPdo($pdo);
        $this->assertSame($pdo, $conn->getPdo());
    }

    public function test_make_supports_sqlite_driver(): void
    {
        $conn = Connection::make(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->assertSame('sqlite', $conn->getDriverName());
        $this->assertSame('`users`', $conn->getGrammar()->wrapTable('users'));
    }

    public function test_make_rejects_unknown_driver(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Connection::make(['driver' => 'oracle']);
    }
    public function test_make_enables_foreign_keys_on_sqlite(): void
    {
        $conn = Connection::make(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->assertSame(1, (int) $conn->getPdo()->query('PRAGMA foreign_keys')->fetchColumn());

        $pdo = $conn->getPdo();
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id))');

        $this->expectException(\PDOException::class);
        $pdo->exec('INSERT INTO posts (user_id) VALUES (42)');
    }

    public function test_make_can_opt_out_of_sqlite_foreign_keys(): void
    {
        $conn = Connection::make(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_keys' => false]);
        $this->assertSame(0, (int) $conn->getPdo()->query('PRAGMA foreign_keys')->fetchColumn());
    }

    public function test_a_negative_number_after_a_minus_is_not_a_comment(): void
    {
        $connection = \Luany\Database\Connection::make(['driver' => 'sqlite', 'database' => ':memory:']);
        $connection->getPdo()->exec('CREATE TABLE a (id INTEGER, p REAL); INSERT INTO a VALUES (1, 10), (2, 20)');

        foreach ([['p -? > 15', [-0.5]], ['p -:n > 15', ['n' => -0.5]]] as [$where, $bindings]) {
            $this->assertSame([['id' => 2]], $connection->execute("SELECT id FROM a WHERE {$where}", $bindings)->fetchAll(\PDO::FETCH_ASSOC));
        }
    }
}
