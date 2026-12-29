<?php

namespace Luany\Database\Tests;

use Luany\Database\Schema\Blueprint;
use Luany\Database\Schema\Schema;
use PHPUnit\Framework\TestCase as BaseTestCase;

/** change() and foreign keys on existing SQLite tables, which rebuild the table. */
final class ChangeColumnsTest extends BaseTestCase
{
    private \PDO $pdo;
    private Schema $schema;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->schema = new Schema($this->pdo);
        $this->schema->create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        $this->schema->create('posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title', 50)->unique();
            $t->enum('status', ['draft', 'live'])->default('draft');
            $t->integer('views')->default(0);
            $t->index(['status', 'views']);
        });
        $this->schema->create('comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('post_id')->constrained()->cascadeOnDelete();
        });
        $this->pdo->exec("INSERT INTO users (name) VALUES ('Ana'), ('Rui')");
        $this->pdo->exec("INSERT INTO posts (user_id, title, views) VALUES (1, 'A (1), b', 7), (2, 'It''s', 9), (2, 'gone', 1)");
        $this->pdo->exec('DELETE FROM posts WHERE id = 3');
        $this->pdo->exec('INSERT INTO comments (post_id) VALUES (1), (1), (2)');
    }

    private function value(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    private function snapshot(): string
    {
        return json_encode([
            $this->pdo->query('SELECT type, name, sql FROM sqlite_master ORDER BY name')->fetchAll(\PDO::FETCH_NUM),
            $this->pdo->query('SELECT * FROM posts')->fetchAll(\PDO::FETCH_NUM),
            $this->value('SELECT count(*) FROM comments'),
            $this->value('PRAGMA foreign_keys'),
            $this->value('PRAGMA legacy_alter_table'),
        ], JSON_THROW_ON_ERROR);
    }

    private function fails(string $exception, string $message, \Closure $callback, string $table = 'posts'): void
    {
        $before = $this->snapshot();
        try {
            $this->schema->table($table, $callback);
            $this->fail("Expected: {$message}");
        } catch (\Exception $e) {
            $this->assertInstanceOf($exception, $e, $e->getMessage());
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame($before, $this->snapshot(), 'a failure changes nothing');
    }

    public function test_change_keeps_rows_children_indexes_and_ids(): void
    {
        $this->schema->table('posts', function (Blueprint $t) {
            $t->text('title')->nullable()->change();
            $t->decimal('views', 10, 2)->default(5)->change();
        });

        $this->assertSame([[1, 1, 'A (1), b', 'draft', 7], [2, 2, "It's", 'draft', 9]], $this->pdo->query('SELECT * FROM posts')->fetchAll(\PDO::FETCH_NUM));
        $this->assertSame(3, (int) $this->value('SELECT count(*) FROM comments'), 'children are not deleted');
        $this->assertSame(1, (int) $this->value('PRAGMA foreign_keys'));

        $this->pdo->exec('INSERT INTO posts (user_id, title) VALUES (1, NULL)');
        $this->assertSame([4, 5], $this->pdo->query('SELECT id, views FROM posts WHERE title IS NULL')->fetch(\PDO::FETCH_NUM), 'the id of a deleted row is not used again');
        $names = $this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'posts' AND sql IS NOT NULL ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['posts_status_views_index', 'posts_title_unique'], $names);

        $this->pdo->exec('DELETE FROM users WHERE id = 1'); // the foreign keys still work, in both directions
        $this->assertSame(1, (int) $this->value('SELECT count(*) FROM comments'));
    }

    public function test_the_list_of_an_enum_can_change(): void
    {
        $this->schema->table('posts', fn (Blueprint $t) => $t->enum('status', ['draft', 'live', 'old'])->default('live')->change());
        $this->pdo->exec("INSERT INTO posts (user_id, title, status) VALUES (1, 'n', 'old')");

        $this->fails(\PDOException::class, 'CHECK', fn (Blueprint $t) => $t->enum('status', ['draft', 'live'])->change());
    }

    public function test_a_change_the_rows_do_not_allow_leaves_everything_as_it_was(): void
    {
        $this->schema->table('posts', fn (Blueprint $t) => $t->string('title')->nullable()->change());
        $this->pdo->exec('UPDATE posts SET title = NULL WHERE id = 1');

        $this->fails(\PDOException::class, 'NOT NULL', fn (Blueprint $t) => $t->string('title')->change());
        $this->fails(\InvalidArgumentException::class, 'no column [nope]', fn (Blueprint $t) => $t->string('nope')->change());
        $this->fails(\LogicException::class, 'primary key', fn (Blueprint $t) => $t->id()->change());
        $this->fails(\LogicException::class, 'PRIMARY KEY', fn (Blueprint $t) => $t->string('id')->change());
        $this->fails(\PDOException::class, 'no such table: missing', fn (Blueprint $t) => $t->string('x')->change(), 'missing');
    }

    public function test_foreign_keys_can_be_added_and_dropped(): void
    {
        $this->schema->table('posts', fn (Blueprint $t) => $t->dropForeign(['user_id']));
        $this->pdo->exec("INSERT INTO posts (user_id, title) VALUES (99, 'orphan')");
        $add = fn (Blueprint $t) => $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        $this->fails(\RuntimeException::class, '1 row(s) of [posts] reference a missing row', $add);
        $this->fails(\RuntimeException::class, 'without a unique index', fn (Blueprint $t) => $t->foreign('title')->references('name')->on('users'));
        $this->fails(\InvalidArgumentException::class, 'no foreign key [posts_user_id_foreign]', fn (Blueprint $t) => $t->dropForeign(['user_id']));

        $this->pdo->exec('DELETE FROM posts WHERE user_id = 99');
        $this->schema->table('posts', $add);
        $this->schema->table('comments', fn (Blueprint $t) => $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete());
        $this->pdo->exec('UPDATE comments SET user_id = 1 WHERE id = 3');
        $this->pdo->exec('DELETE FROM users WHERE id = 1');
        $this->assertSame([[3, 2, null]], $this->pdo->query('SELECT * FROM comments')->fetchAll(\PDO::FETCH_NUM));
    }

    public function test_everything_in_one_call(): void
    {
        $this->schema->table('posts', function (Blueprint $t) {
            $t->dropForeign(['user_id']);
            $t->dropColumn('user_id');
            $t->renameColumn('title', 'name');
            $t->string('name', 80)->nullable()->change();
            $t->foreignId('editor_id')->nullable()->constrained('users');
            $t->index('editor_id');
        });

        $this->assertSame(['id', 'name', 'status', 'views', 'editor_id'], $this->schema->getColumnListing('posts'));
        $this->assertSame(3, (int) $this->value('SELECT count(*) FROM comments'));
        $this->assertStringContainsString('`name` VARCHAR(80) NULL', (string) $this->value("SELECT sql FROM sqlite_master WHERE name = 'posts'"));
    }

    public function test_a_table_written_by_hand_keeps_what_the_change_does_not_say(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE odd ( -- a comment, with a comma (
                [first name] TEXT DEFAULT 'a, (b' /* , */ COLLATE NOCASE UNIQUE,
                "say ""hi""" INT CHECK ("say ""hi""" > 0) CHECK ([first name] <> ')'),
                total INT GENERATED ALWAYS AS ("say ""hi""" * 2) STORED,
                code TEXT NOT NULL, PRIMARY KEY (code), CONSTRAINT c CHECK (length(code) > 1)
            ) WITHOUT ROWID
            SQL);
        $this->pdo->exec("INSERT INTO odd VALUES ('Ana', 2, 'xx')");
        $this->pdo->exec('CREATE TABLE log (n INT)');
        $this->pdo->exec('CREATE TRIGGER odd_log AFTER INSERT ON odd BEGIN INSERT INTO log VALUES (new.total); END');
        $this->pdo->exec('CREATE VIEW odd_view AS SELECT total FROM odd');

        $changed = new Schema($this->pdo);
        $changed->table('odd', fn (Blueprint $t) => $t->string('code', 9)->default('yy')->change());
        foreach (['"first name" VARCHAR(30) NULL' => '[first name] TEXT'] as $new => $old) {
            $rebuild = new \Luany\Database\Schema\TableRebuild($this->pdo, 'odd', ['first name' => $new, 'say "hi"' => '"say ""hi""" BIGINT NULL']);
            $rebuild->run();
        }

        $sql = (string) $this->value("SELECT sql FROM sqlite_master WHERE name = 'odd'");
        foreach (['"first name" VARCHAR(30) NULL UNIQUE COLLATE NOCASE', 'BIGINT NULL CHECK ("say ""hi""" > 0) CHECK ([first name] <> \')\')', 'STORED', 'PRIMARY KEY (code)', 'CONSTRAINT c CHECK', 'WITHOUT ROWID'] as $part) {
            $this->assertStringContainsString($part, $sql);
        }
        $this->pdo->exec("INSERT INTO odd (\"first name\", \"say \"\"hi\"\"\") VALUES ('Rui', 5)");
        $this->assertSame(10, (int) $this->value('SELECT n FROM log'), 'the trigger was not run by the copy and still works');
        $this->assertSame(2, (int) $this->value('SELECT count(*) FROM odd_view'));

        $this->pdo->exec('CREATE TABLE inline (user_id INT REFERENCES users (id))');
        $this->fails(\LogicException::class, 'REFERENCES', fn (Blueprint $t) => $t->bigInteger('user_id')->change(), 'inline');
    }

    public function test_inside_a_transaction_a_table_with_children_is_refused(): void
    {
        $this->pdo->beginTransaction();
        $this->fails(\LogicException::class, 'inside a transaction', fn (Blueprint $t) => $t->text('title')->change());
        $this->schema->table('comments', fn (Blueprint $t) => $t->foreignId('post_id')->nullable()->change()); // no children
        $this->pdo->commit();

        $this->assertSame(3, (int) $this->value('SELECT count(*) FROM comments'));
        $this->assertSame(1, (int) $this->value('PRAGMA foreign_keys'));
    }

    public function test_change_is_not_for_create_and_to_sql_changes_nothing(): void
    {
        $before = $this->snapshot();
        $sql    = $this->schema->toSql('posts', fn (Blueprint $t) => $t->text('title')->change(), alter: true);
        $this->assertStringContainsString('`title` TEXT NOT NULL', $sql[0]);
        $this->assertSame($before, $this->snapshot());

        $this->expectException(\LogicException::class);
        $this->schema->create('x', fn (Blueprint $t) => $t->text('title')->change());
    }

    public function test_a_migration_changes_a_parent_table_and_undoes_everything_on_failure(): void
    {
        $dir = sys_get_temp_dir() . '/luany_change_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $head = "<?php use Luany\\Database\\Schema\\{Schema, Blueprint}; return new class extends Luany\\Database\\Migration\\Migration { public function down(\\PDO \$pdo): void {} public function up(\\PDO \$pdo): void { "
            . "Schema::for(\$pdo)->table('posts', fn (Blueprint \$t) => \$t->text('title')->change()); ";
        try {
            file_put_contents($dir . '/2026_01_01_000001_ok.php', $head . '} };');
            (new \Luany\Database\Migration\MigrationRunner($this->pdo, $dir))->run();
            $this->assertStringContainsString('`title` TEXT NOT NULL', (string) $this->value("SELECT sql FROM sqlite_master WHERE name = 'posts'"));
            $this->assertSame(3, (int) $this->value('SELECT count(*) FROM comments'));

            $before = $this->snapshot();
            file_put_contents($dir . '/2026_01_01_000002_fails.php', $head . "throw new \\RuntimeException('stop'); } };");
            try {
                (new \Luany\Database\Migration\MigrationRunner($this->pdo, $dir))->run();
                $this->fail('the migration must fail');
            } catch (\Throwable $e) {
                $this->assertStringContainsString('stop', $e->getMessage());
            }
            $this->assertSame($before, $this->snapshot());
        } finally {
            array_map('unlink', glob($dir . '/*.php') ?: []);
            rmdir($dir);
        }
    }

    public function test_checks_written_by_hand_are_not_lost(): void
    {
        $numbers = implode(', ', range(1, 20000));
        $this->pdo->exec("CREATE TABLE checks (n INT CHECK (n NOT IN ({$numbers})), s TEXT DEFAULT '" . str_repeat('a(', 20000) . "' CHECK (s IN ('a') OR length(s) > 5), e TEXT CHECK ( e IN ('x', 'y)') ))");
        $this->schema->table('checks', function (Blueprint $t) {
            $t->bigInteger('n')->change();
            $t->string('s')->nullable()->change();
            $t->enum('e', ['z'])->change();
        });
        $this->pdo->exec("INSERT INTO checks VALUES (20001, 'a', 'z')");

        foreach (["(5, 'a', 'z')", "(20001, 'b', 'z')", "(20001, 'a', 'x')"] as $row) {
            try {
                $this->pdo->exec("INSERT INTO checks VALUES {$row}");
                $this->fail($row);
            } catch (\PDOException $e) {
                $this->assertStringContainsString('CHECK', $e->getMessage());
            }
        }
    }
}
