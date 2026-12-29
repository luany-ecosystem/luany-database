<?php

namespace Luany\Database\Tests\Integration;

use Luany\Database\Connection;
use Luany\Database\Migration\MigrationRunner;
use Luany\Database\Model;
use Luany\Database\QueryBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

class IntegrationEvent extends Model
{
    protected string $table = 'lu_events';
    protected array $fillable = ['name', 'active', 'meta', 'starts_at'];
    protected bool $timestamps = true;
    protected array $casts = ['active' => 'bool', 'meta' => 'array', 'starts_at' => 'datetime'];

    public function scopeActive(\Luany\Database\ModelQuery $q): void
    {
        $q->where('active', '=', true);
    }
}

class IntegrationTag extends Model
{
    protected string $table = 'lu_tags';
    protected array $fillable = ['name'];
}

class IntegrationArticle extends Model
{
    protected string $table = 'lu_articles';
    protected array $fillable = ['title', 'views'];

    public function tags(): \Luany\Database\Relations\BelongsToMany
    {
        return $this->belongsToMany(IntegrationTag::class, 'lu_article_tag', 'article_id', 'tag_id')->withPivot('weight');
    }
}

class IntegrationAuthor extends Model
{
    protected string $table = 'lu_authors';
    protected array $fillable = ['name'];

    public function books(): \Luany\Database\Relations\HasMany
    {
        return $this->hasMany(IntegrationBook::class, 'author_id');
    }
}

class IntegrationBook extends Model
{
    protected string $table = 'lu_books';
    protected array $fillable = ['author_id', 'title', 'stars'];
}

class IntegrationWidget extends Model
{
    protected string $table = 'lu_widgets';
    protected array $fillable = ['name', 'qty'];
}

class IntegrationNumber extends Model
{
    protected string $table = 'lu_numbers';

    public function same(): \Luany\Database\Relations\BelongsTo
    {
        return $this->belongsTo(IntegrationNumber::class, 'id', 'id');
    }
}

/**
 * Runs against a real MySQL / PostgreSQL server when LUANY_DB_DRIVER is set
 * (see the "drivers" job in .github/workflows/ci.yml). Skipped otherwise.
 *
 *   LUANY_DB_DRIVER=pgsql LUANY_DB_HOST=127.0.0.1 LUANY_DB_PORT=5432 \
 *   LUANY_DB_NAME=luany LUANY_DB_USER=luany LUANY_DB_PASS=secret vendor/bin/phpunit --group integration
 */
#[Group('integration')]
class DriverIntegrationTest extends TestCase
{
    private Connection $conn;
    private string $driver;

    protected function setUp(): void
    {
        $driver = getenv('LUANY_DB_DRIVER') ?: '';
        if ($driver === '' || $driver === 'sqlite') {
            $this->markTestSkipped('Set LUANY_DB_DRIVER=mysql|pgsql to run driver integration tests.');
        }

        $this->driver = $driver;
        $this->conn   = Connection::make([
            'driver'   => $driver,
            'host'     => getenv('LUANY_DB_HOST') ?: '127.0.0.1',
            'port'     => getenv('LUANY_DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
            'database' => getenv('LUANY_DB_NAME') ?: 'luany',
            'username' => getenv('LUANY_DB_USER') ?: 'luany',
            'password' => getenv('LUANY_DB_PASS') ?: 'secret',
        ]);

        $pdo = $this->conn->getPdo();
        $pdo->exec('DROP TABLE IF EXISTS lu_widgets');
        $pdo->exec($driver === 'pgsql'
            ? 'CREATE TABLE lu_widgets (id SERIAL PRIMARY KEY, name VARCHAR(100) NOT NULL, qty INTEGER NULL, is_admin INTEGER NOT NULL DEFAULT 0)'
            : 'CREATE TABLE lu_widgets (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, qty INT NULL, is_admin INT NOT NULL DEFAULT 0) ENGINE=InnoDB');

        Model::setConnection($this->conn);
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->conn->getPdo()->exec('DROP TABLE IF EXISTS lu_widgets');
        }
    }

    private function qb(): QueryBuilder
    {
        return (new QueryBuilder($this->conn))->table('lu_widgets');
    }

    public function test_driver_specific_quoting_round_trip(): void
    {
        $this->assertSame($this->driver, $this->conn->getDriverName());

        $this->qb()->insert(['name' => 'a', 'qty' => 1]);
        $this->qb()->insert(['name' => 'b', 'qty' => null]);

        $rows = $this->qb()->select('lu_widgets.id', 'name AS label')->orderByDesc('id')->get();
        $this->assertSame('b', $rows[0]['label']);

        $this->assertCount(1, $this->qb()->where('qty', '=', null)->get());
        $this->assertSame(1, $this->qb()->where('name', 'like', 'a%')->update(['qty' => 5]));
        $this->assertSame(2, $this->qb()->whereNested(
            fn (QueryBuilder $q) => $q->where('name', '=', 'a')->orWhere('name', '=', 'b')
        )->count());
    }

    public function test_injection_attempts_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->qb()->where('id', '= 0 OR 1=1 OR id =', 0)->get();
    }

    public function test_model_create_update_and_guarding(): void
    {
        $w = IntegrationWidget::create(['name' => 'x', 'qty' => 2, 'is_admin' => 1]);

        $this->assertIsInt($w->getKey());
        $this->assertSame(0, (int) $w->is_admin);

        $w->update(['qty' => 3]);
        $this->assertSame(3, (int) IntegrationWidget::find($w->getKey())->qty);
    }

    public function test_nested_transactions_with_savepoints(): void
    {
        $this->conn->transaction(function (Connection $c) {
            (new QueryBuilder($c))->table('lu_widgets')->insert(['name' => 'outer']);
            try {
                $c->transaction(function (Connection $inner) {
                    (new QueryBuilder($inner))->table('lu_widgets')->insert(['name' => 'inner']);
                    throw new \RuntimeException('inner');
                });
            } catch (\RuntimeException) {
            }
        });

        $names = array_column($this->qb()->orderBy('id')->get(), 'name');
        $this->assertSame(['outer'], $names);
    }

    public function test_migrations_and_drop_all(): void
    {
        $dir = sys_get_temp_dir() . '/luany_int_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $ddl = $this->driver === 'pgsql'
            ? 'CREATE TABLE lu_mig (id SERIAL PRIMARY KEY)'
            : 'CREATE TABLE lu_mig (id INT AUTO_INCREMENT PRIMARY KEY)';
        file_put_contents("{$dir}/2026_01_01_000000_create_lu_mig_table.php", <<<PHP
        <?php
        return new class extends \\Luany\\Database\\Migration\\Migration {
            public function up(\\PDO \$pdo): void  { \$pdo->exec('{$ddl}'); }
            public function down(\\PDO \$pdo): void { \$pdo->exec('DROP TABLE lu_mig'); }
        };
        PHP);

        $pdo    = $this->conn->getPdo();
        $runner = new MigrationRunner($pdo, $dir);

        try {
            $this->assertSame(1, $runner->run());
            $this->assertSame(1, $runner->rollback());
            $this->assertSame(1, $runner->run());

            $runner->dropAll($pdo);

            $tables = $this->driver === 'pgsql'
                ? $pdo->query('SELECT tablename FROM pg_tables WHERE schemaname = current_schema()')->fetchAll(\PDO::FETCH_COLUMN)
                : $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
            $this->assertSame([], $tables);
        } finally {
            array_map('unlink', glob("{$dir}/*.php") ?: []);
            rmdir($dir);
        }
    }

    public function test_casts_timestamps_and_scopes_on_real_driver(): void
    {
        $pdo = $this->conn->getPdo();
        $pdo->exec('DROP TABLE IF EXISTS lu_events');
        $pdo->exec($this->driver === 'pgsql'
            ? 'CREATE TABLE lu_events (id SERIAL PRIMARY KEY, name VARCHAR(50), active BOOLEAN, meta JSONB, starts_at TIMESTAMP, created_at TIMESTAMP, updated_at TIMESTAMP)'
            : 'CREATE TABLE lu_events (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50), active TINYINT(1), meta JSON, starts_at DATETIME, created_at DATETIME, updated_at DATETIME) ENGINE=InnoDB');

        try {
            IntegrationEvent::create(['name' => 'on', 'active' => true, 'meta' => ['seats' => 3], 'starts_at' => new \DateTimeImmutable('2026-12-01 18:30:00')]);
            IntegrationEvent::create(['name' => 'off', 'active' => false]);

            $events = IntegrationEvent::active()->get();
            $this->assertCount(1, $events);

            $e = $events[0];
            $this->assertTrue($e->active);
            $this->assertSame(['seats' => 3], $e->meta);
            $this->assertSame('2026-12-01 18:30:00', $e->starts_at->format('Y-m-d H:i:s'));
            $this->assertNotNull($e->getRawAttribute('created_at'));

            $e->name = 'renamed';
            $this->assertTrue($e->save());
            $this->assertSame('renamed', IntegrationEvent::findOrFail($e->getKey())->name);
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS lu_events');
        }
    }

    public function test_joins_aggregates_and_many_to_many_on_real_driver(): void
    {
        $pdo = $this->conn->getPdo();
        $id  = $this->driver === 'pgsql' ? 'SERIAL PRIMARY KEY' : 'INT AUTO_INCREMENT PRIMARY KEY';
        foreach (['lu_article_tag', 'lu_articles', 'lu_tags'] as $t) {
            $pdo->exec("DROP TABLE IF EXISTS {$t}");
        }
        $pdo->exec("CREATE TABLE lu_articles (id {$id}, title VARCHAR(50), views INT)");
        $pdo->exec("CREATE TABLE lu_tags (id {$id}, name VARCHAR(50))");
        $pdo->exec('CREATE TABLE lu_article_tag (article_id INT, tag_id INT, weight INT)');

        try {
            $a = IntegrationArticle::create(['title' => 'a', 'views' => 10]);
            $b = IntegrationArticle::create(['title' => 'b', 'views' => 30]);
            $php = IntegrationTag::create(['name' => 'php']);
            $sql = IntegrationTag::create(['name' => 'sql']);

            $a->tags()->attach([$php->getKey() => ['weight' => 2], $sql->getKey() => ['weight' => 1]]);
            $b->tags()->sync([$php->getKey()]);

            $loaded = IntegrationArticle::with('tags')->orderBy('id')->get();
            $this->assertSame(['php', 'sql'], array_map(fn ($t) => $t->name, $loaded[0]->tags));
            $this->assertSame(2, (int) $loaded[0]->tags[0]->pivot['weight']);
            $this->assertCount(1, $loaded[1]->tags);

            $perTag = (new \Luany\Database\QueryBuilder($this->conn))->table('lu_tags AS t')
                ->select('t.name')
                ->selectRaw('COUNT(*) AS uses')
                ->join('lu_article_tag AS at', 'at.tag_id', '=', 't.id')
                ->groupBy('t.name')
                ->havingRaw('COUNT(*) > ?', [1])
                ->get();
            $this->assertSame([['name' => 'php', 'uses' => 2]], array_map(
                fn ($r) => ['name' => $r['name'], 'uses' => (int) $r['uses']],
                $perTag
            ));

            $this->assertSame(40, IntegrationArticle::query()->sum('views'));
            $this->assertSame(20.0, IntegrationArticle::query()->avg('views'));
        } finally {
            foreach (['lu_article_tag', 'lu_articles', 'lu_tags'] as $t) {
                $pdo->exec("DROP TABLE IF EXISTS {$t}");
            }
        }
    }

    public function test_upsert_where_has_with_count_and_constrained_eager_on_real_driver(): void
    {
        $pdo = $this->conn->getPdo();
        $id  = $this->driver === 'pgsql' ? 'SERIAL PRIMARY KEY' : 'INT AUTO_INCREMENT PRIMARY KEY';
        foreach (['lu_books', 'lu_authors', 'lu_stock'] as $t) {
            $pdo->exec("DROP TABLE IF EXISTS {$t}");
        }
        $pdo->exec("CREATE TABLE lu_authors (id {$id}, name VARCHAR(50))");
        $pdo->exec("CREATE TABLE lu_books (id {$id}, author_id INT, title VARCHAR(50), stars INT)");
        $pdo->exec('CREATE TABLE lu_stock (sku VARCHAR(10) PRIMARY KEY, qty INT, price INT)');

        try {
            $qb = fn () => (new \Luany\Database\QueryBuilder($this->conn))->table('lu_stock');
            $qb()->insert([['sku' => 'A', 'qty' => 1, 'price' => 10], ['sku' => 'B', 'qty' => 2, 'price' => 20]]);
            $qb()->upsert([['sku' => 'A', 'qty' => 9, 'price' => 11], ['sku' => 'C', 'qty' => 3, 'price' => 30]], ['sku'], ['price']);

            $stock = array_map(fn ($r) => [$r['sku'], (int) $r['qty'], (int) $r['price']], $qb()->orderBy('sku')->get());
            $this->assertSame([['A', 1, 11], ['B', 2, 20], ['C', 3, 30]], $stock);

            $ana = IntegrationAuthor::create(['name' => 'Ana']);
            IntegrationAuthor::create(['name' => 'Rui']);
            IntegrationBook::create(['author_id' => $ana->getKey(), 'title' => 'x', 'stars' => 5]);
            IntegrationBook::create(['author_id' => $ana->getKey(), 'title' => 'y', 'stars' => 2]);

            $this->assertSame(['Ana'], array_map(
                fn ($a) => $a->name,
                IntegrationAuthor::query()->whereHas('books', fn ($q) => $q->where('stars', '>=', 4))->get()
            ));
            $this->assertSame(['Rui'], array_map(fn ($a) => $a->name, IntegrationAuthor::query()->doesntHave('books')->get()));

            $counted = IntegrationAuthor::query()->withCount('books')->orderBy('id')->get();
            $this->assertSame([2, 0], array_map(fn ($a) => (int) $a->books_count, $counted));

            $eager = IntegrationAuthor::with(['books' => fn ($q) => $q->where('stars', '>=', 4)])->orderBy('id')->get();
            $this->assertSame(['x'], array_map(fn ($b) => $b->title, $eager[0]->books));
        } finally {
            foreach (['lu_books', 'lu_authors', 'lu_stock'] as $t) {
                $pdo->exec("DROP TABLE IF EXISTS {$t}");
            }
        }
    }

    public function test_schema_builder_on_real_driver(): void
    {
        $schema = \Luany\Database\Schema\Schema::for($this->conn);
        $schema->dropIfExists('lu_sb_posts');
        $schema->dropIfExists('lu_sb_users');

        try {
            $schema->create('lu_sb_users', function (\Luany\Database\Schema\Blueprint $t) {
                $t->id();
                $t->string('email')->unique();
                $t->timestamps();
            });
            $schema->create('lu_sb_posts', function (\Luany\Database\Schema\Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('lu_sb_users')->cascadeOnDelete();
                $t->string('title');
                $t->decimal('price', 8, 2)->default(0);
                $t->boolean('published')->default(false);
                $t->enum('status', ['draft', 'live'])->default('draft');
                $t->json('meta')->nullable();
                $t->uuid('ref')->nullable();
                $t->dateTime('due_at')->nullable();
                $t->timestamp('seen_at')->nullable()->useCurrent();
                $t->morphs('owner');
                $t->timestamps();
                $t->softDeletes();
            });

            $this->assertTrue($schema->hasTable('lu_sb_posts'));
            $this->assertTrue($schema->hasColumn('lu_sb_posts', 'owner_id'));

            $pdo = $this->conn->getPdo();
            $pdo->exec("INSERT INTO lu_sb_users (email) VALUES ('a@x.ao')");
            $userId = (int) $pdo->query("SELECT id FROM lu_sb_users WHERE email = 'a@x.ao'")->fetchColumn();
            $pdo->exec("INSERT INTO lu_sb_posts (user_id, title, owner_type, owner_id) VALUES ({$userId}, 't', 'x', 1)");

            $row = $pdo->query('SELECT price, published, status FROM lu_sb_posts')->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame(0.0, (float) $row['price']);
            $this->assertFalse((bool) $row['published']);
            $this->assertSame('draft', $row['status']);

            $pdo->exec('DELETE FROM lu_sb_users');
            $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM lu_sb_posts')->fetchColumn(), 'ON DELETE CASCADE');

            $schema->table('lu_sb_posts', function (\Luany\Database\Schema\Blueprint $t) {
                $t->string('subtitle')->nullable();
                $t->renameColumn('title', 'headline');
                $t->dropColumn('meta');
                $t->index('subtitle');
            });
            $columns = $schema->getColumnListing('lu_sb_posts');
            $this->assertContains('headline', $columns);
            $this->assertContains('subtitle', $columns);
            $this->assertNotContains('meta', $columns);

            $schema->table('lu_sb_posts', function (\Luany\Database\Schema\Blueprint $t) {
                $t->dropIndex('subtitle');
                $t->dropForeign('user_id');
            });
        } finally {
            $schema->dropIfExists('lu_sb_posts');
            $schema->dropIfExists('lu_sb_users');
        }

        $this->assertFalse($schema->hasTable('lu_sb_posts'));
    }

    public function test_reconnects_after_the_server_drops_the_connection(): void
    {
        // A second session kills ours, as wait_timeout or a database restart would.
        $id = $this->conn->execute($this->driver === 'pgsql' ? 'SELECT pg_backend_pid() AS id' : 'SELECT CONNECTION_ID() AS id')->fetch()['id'];
        $killer = $this->otherConnection();
        $killer->getPdo()->exec($this->driver === 'pgsql' ? 'SELECT pg_terminate_backend(' . (int) $id . ')' : 'KILL ' . (int) $id);
        usleep(200_000);

        $row = $this->conn->execute('SELECT 41 + 1 AS answer')->fetch();

        $this->assertSame(42, (int) $row['answer']);
        $this->assertSame(1, $this->conn->reconnects());
    }

    public function test_a_lost_connection_inside_a_transaction_is_not_retried(): void
    {
        $id = $this->conn->execute($this->driver === 'pgsql' ? 'SELECT pg_backend_pid() AS id' : 'SELECT CONNECTION_ID() AS id')->fetch()['id'];
        $this->conn->beginTransaction();
        $this->otherConnection()->getPdo()->exec($this->driver === 'pgsql' ? 'SELECT pg_terminate_backend(' . (int) $id . ')' : 'KILL ' . (int) $id);
        usleep(200_000);

        try {
            $this->conn->execute('SELECT 1');
            $this->fail('a statement inside the lost transaction must fail');
        } catch (\PDOException $e) {
            $this->assertTrue(Connection::causedByLostConnection($e), $e->getMessage());
        }
        $this->assertSame(0, $this->conn->reconnects());

        $this->conn->reconnect();
        $this->assertSame(0, $this->conn->transactionLevel());
    }

    private function otherConnection(): Connection
    {
        return Connection::make([
            'driver'   => $this->driver,
            'host'     => getenv('LUANY_DB_HOST') ?: '127.0.0.1',
            'port'     => getenv('LUANY_DB_PORT') ?: ($this->driver === 'pgsql' ? '5432' : '3306'),
            'database' => getenv('LUANY_DB_NAME') ?: 'luany',
            'username' => getenv('LUANY_DB_USER') ?: 'luany',
            'password' => getenv('LUANY_DB_PASS') ?: 'secret',
        ]);
    }

    // ── Known limitations fixed in 1.14 ─────────────────────────────────────

    private function numbers(int $rows): void
    {
        $this->conn->getPdo()->exec('DROP TABLE IF EXISTS lu_numbers');
        $this->conn->getPdo()->exec('CREATE TABLE lu_numbers (id INT PRIMARY KEY, name VARCHAR(100) NOT NULL)');
        $digits = '(SELECT 0 AS d' . implode('', array_map(fn ($d) => " UNION ALL SELECT {$d}", range(1, 9))) . ')';
        $this->conn->getPdo()->exec("INSERT INTO lu_numbers SELECT n, CONCAT('row ', n) FROM (SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d AS n
            FROM {$digits} a, {$digits} b, {$digits} c, {$digits} e, {$digits} f) x WHERE n < {$rows}");
    }

    public function test_a_streamed_cursor_does_not_hold_the_result_in_memory(): void
    {
        $this->numbers(70000);
        $query = (new QueryBuilder($this->conn))->table('lu_numbers')->where('id', '>=', 1)->where('name', '!=', "it's")->orderBy('id');

        memory_reset_peak_usage();
        $start = memory_get_usage();
        $seen  = 0;
        foreach ($query->cursor(stream: true) as $row) {
            $this->assertSame(++$seen, $row['id']);
            if ($seen % 20000 === 0) { // the connection is free for other queries
                $this->assertSame('row 5', (new QueryBuilder($this->conn))->table('lu_numbers')->where('id', '=', 5)->first()['name']);
                (new QueryBuilder($this->conn))->table('lu_numbers')->where('id', '=', $seen)->update(['name' => 'changed']);
            }
        }
        $this->assertSame(69999, $seen);
        $this->assertLessThan(3 * 1024 * 1024, memory_get_peak_usage() - $start);

        foreach ($query->cursor(stream: true) as $row) {
            break; // stopping early leaves nothing behind
        }
        $this->assertSame(3, (new QueryBuilder($this->conn))->table('lu_numbers')->where('name', '=', 'changed')->count());

        $this->expectException(\LogicException::class);
        $this->conn->transaction(fn () => iterator_to_array($query->cursor(stream: true)));
    }

    public function test_distinct_count_with_repeated_column_names(): void
    {
        $this->numbers(30);
        $join = fn () => (new QueryBuilder($this->conn))->table('lu_numbers')->alias('a')->join('lu_numbers AS b', 'b.id', '=', 'a.id')->where('a.id', '<', 20)->distinct();
        $this->assertSame(20, $join()->count());
        $this->assertSame(20, $join()->select('a.id', 'b.id')->count());
        $this->assertSame(20, $join()->paginate(5, 1)->total);
        $this->assertSame(20, $this->conn->transaction(fn () => $join()->count()));
        $this->assertSame($join()->select('a.id')->limit(7)->count(), $join()->limit(7)->count());
    }

    public function test_eager_loading_more_parents_than_a_query_has_parameters(): void
    {
        $this->numbers(70000);
        $numbers = IntegrationNumber::with(['same' => fn ($q) => $q->select('name')])->orderBy('id')->get();
        foreach ([0, 29999, 30000, 65535, 69999] as $id) {
            $this->assertSame("row {$id}", $numbers[$id]->same->name);
        }
    }

    // ── 1.15: locks and atomic changes ──────────────────────────────────────

    private function secondConnection(): Connection
    {
        $other = Connection::make(['driver' => $this->driver, 'host' => getenv('LUANY_DB_HOST') ?: '127.0.0.1', 'port' => getenv('LUANY_DB_PORT'),
            'database' => getenv('LUANY_DB_NAME') ?: 'luany', 'username' => getenv('LUANY_DB_USER') ?: 'luany', 'password' => getenv('LUANY_DB_PASS') ?: 'secret']);
        $other->getPdo()->exec($this->driver === 'pgsql' ? "SET lock_timeout = '300ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');

        return $other;
    }

    public function test_row_locks_hold_until_the_transaction_ends(): void
    {
        $this->numbers(10);
        $other = $this->secondConnection();
        $row   = fn (Connection $c, int $id = 1) => (new QueryBuilder($c))->table('lu_numbers')->where('id', '=', $id);
        $waits = function (\Closure $work) use ($other): bool {
            try {
                $other->transaction($work);
                return false;
            } catch (\PDOException) {
                return true; // lock timeout
            }
        };

        $this->conn->transaction(function () use ($row, $other, $waits) {
            $this->assertSame('row 1', $row($this->conn)->lockForUpdate()->first()['name']);
            $this->assertTrue($waits(fn () => $row($other)->lockForUpdate()->first()));
            $this->assertTrue($waits(fn () => $row($other)->update(['name' => 'x'])));
            $this->assertFalse($waits(fn () => $row($other, 2)->lockForUpdate()->first()));
            $this->assertSame('row 1', $row($other)->first()['name']); // a plain read does not wait
        });
        $this->conn->transaction(function () use ($row, $other, $waits) {
            $row($this->conn)->sharedLock()->first();
            $this->assertFalse($waits(fn () => $row($other)->sharedLock()->first()));
            $this->assertTrue($waits(fn () => $row($other)->update(['name' => 'x'])));
        });
        $this->assertFalse($waits(fn () => $row($other)->lockForUpdate()->first()));
        $this->assertSame(1, $this->conn->transaction(fn () => $row($this->conn)->lockForUpdate()->paginate(5, 1)->total));
    }

    public function test_increment_keeps_every_digit(): void
    {
        $pdo = $this->conn->getPdo();
        $pdo->exec('DROP TABLE IF EXISTS lu_numbers');
        $pdo->exec('CREATE TABLE lu_numbers (id INT PRIMARY KEY, stock INT NOT NULL, money DECIMAL(30, 4) NOT NULL)');
        $pdo->exec("INSERT INTO lu_numbers VALUES (1, 5, 12345678901234567890.1234)");
        $row = fn () => (new QueryBuilder($this->conn))->table('lu_numbers')->where('id', '=', 1);

        $this->assertSame(1, $row()->increment('money', '0.0001'));
        $this->assertSame('12345678901234567890.1235', $row()->first()['money']);
        $this->assertSame(1, $row()->decrement('stock', 2));
        $this->assertSame(1, $row()->where('stock', '>=', 3)->decrement('stock', 3));
        $this->assertSame(0, $row()->where('stock', '>=', 1)->decrement('stock'));
        $this->assertSame(0, $row()->first()['stock']);
        $this->assertCount(1, $row()->whereBetween('money', [1, '99999999999999999999.5'])->get());
    }

    public function test_columns_of_a_table_with_rows_can_change(): void
    {
        $schema = \Luany\Database\Schema\Schema::for($this->conn);
        $schema->dropIfExists('lu_changes');
        $schema->create('lu_changes', function (\Luany\Database\Schema\Blueprint $t) {
            $t->id();
            $t->string('code', 20)->default('7');
            $t->enum('state', ['on', 'off'])->default('on');
            $t->boolean('active')->default(true);
            $t->tinyInteger('flag')->default(1);
            $t->string('note', 100)->nullable()->index();
        });
        $pdo = $this->conn->getPdo();
        $row = fn () => $pdo->query('SELECT * FROM lu_changes ORDER BY id')->fetch(\PDO::FETCH_ASSOC);
        $pdo->exec("INSERT INTO lu_changes (code, note) VALUES ('42', 'a long note')");

        try {
            $schema->table('lu_changes', function (\Luany\Database\Schema\Blueprint $t) {
                $t->integer('code')->default(9)->change();
                $t->enum('state', ['on', 'off', 'idle'])->default('idle')->change();
                $t->integer('active')->change();
                $t->boolean('flag')->default(false)->change();
                $t->text('extra')->nullable();
            });
            $pdo->exec("INSERT INTO lu_changes (active) VALUES (5)");
            $this->assertSame([42, 'on', 1, 1, 'a long note'], [(int) $row()['code'], $row()['state'], (int) $row()['active'], (int) $row()['flag'], $row()['note']]);
            $new = $pdo->query('SELECT * FROM lu_changes WHERE active = 5')->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame([9, 'idle', 0], [(int) $new['code'], $new['state'], (int) $new['flag']]);

            foreach ([
                'a value too long is not cut' => fn ($t) => $t->string('note', 3)->nullable()->change(),
                'a NULL is refused'           => fn ($t) => $t->string('note', 100)->change(),
                'a value left out of an enum' => fn ($t) => $t->enum('state', ['on', 'off'])->change(),
                'the auto-increment id'       => fn ($t) => $t->string('id')->change(),
            ] as $case => $change) {
                try {
                    $schema->table('lu_changes', $change);
                    $this->fail($case);
                } catch (\PDOException | \LogicException) {
                    $this->assertSame('a long note', $row()['note'], $case);
                }
            }

            $schema->table('lu_changes', fn ($t) => $t->string('state', 9)->change()); // no longer an enum
            $pdo->exec("INSERT INTO lu_changes (active, state) VALUES (6, 'other')");
            $this->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM lu_changes')->fetchColumn());
        } finally {
            $schema->dropIfExists('lu_changes');
        }
    }

    public function test_a_column_can_be_renamed_and_changed_in_one_call(): void
    {
        $schema = \Luany\Database\Schema\Schema::for($this->conn);
        $schema->dropIfExists('lu_changes');
        $schema->create('lu_changes', function (\Luany\Database\Schema\Blueprint $t) {
            $t->id();
            $t->enum('status', ['a', 'b'])->default('a');
            $t->boolean('active')->default(true);
        });
        $pdo = $this->conn->getPdo();
        $pdo->exec("INSERT INTO lu_changes (status) VALUES ('b')");

        try {
            try {
                $schema->table('lu_changes', function (\Luany\Database\Schema\Blueprint $t) {
                    $t->renameColumn('id', 'temporary');
                    $t->renameColumn('temporary', 'num');
                    $t->bigInteger('num')->change();
                });
                $this->fail('the auto-increment would be lost');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('auto-increment', $e->getMessage());
            }
            $this->assertSame(['id', 'status', 'active'], $schema->getColumnListing('lu_changes'), 'nothing was renamed');

            $schema->table('lu_changes', function (\Luany\Database\Schema\Blueprint $t) {
                $t->renameColumn('status', 'state');
                $t->renameColumn('active', 'level');
                $t->enum('state', ['a', 'b', 'c'])->change();
                $t->tinyInteger('level')->change();
            });
            $pdo->exec("INSERT INTO lu_changes (state, level) VALUES ('c', 7)");
            $rows = array_map(fn (array $r) => [(int) $r[0], $r[1], (int) $r[2]], $pdo->query('SELECT id, state, level FROM lu_changes ORDER BY id')->fetchAll(\PDO::FETCH_NUM));
            $this->assertSame([[1, 'b', 1], [2, 'c', 7]], $rows);
        } finally {
            $schema->dropIfExists('lu_changes');
        }
    }
}
