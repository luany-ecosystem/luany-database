<?php

namespace Luany\Database\Tests;

use Luany\Database\Connection;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * A PDO whose first prepare() fails the way MySQL does after wait_timeout.
 */
class DroppedPdo extends \PDO
{
    public int $prepares = 0;

    public function __construct(private string $message = 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->prepares++;
        throw new \PDOException($this->message);
    }
}

class ReconnectTest extends BaseTestCase
{
    private function fresh(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

        return $pdo;
    }

    public function test_a_lost_connection_is_reopened_once_and_the_statement_repeated(): void
    {
        $connection = Connection::fromPdo(new DroppedPdo(), fn () => $this->fresh());

        $this->assertSame(['answer' => 42], $connection->execute('SELECT 41 + 1 AS answer')->fetch());
        $this->assertSame(1, $connection->reconnects());
    }

    public function test_other_errors_are_not_retried(): void
    {
        $connection = Connection::fromPdo(new DroppedPdo('SQLSTATE[42S02]: Base table or view not found'), fn () => $this->fresh());

        $this->expectException(\PDOException::class);
        try {
            $connection->execute('SELECT * FROM missing');
        } finally {
            $this->assertSame(0, $connection->reconnects());
        }
    }

    public function test_nothing_is_retried_inside_a_transaction(): void
    {
        $dropped    = new DroppedPdo();
        $connection = Connection::fromPdo($dropped, fn () => $this->fresh());
        $connection->beginTransaction();

        try {
            $connection->execute('SELECT 1');
            $this->fail('expected the lost connection to surface');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('gone away', $e->getMessage());
        }
        $this->assertSame(0, $connection->reconnects());
    }

    public function test_without_a_reconnector_the_error_surfaces(): void
    {
        $connection = Connection::fromPdo(new DroppedPdo());

        $this->expectException(\PDOException::class);
        $connection->execute('SELECT 1');
    }

    public function test_connections_from_config_can_reconnect(): void
    {
        $connection = Connection::make(['driver' => 'sqlite', 'database' => '']);
        $first = $connection->getPdo();

        $connection->reconnect();

        $this->assertNotSame($first, $connection->getPdo());
        $this->assertSame('1', (string) $connection->getPdo()->query('PRAGMA foreign_keys')->fetchColumn(), 'same settings as the first PDO');
    }

    public function test_roll_back_all_closes_every_level(): void
    {
        $connection = Connection::fromPdo($this->fresh());
        $connection->beginTransaction();
        $connection->beginTransaction();

        $this->assertSame(2, $connection->rollBackAll());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->inTransaction());
        $this->assertSame(0, $connection->rollBackAll());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lostMessages(): iterable
    {
        yield 'mysql timeout' => ['SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'];
        yield 'mysql lost' => ['SQLSTATE[HY000]: General error: 2013 Lost connection to MySQL server during query'];
        yield 'pgsql terminated' => ['SQLSTATE[57P01]: Admin shutdown: 7 FATAL: terminating connection due to administrator command'];
        yield 'pgsql closed' => ['SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lostMessages')]
    public function test_recognised_messages(string $message): void
    {
        $this->assertTrue(Connection::causedByLostConnection(new \PDOException($message)));
    }
}
