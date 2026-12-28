<?php

namespace Luany\Database\Tests;

use Luany\Database\Cache\Dependencies;
use Luany\Database\Cache\SqlDependencies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqlDependenciesTest extends TestCase
{
    protected function setUp(): void
    {
        SqlDependencies::flush();
    }

    /** @return array<string, array{string, array<int, mixed>, array<int, string>}> */
    public static function reads(): array
    {
        return [
            'find by key'            => ['SELECT * FROM "posts" WHERE "id" = ? LIMIT 1', [42], ['row:posts:42', 'rows:posts']],
            'qualified key, mysql'   => ['SELECT * FROM `posts` WHERE `posts`.`id` = ? LIMIT 1', ['7'], ['row:posts:7', 'rows:posts']],
            'key IN (eager loading)' => ['SELECT * FROM "users" WHERE "id" IN (?, ?, ?)', [1, 2, 3], ['row:users:1', 'row:users:2', 'row:users:3', 'rows:users']],
            'soft deletes'           => ['SELECT * FROM "posts" WHERE "id" = ? AND "posts"."deleted_at" IS NULL LIMIT 1', [5], ['row:posts:5', 'rows:posts']],
            'listing'                => ['SELECT * FROM "posts" WHERE "published" = ? ORDER BY "id" DESC LIMIT 10', [1], ['table:posts']],
            'streamed cursor, pgsql' => ['DECLARE luany_stream NO SCROLL CURSOR FOR SELECT * FROM "posts" WHERE "id" = ?', [4], ['row:posts:4', 'rows:posts']],
            'no where'               => ['SELECT * FROM "posts"', [], ['table:posts']],
            'key OR other'           => ['SELECT * FROM "posts" WHERE "id" = ? OR "slug" = ?', [1, 'a'], ['table:posts']],
            'key and other filter'   => ['SELECT * FROM "posts" WHERE "id" = ? AND "user_id" = ?', [1, 2], ['table:posts']],
            'foreign key'            => ['SELECT * FROM "comments" WHERE "post_id" IN (?, ?)', [1, 2], ['table:comments']],
            'join'                   => ['SELECT p.* FROM "posts" AS p INNER JOIN "users" u ON u.id = p.user_id WHERE p.id = ?', [1], ['table:posts', 'table:users']],
            'withCount subquery'     => ['SELECT "posts".*, (SELECT COUNT(*) FROM "comments" WHERE "comments"."post_id" = "posts"."id") AS "comments_count" FROM "posts" WHERE "id" = ? LIMIT 1', [3], ['table:comments', 'row:posts:3', 'rows:posts']],
            'whereHas subquery'      => ['SELECT * FROM "users" WHERE EXISTS (SELECT 1 FROM "posts" WHERE "posts"."user_id" = "users"."id") AND "id" = ?', [1], ['table:users', 'table:posts']],
            'comma join, raw'        => ['select * from posts p, users where users.id = p.user_id', [], ['table:posts', 'table:users']],
            'string literal ignored' => ["SELECT * FROM \"posts\" WHERE \"title\" = 'from users join x'", [], ['table:posts']],
            'comment ignored'        => ["SELECT * FROM posts -- from users\nWHERE id = ?", [9], ['row:posts:9', 'rows:posts']],
            'schema-qualified'       => ['SELECT * FROM "public"."posts" WHERE "id" = ?', [1], ['row:posts:1', 'rows:posts']],
            'union'                  => ['SELECT id FROM posts WHERE id = ? UNION SELECT id FROM drafts', [1], ['table:posts', 'table:drafts']],
            'cte'                    => ['WITH recent AS (SELECT * FROM posts ORDER BY id DESC LIMIT 5) SELECT * FROM recent', [], ['table:posts', 'table:recent']],
            'function in from'       => ['SELECT * FROM json_each(?)', ['[]'], []],
            'count'                  => ['SELECT COUNT(*) AS aggregate FROM "posts" WHERE "user_id" = ?', [1], ['table:posts']],
            'limit binding after'    => ['SELECT * FROM "posts" WHERE "id" = ? LIMIT ?', [4, 1], ['row:posts:4', 'rows:posts']],
            'bindings before key'    => ['SELECT "posts".*, (SELECT COUNT(*) FROM "c" WHERE "c"."x" = ?) AS n FROM "posts" WHERE "id" = ?', ['a', 8], ['table:c', 'row:posts:8', 'rows:posts']],
            'named bindings'         => ['SELECT * FROM posts WHERE id = :id', ['id' => 1], ['table:posts']],
            'null key'               => ['SELECT * FROM "posts" WHERE "id" = ?', [null], ['table:posts']],
            'case-insensitive names' => ['SELECT * FROM Posts WHERE ID = ?', [1], ['row:posts:1', 'rows:posts']],
            'for update'             => ['SELECT * FROM "posts" WHERE "id" = ? FOR UPDATE', [1], ['row:posts:1', 'rows:posts']],
            'select 1'               => ['SELECT 1', [], []],
        ];
    }

    /** @param array<int|string, mixed> $bindings @param array<int, string> $tags */
    #[DataProvider('reads')]
    public function test_reads(string $sql, array $bindings, array $tags): void
    {
        $deps = SqlDependencies::analyse($sql, $bindings);

        $this->assertFalse($deps->writes, $sql);
        $this->assertTrue($deps->tracked);
        $this->assertSame([], $deps->invalidates);
        $this->assertEqualsCanonicalizing($tags, $deps->reads, $sql);
    }

    /** @return array<string, array{string, array<int, mixed>, array<int, string>}> */
    public static function writes(): array
    {
        return [
            'insert'               => ['INSERT INTO "posts" ("title") VALUES (?)', ['Hi'], ['table:posts']],
            'insert many'          => ['INSERT INTO "posts" ("title") VALUES (?), (?)', ['a', 'b'], ['table:posts', 'rows:posts']],
            'insert select'        => ['INSERT INTO archive (id, title) SELECT id, title FROM posts WHERE old = 1', [], ['table:archive', 'rows:archive']],
            'insert with its key'  => ['INSERT INTO "posts" ("title", "id") VALUES (lower(?), ?)', ['A', 5], ['table:posts', 'row:posts:5']],
            'insert, literal key'  => ['INSERT INTO posts (id, title) VALUES (7, ?)', ['a'], ['table:posts', 'rows:posts']],
            'insert default values'=> ['INSERT INTO "posts" DEFAULT VALUES', [], ['table:posts', 'rows:posts']],
            'upsert pg/sqlite'     => ['INSERT INTO "posts" ("sku", "price") VALUES (?, ?) ON CONFLICT ("sku") DO UPDATE SET "price" = excluded."price"', ['a', 1], ['table:posts', 'rows:posts']],
            'upsert mysql'         => ['INSERT INTO `posts` (`sku`) VALUES (?) ON DUPLICATE KEY UPDATE `sku` = VALUES(`sku`)', ['a'], ['table:posts', 'rows:posts']],
            'replace'              => ['REPLACE INTO posts (id, title) VALUES (?, ?)', [1, 'a'], ['table:posts', 'rows:posts']],
            'update by key'        => ['UPDATE "posts" SET "title" = ?, "updated_at" = ? WHERE "id" = ?', ['t', 'now', 42], ['table:posts', 'row:posts:42']],
            'update soft-deleted'  => ['UPDATE "posts" SET "deleted_at" = ? WHERE "id" = ? AND "deleted_at" IS NULL', ['now', 3], ['table:posts', 'row:posts:3']],
            'update by keys'       => ['UPDATE "posts" SET "x" = ? WHERE "id" IN (?, ?)', [0, 1, 2], ['table:posts', 'row:posts:1', 'row:posts:2']],
            'mass update'          => ['UPDATE "posts" SET "published" = ? WHERE "user_id" = ?', [1, 2], ['table:posts', 'rows:posts']],
            'update everything'    => ['UPDATE posts SET views = views + 1', [], ['table:posts', 'rows:posts']],
            'update with join'     => ['UPDATE posts JOIN users ON users.id = posts.user_id SET users.x = 1 WHERE posts.id = ?', [1], ['table:posts', 'rows:posts', 'table:users', 'rows:users']],
            'update from (pg)'     => ['UPDATE posts SET x = u.x FROM users u WHERE u.id = posts.user_id', [], ['table:posts', 'rows:posts', 'table:users', 'rows:users']],
            'delete by key'        => ['DELETE FROM "posts" WHERE "id" = ?', [42], ['table:posts', 'row:posts:42']],
            'mass delete'          => ['DELETE FROM "posts" WHERE "created_at" < ?', ['2020'], ['table:posts', 'rows:posts']],
            'delete with subquery' => ['DELETE FROM posts WHERE id IN (SELECT post_id FROM spam)', [], ['table:posts', 'rows:posts']],
            'delete using'         => ['DELETE FROM posts USING users WHERE users.id = posts.user_id', [], ['table:posts', 'rows:posts', 'table:users', 'rows:users']],
            'key from a string'    => ['UPDATE posts SET t = ? WHERE id = ?', ['a', '15'], ['table:posts', 'row:posts:15']],
            'named bindings'       => ['UPDATE posts SET t = :t WHERE id = :id', ['t' => 1, 'id' => 2], ['table:posts', 'rows:posts']],
        ];
    }

    /** @param array<int|string, mixed> $bindings @param array<int, string> $tags */
    #[DataProvider('writes')]
    public function test_writes(string $sql, array $bindings, array $tags): void
    {
        $deps = SqlDependencies::analyse($sql, $bindings);

        $this->assertTrue($deps->writes, $sql);
        $this->assertTrue($deps->tracked);
        $this->assertEqualsCanonicalizing($tags, $deps->invalidates, $sql);
    }

    public function test_a_one_row_insert_also_invalidates_the_new_row_once_its_key_is_known(): void
    {
        $deps = SqlDependencies::analyse('INSERT INTO "posts" ("title") VALUES (?) RETURNING "id"', ['Hi']);

        $this->assertSame('posts', $deps->insertedInto);
        $this->assertSame(['table:posts'], $deps->invalidates);
        $this->assertEqualsCanonicalizing(['table:posts', 'row:posts:12'], $deps->invalidatesAfter('12'));
        $this->assertEqualsCanonicalizing(['table:posts', 'rows:posts'], $deps->invalidatesAfter(null), 'no key: every row');
        $this->assertNull(SqlDependencies::analyse('UPDATE posts SET a = 1 WHERE id = ?', [1])->insertedInto);
    }

    /** @return array<string, array{string}> */
    public static function unknown(): array
    {
        return [
            'create table'      => ['CREATE TABLE x (id INTEGER)'],
            'drop'              => ['DROP TABLE posts'],
            'alter'             => ['ALTER TABLE posts ADD COLUMN x INTEGER'],
            'truncate'          => ['TRUNCATE posts'],
            'call'              => ['CALL refresh_stats()'],
            'writing cte'       => ['WITH gone AS (DELETE FROM posts WHERE old RETURNING *) SELECT * FROM gone'],
            'update in a cte'   => ['WITH x AS (UPDATE posts SET a = 1 RETURNING id) SELECT * FROM x'],
            'insert without into' => ['INSERT posts VALUES (1)'],
            'merge'             => ['MERGE INTO posts USING src ON posts.id = src.id WHEN MATCHED THEN UPDATE SET x = 1'],
        ];
    }

    #[DataProvider('unknown')]
    public function test_statements_it_cannot_analyse_invalidate_everything(string $sql): void
    {
        $deps = SqlDependencies::analyse($sql);

        $this->assertTrue($deps->writes);
        $this->assertFalse($deps->tracked);
        $this->assertSame([Dependencies::EVERYTHING], $deps->invalidates);
    }

    /** @return array<string, array{string}> */
    public static function neutral(): array
    {
        return [
            'begin'     => ['BEGIN'],
            'savepoint' => ['SAVEPOINT luany_sp_2'],
            'pragma'    => ['PRAGMA foreign_keys = ON'],
            'set'       => ['SET NAMES utf8mb4'],
            'show'      => ['SHOW TABLES'],
            'empty'     => ['  -- nothing'],
        ];
    }

    #[DataProvider('neutral')]
    public function test_neutral_statements(string $sql): void
    {
        $deps = SqlDependencies::analyse($sql);

        $this->assertFalse($deps->writes);
        $this->assertSame([], $deps->reads);
        $this->assertSame([], $deps->invalidates);
    }

    public function test_the_same_statement_with_other_bindings_gives_other_rows(): void
    {
        $sql = 'SELECT * FROM "posts" WHERE "id" = ? LIMIT 1';

        $this->assertContains('row:posts:1', SqlDependencies::analyse($sql, [1])->reads);
        $this->assertContains('row:posts:2', SqlDependencies::analyse($sql, [2])->reads);
    }
}
