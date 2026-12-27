<?php

namespace Luany\Database\Tests;

use Luany\Database\QueryBuilder;

class WhereShorthandTest extends TestCase
{
    protected function setUpSchema(): void
    {
        $this->pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, note TEXT)');
        $this->pdo->exec("INSERT INTO items (name, note) VALUES ('apple', NULL), ('banana', 'x'), ('=', 'eq')");
    }

    private function qb(): QueryBuilder
    {
        return (new QueryBuilder($this->connection))->table('items');
    }

    public function test_two_arguments_mean_equals(): void
    {
        $q = $this->qb()->where('name', 'banana');

        $this->assertSame('SELECT * FROM `items` WHERE `name` = ?', $q->toSql());
        $this->assertSame(['banana'], $q->getBindings());
        $this->assertSame('banana', $q->first()['name']);
    }

    public function test_two_arguments_with_null_mean_is_null(): void
    {
        $rows = $this->qb()->where('note', null)->get();

        $this->assertCount(1, $rows);
        $this->assertSame('apple', $rows[0]['name']);
    }

    public function test_a_value_that_looks_like_an_operator_is_still_a_value(): void
    {
        $this->assertSame('eq', $this->qb()->where('name', '=')->first()['note']);
    }

    public function test_or_where_shorthand(): void
    {
        $this->assertCount(2, $this->qb()->where('name', 'apple')->orWhere('name', 'banana')->get());
    }

    public function test_three_arguments_still_work(): void
    {
        $this->assertCount(2, $this->qb()->where('id', '<', 3)->get());
    }

    public function test_three_arguments_need_a_string_operator(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->qb()->where('id', 5, 6);
    }
}
