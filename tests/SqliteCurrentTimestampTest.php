<?php

namespace Luany\Database\Tests;

use Luany\Database\Connection;
use Luany\Database\Schema\Blueprint;
use Luany\Database\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;

/** useCurrent() on a column added to an SQLite table that has rows. */
class SqliteCurrentTimestampTest extends BaseTestCase
{
    private string $file;
    private Connection $db;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'luany_ct_');
        $this->db   = $this->connect();
        $this->schema()->create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->enum('state', ['new', 'paid'])->default('new');
        });
        $this->schema()->create('lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
        });
        $this->db->execute("INSERT INTO orders (code) VALUES ('a'), ('b')");
        $this->db->execute('INSERT INTO lines (order_id) VALUES (1), (2), (2)');
    }

    protected function tearDown(): void
    {
        unset($this->db);
        @unlink($this->file);
    }

    private function connect(): Connection
    {
        return Connection::make(['driver' => 'sqlite', 'database' => $this->file]);
    }

    private function schema(): Schema
    {
        return Schema::for($this->db);
    }

    private function value(string $sql, ?Connection $db = null): mixed
    {
        return ($db ?? $this->db)->execute($sql)->fetchColumn();
    }

    /** @return array<string, array{bool}> */
    public static function transactions(): array
    {
        return ['alone' => [false], 'inside a transaction' => [true]];
    }

    #[DataProvider('transactions')]
    public function test_the_column_is_added_and_nothing_else_changes(bool $transaction): void
    {
        $other = $this->connect();
        $this->assertSame(2, $this->value('SELECT COUNT(*) FROM orders', $other));
        $add = fn () => $this->schema()->table('orders', function (Blueprint $t) {
            $t->timestamp('seen_at')->useCurrent();
            $t->timestamp('read_at')->nullable()->useCurrent();
            $t->index('seen_at');
        });
        $transaction ? $this->db->transaction($add) : $add();

        foreach (['seen_at', 'read_at'] as $column) {
            $this->assertSame(2, $this->value("SELECT COUNT(*) FROM orders WHERE abs(strftime('%s', 'now') - strftime('%s', {$column})) < 60"));
        }
        $this->assertSame(3, $this->value('SELECT COUNT(*) FROM lines'));
        foreach ([$this->db, $other, $this->connect()] as $i => $db) { // connections open before, too
            $db->execute("INSERT INTO orders (code) VALUES ('n{$i}')");
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $this->value("SELECT seen_at FROM orders WHERE code = 'n{$i}'", $db));
        }
        $this->assertSame('ok', $this->value('PRAGMA integrity_check'));
        $this->assertSame(0, $this->value('PRAGMA writable_schema'));
        $this->assertSame(0, $this->value("SELECT COUNT(*) FROM sqlite_master WHERE sql LIKE '%luany:%'"));

        $this->db->execute('DELETE FROM orders WHERE id = 2');
        $this->assertSame(1, $this->value('SELECT COUNT(*) FROM lines'));
        $this->expectException(\PDOException::class);
        $this->db->execute("INSERT INTO orders (code, state) VALUES ('x', 'lost')");
    }

    public function test_a_rollback_leaves_the_table_as_it_was(): void
    {
        $before = $this->value("SELECT sql FROM sqlite_master WHERE name = 'orders'");
        try {
            $this->db->transaction(function () {
                $this->schema()->table('orders', fn (Blueprint $t) => $t->timestamp('seen_at')->useCurrent());
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($before, $this->value("SELECT sql FROM sqlite_master WHERE name = 'orders'"));
        $this->assertSame(['id', 'code', 'state'], $this->schema()->getColumnListing('orders'));
    }

    public function test_a_failure_leaves_nothing_open(): void
    {
        $this->db->execute("CREATE TRIGGER no_updates BEFORE UPDATE ON orders BEGIN SELECT RAISE(ABORT, 'read only'); END");
        try {
            $this->schema()->table('orders', fn (Blueprint $t) => $t->timestamp('seen_at')->useCurrent());
            $this->fail('No exception');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('read only', $e->getMessage());
        }
        $this->assertSame(['id', 'code', 'state'], $this->schema()->getColumnListing('orders'));
        $this->assertSame(0, $this->value('PRAGMA writable_schema'));
        $this->assertSame(1, $this->db->transaction(fn () => 1)); // no savepoint left
        $this->connect()->execute("INSERT INTO orders (code) VALUES ('free')"); // nor a lock
    }

    public function test_an_empty_table_uses_the_plain_statement(): void
    {
        $this->db->execute('DELETE FROM orders');
        $sql = $this->schema()->toSql('orders', fn (Blueprint $t) => $t->timestamp('seen_at')->useCurrent(), alter: true);
        $this->assertSame(['ALTER TABLE `orders` ADD COLUMN `seen_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP'], $sql);
    }
}
