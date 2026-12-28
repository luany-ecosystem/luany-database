<?php

namespace Luany\Database\Tests\Integration;

use Luany\Database\Concerns\SoftDeletes;
use Luany\Database\Connection;
use Luany\Database\Migration\MigrationRunner;
use Luany\Database\Model;
use Luany\Database\ModelQuery;
use Luany\Database\QueryBuilder;
use Luany\Database\Relations\BelongsToMany;
use Luany\Database\Relations\HasMany;
use Luany\Database\Relations\HasManyThrough;
use Luany\Database\Schema\Blueprint;
use Luany\Database\Schema\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

class AuditCountry extends Model
{
    protected string $table = 'au_countries';
    protected array $guarded = [];

    public function posts(): HasManyThrough
    {
        return $this->hasManyThrough(AuditPost::class, AuditUser::class, 'country_id', 'user_id');
    }
}

class AuditUser extends Model
{
    use SoftDeletes;

    protected string $table = 'au_users';
    protected array $guarded = [];
    protected array $hidden = ['secret'];

    public function getLabelAttribute(): string
    {
        return 'user ' . $this->name;
    }

    public function posts(): HasMany
    {
        return $this->hasMany(AuditPost::class, 'user_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(AuditRole::class, 'au_role_user', 'user_id', 'role_id')->withPivot('level');
    }
}

class AuditPost extends Model
{
    use SoftDeletes;

    protected string $table = 'au_posts';
    protected array $guarded = [];
    protected array $casts = ['price' => 'decimal:2', 'seen_at' => 'datetime'];

    public function comments(): HasMany
    {
        return $this->hasMany(AuditComment::class, 'post_id');
    }
}

class AuditComment extends Model
{
    protected string $table = 'au_comments';
    protected array $guarded = [];
}

class AuditRole extends Model
{
    protected string $table = 'au_roles';
    protected array $guarded = [];
}

/**
 * One test per defect found by the audit of 2026-12-28. Runs on SQLite by
 * default and on the server named by LUANY_DB_DRIVER (see DriverIntegrationTest).
 */
#[Group('integration')]
class AuditTest extends TestCase
{
    private Connection $db;
    private string $driver;

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        $this->driver = getenv('LUANY_DB_DRIVER') ?: 'sqlite';
        $this->db     = $this->connect();
        Model::setConnection($this->db);
        (new MigrationRunner($this->db->getPdo(), '/none'))->dropAll($this->db->getPdo());

        $schema = new Schema($this->db->getPdo());
        $schema->create('au_countries', function (Blueprint $t) { $t->id(); $t->string('name'); });
        $schema->create('au_users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('phone')->nullable();
            $t->string('secret')->nullable();
            $t->bigInteger('country_id')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        $schema->create('au_posts', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('user_id');
            $t->string('title');
            $t->decimal('price', 20, 2)->default(0);
            $t->boolean('paid')->default(false);
            $t->dateTime('seen_at')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        $schema->create('au_comments', function (Blueprint $t) { $t->id(); $t->bigInteger('post_id'); });
        $schema->create('au_roles', function (Blueprint $t) { $t->id(); $t->string('name'); });
        $schema->create('au_role_user', function (Blueprint $t) {
            $t->bigInteger('user_id');
            $t->bigInteger('role_id');
            $t->string('level')->default('low');
            $t->unique(['user_id', 'role_id']);
        });

        // Ana (a1 with a comment, a2, trashed), Bob (b1), Cat (no posts).
        foreach (['Ana', 'Bob', 'Cat'] as $name) {
            AuditUser::create(['name' => $name]);
        }
        foreach ([[1, 'a1'], [1, 'a2'], [1, 'trashed'], [2, 'b1']] as [$user, $title]) {
            AuditPost::create(['user_id' => $user, 'title' => $title]);
        }
        AuditPost::find(3)?->delete();
        AuditComment::create(['post_id' => 1]);
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $dir) {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    private function connect(): Connection
    {
        return Connection::make($this->driver === 'sqlite' ? ['driver' => 'sqlite', 'database' => ':memory:'] : [
            'driver'   => $this->driver,
            'host'     => getenv('LUANY_DB_HOST') ?: '127.0.0.1',
            'port'     => getenv('LUANY_DB_PORT') ?: ($this->driver === 'pgsql' ? '5432' : '3306'),
            'database' => getenv('LUANY_DB_NAME') ?: 'luany',
            'username' => getenv('LUANY_DB_USER') ?: 'luany',
            'password' => getenv('LUANY_DB_PASS') ?: 'secret',
        ]);
    }

    private function table(string $name): QueryBuilder
    {
        return (new QueryBuilder($this->db))->table($name);
    }

    /**
     * @param iterable<Model> $models
     * @return list<string>
     */
    private function names(iterable $models, string $column = 'name'): array
    {
        $names = [];
        foreach ($models as $model) {
            $names[] = (string) $model->{$column};
        }
        sort($names);

        return $names;
    }

    // ── orWhere() never escapes what the framework adds ───────────────────────

    public function test_chunk_by_id_ends(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->table('au_roles')->insert(['name' => 'r' . $i]);
        }
        $seen = [];
        $calls = 0;
        $this->table('au_roles')->where('name', '!=', 'x')->orWhere('name', 'r1')->chunkById(3, function (array $rows) use (&$seen, &$calls) {
            array_push($seen, ...array_column($rows, 'id'));

            return ++$calls < 10;
        });
        $this->assertSame(range(1, 10), array_map('intval', $seen));

        $count = 0;
        $this->table('au_roles')->orderBy('id')->limit(4)->chunk(3, function (array $rows) use (&$count) { $count += count($rows); });
        $this->table('au_roles')->limit(4)->chunkById(3, function (array $rows) use (&$count) { $count += count($rows); });
        $this->assertSame(8, $count, 'limit() counts in chunk() and chunkById()');
    }

    public function test_or_where_stays_inside_soft_deletes_find_and_relations(): void
    {
        $query = fn () => AuditPost::query()->where('title', 'a1')->orWhere('title', 'trashed');
        $this->assertSame(['a1'], $this->names($query()->get(), 'title'));
        $this->assertSame(1, $query()->count());
        $this->assertSame('b1', AuditPost::query()->where('title', 'a1')->orWhere('title', 'b1')->find(4)?->title);

        $or = fn (ModelQuery $q) => $q->where('title', 'a1')->orWhere('title', 'trashed');
        $this->assertSame(['Ana'], $this->names(AuditUser::query()->whereHas('posts', $or)->get()));
        $users = AuditUser::query()->withCount(['posts' => $or])->with(['posts' => $or])->orderBy('id')->get();
        $this->assertSame([1, 0, 0], array_map(fn ($u) => (int) $u->posts_count, $users));
        $this->assertSame([['a1'], [], []], array_map(fn ($u) => $this->names($u->posts, 'title'), $users));
    }

    public function test_where_doesnt_have_through_two_levels(): void
    {
        $this->assertSame(['Bob', 'Cat'], $this->names(AuditUser::query()->whereDoesntHave('posts.comments')->get()));
        $this->assertSame(['Ana'], $this->names(AuditUser::query()->whereHas('posts.comments')->get()));
    }

    public function test_two_tables_with_deleted_at(): void
    {
        AuditCountry::create(['name' => 'AO']);
        AuditUser::query()->whereIn('id', [1, 2])->update(['country_id' => 1]);
        $titles = fn () => $this->names(AuditCountry::find(1)?->posts ?? [], 'title');
        $this->assertSame(['a1', 'a2', 'b1'], $titles());
        $this->assertCount(3, AuditUser::query()->select('au_users.*')->join('au_posts', 'au_posts.user_id', '=', 'au_users.id')->where('title', '!=', 'trashed')->get());

        AuditUser::find(2)?->delete();
        $this->assertSame(['a1', 'a2'], $titles(), 'not through a deleted user');
        $this->assertSame(['a1', 'a2'], $this->names(AuditCountry::with('posts')->get()[0]->posts, 'title'));
        AuditUser::find(1)?->delete();
        $this->assertSame([], AuditCountry::query()->whereHas('posts')->get());
    }

    // ── Writes ────────────────────────────────────────────────────────────────

    public function test_update_and_delete_refuse_a_limit(): void
    {
        foreach (['delete' => [], 'update' => [['title' => 'x']]] as $method => $arguments) {
            try {
                $this->table('au_posts')->limit(1)->{$method}(...$arguments);
                $this->fail($method);
            } catch (\LogicException $e) {
                $this->assertStringContainsString('limit()', $e->getMessage());
            }
        }
        $this->assertSame(4, $this->table('au_posts')->count());
    }

    public function test_text_changes_are_saved(): void
    {
        $user = AuditUser::find(1);
        foreach (['01234', '1234', '1e3', '1000', '12345678901234567890', '12345678901234567891'] as $phone) {
            $user->phone = $phone;
            $user->save();
            $this->assertSame($phone, AuditUser::find(1)?->phone);
        }

        $post = AuditPost::find(1);
        $post->price   = '0';
        $post->user_id = '1';
        $this->assertFalse($post->isDirty(), 'the same numbers');
    }

    public function test_bulk_delete_respects_soft_deletes(): void
    {
        $this->assertSame(1, AuditPost::query()->where('title', 'b1')->delete());
        $this->assertSame(['b1', 'trashed'], $this->names(AuditPost::query()->onlyTrashed()->get(), 'title'));
        $this->assertSame(4, AuditPost::query()->withTrashed()->paginate(2)->total);

        $this->assertSame(2, AuditPost::query()->onlyTrashed()->forceDelete());
        $this->assertSame(2, $this->table('au_posts')->count());
        $this->assertSame(1, AuditComment::query()->delete());
    }

    public function test_a_trashed_model_can_be_edited(): void
    {
        $post = AuditPost::query()->onlyTrashed()->first();
        $post->title = 'edited';
        $post->save();
        $this->assertSame('edited', $this->table('au_posts')->where('id', 3)->first()['title'] ?? null);

        $post->title = 'again';
        $post->restore();
        $this->assertTrue($post->isDirty('title'));
        $post->save();
        $this->assertSame('again', AuditPost::find(3)?->title);
    }

    public function test_a_model_without_its_key_cannot_be_saved(): void
    {
        $post = AuditPost::query()->select('title')->first();
        $post->title = 'x';
        $this->expectException(\LogicException::class);
        $post->save();
    }

    public function test_pivot_models_and_changed_columns(): void
    {
        $user  = AuditUser::find(1);
        $roles = array_map(fn ($n) => AuditRole::create(['name' => $n]), ['a', 'b', 'c']);
        $user->roles()->attach($roles[0]);
        $user->roles()->attach([$roles[1], $roles[2]]);
        $this->assertSame(1, $user->roles()->detach($roles[2]));

        $changes = $user->roles()->sync([1 => ['level' => 'boss'], 2 => ['level' => 'low']]);
        $this->assertSame(['attached' => [], 'detached' => [], 'updated' => [1]], $changes);
        $this->assertSame('boss', $this->table('au_role_user')->where('role_id', 1)->first()['level'] ?? null);

        try {
            $user->roles()->attach([3 => ['level' => 'x'], 1 => []]);
            $this->fail('duplicate');
        } catch (\PDOException) {
            $this->assertSame(2, $this->table('au_role_user')->count(), 'all or none');
        }
    }

    // ── Values ────────────────────────────────────────────────────────────────

    public function test_booleans_and_floats_as_values(): void
    {
        $this->assertSame(4, $this->table('au_posts')->where('paid', '=', false)->count());
        $this->table('au_posts')->where('id', 1)->update(['paid' => true, 'price' => 20.5]);
        $this->table('au_posts')->where('id', 2)->update(['paid' => false, 'price' => 30]);
        $this->assertSame(1, $this->table('au_posts')->where('paid', true)->count());

        $this->assertCount(1, $this->table('au_posts')->select('user_id')->groupBy('user_id')->havingRaw('SUM(price) > ?', [40.5])->get());
        $this->assertSame(2, $this->table('au_posts')->whereRaw('price * 2 > ?', [40.5])->count());
        $this->assertSame(2, $this->table('au_posts')->whereRaw('price + 0 < ?', [5.0])->count());
        $row = $this->table('au_posts')->whereRaw("title <> '?:x' AND price = ? AND title = ?", [20.5, 'a1'])->first();
        $this->assertSame('a1', $row['title'] ?? null);
        $this->assertSame(1, $this->table('au_posts')->whereRaw('price = :p AND title = :t', ['p' => 20.5, 't' => 'a1'])->count());
    }

    public function test_decimals_keep_their_digits_and_dates_their_instant(): void
    {
        foreach (['12345678901234567.89' => '12345678901234567.89', '1.005' => '1.01', '9.999' => '10.00', '-0.001' => '0.00', '5' => '5.00', '-2.345' => '-2.35'] as $raw => $read) {
            $this->assertSame($read, AuditPost::hydrateFromRow(['price' => (string) $raw])->price);
        }

        $zone = date_default_timezone_get();
        try {
            date_default_timezone_set('Africa/Luanda');
            $post = AuditPost::find(1);
            $post->seen_at = new \DateTimeImmutable('2026-01-01 12:00', new \DateTimeZone('America/Bogota'));
            $post->save();
            $this->assertSame('2026-01-01 18:00', AuditPost::find(1)?->seen_at->format('Y-m-d H:i'));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function test_models_as_json(): void
    {
        $user = AuditUser::find(1);
        $user->secret = 'x';
        $json = json_decode((string) json_encode(['user' => $user]), true);
        $this->assertSame('Ana', $json['user']['name']);
        $this->assertArrayNotHasKey('secret', $json['user']);
        $this->assertSame('Ana', json_decode((string) json_encode(AuditUser::query()->orderBy('id')->paginate(1)), true)['data'][0]['name']);
        $this->assertSame('user Ana', $user->label ?? 'none');
    }

    // ── Queries ───────────────────────────────────────────────────────────────

    public function test_edges_of_pages_and_copies(): void
    {
        $this->assertSame([], AuditPost::query()->paginate(15, PHP_INT_MAX)->data);
        $this->assertCount(3, $this->table('au_posts')->orderBy('id')->offset(1)->get());
        $this->assertSame('1', (string) ($this->table('au_posts')->selectRaw('? AS x', [9])->select('id')->orderBy('id')->first()['id'] ?? ''));
        $this->assertCount(4, $this->table('au_posts')->join('au_users', 'au_users.id', '=', 'au_posts.user_id', 'CROSS')->get());

        $all  = AuditPost::query();
        $copy = clone $all;
        $copy->where('title', 'a1');
        $this->assertCount(3, $all->get());
        $this->assertSame('a1', AuditPost::firstWhere('user_id = ?', [1])?->title);
    }

    public function test_singularize(): void
    {
        $words = [
            'movies' => 'movie', 'cookies' => 'cookie', 'caches' => 'cache', 'sizes' => 'size', 'prizes' => 'prize', 'viruses' => 'virus',
            'aliases' => 'alias', 'leaves' => 'leaf', 'categories' => 'category', 'boxes' => 'box', 'batches' => 'batch', 'classes' => 'class',
            'houses' => 'house', 'causes' => 'cause', 'statuses' => 'status', 'databases' => 'database', 'courses' => 'course', 'nurses' => 'nurse',
            'purchases' => 'purchase', 'blog_movies' => 'blog_movie', 'users' => 'user', 'status' => 'status', 'quizzes' => 'quiz', 'campuses' => 'campus',
            'order_people' => 'order_person', 'shoes' => 'shoe', 'heroes' => 'hero', 'addresses' => 'address', 'dishes' => 'dish',
        ];
        foreach ($words as $plural => $singular) {
            $this->assertSame($singular, Model::singularize($plural));
        }
    }

    // ── Transactions ──────────────────────────────────────────────────────────

    public function test_after_commit_follows_the_savepoint(): void
    {
        $ran = new \ArrayObject();
        try {
            $this->db->transaction(function () use ($ran) {
                $this->db->afterCommit(function () use ($ran) { $ran[] = 'outer'; throw new \RuntimeException('mail'); });
                try {
                    $this->db->transaction(function () use ($ran) {
                        $this->db->transaction(fn () => $this->db->afterCommit(function () use ($ran) { $ran[] = 'undone'; }));
                        throw new \DomainException();
                    });
                } catch (\DomainException) {
                }
                $this->db->transaction(fn () => $this->db->afterCommit(function () use ($ran) { $ran[] = 'inner'; }));
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('mail', $e->getMessage());
        }
        $this->assertSame(['outer', 'inner'], $ran->getArrayCopy());
    }

    public function test_a_transaction_opens_a_lost_connection_again(): void
    {
        if ($this->driver === 'sqlite') {
            $this->markTestSkipped('No server to lose.');
        }
        $id = $this->db->execute($this->driver === 'mysql' ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()')->fetchColumn();
        $this->connect()->execute($this->driver === 'mysql' ? 'KILL ' . (int) $id : 'SELECT pg_terminate_backend(' . (int) $id . ')');
        usleep(200_000);

        $count = @$this->db->transaction(fn () => $this->table('au_posts')->count());
        $this->assertSame(4, $count);
        $this->assertSame(1, $this->db->reconnects());
    }

    // ── Schema and migrations ─────────────────────────────────────────────────

    /** @param array<string, string> $files name => body of up() */
    private function migrations(array $files): string
    {
        $dir = sys_get_temp_dir() . '/luany-mig-' . bin2hex(random_bytes(5));
        mkdir($dir);
        $this->directories[] = $dir;
        foreach ($files as $name => $up) {
            file_put_contents("{$dir}/{$name}.php", '<?php return new class extends \Luany\Database\Migration\Migration {'
                . "public function up(\\PDO \$pdo): void { {$up} } public function down(\\PDO \$pdo): void {} };");
        }

        return $dir;
    }

    public function test_a_table_can_be_rebuilt_without_losing_its_children(): void
    {
        if ($this->driver !== 'sqlite') {
            $this->markTestSkipped('SQLite only.');
        }
        $pdo = $this->db->getPdo();
        $pdo->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES parents(id) ON DELETE CASCADE)');
        $pdo->exec("INSERT INTO parents VALUES (1, 'x'); INSERT INTO children VALUES (1, 1), (2, 1)");

        (new MigrationRunner($pdo, $this->migrations(['2026_01_01_000000_rebuild' =>
            '$pdo->exec("CREATE TABLE new_parents (id INTEGER PRIMARY KEY, name TEXT NOT NULL); INSERT INTO new_parents SELECT * FROM parents; DROP TABLE parents; ALTER TABLE new_parents RENAME TO parents");'])))->run();
        $this->assertSame(2, $this->table('children')->count());
        $this->assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());

        try {
            (new MigrationRunner($pdo, $this->migrations(['2026_01_02_000000_orphans' => '$pdo->exec("DELETE FROM parents");'])))->run();
            $this->fail('orphans');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('children #1', $e->getMessage());
        }
        $this->assertSame(1, $this->table('parents')->count(), 'nothing was changed');
        $this->assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
    }

    public function test_two_runners_at_once_run_a_migration_once(): void
    {
        if ($this->driver === 'sqlite' || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs a server and pcntl.');
        }
        $this->db->getPdo()->exec('CREATE TABLE au_runs (n INTEGER)');
        $dir = $this->migrations(['2026_01_01_000000_slow' => 'usleep(500000); $pdo->exec("INSERT INTO au_runs VALUES (1)");']);

        $children = [];
        for ($i = 0; $i < 3; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                // proc-level exit: PHPUnit must not run its shutdown in the child.
                $ok = pcntl_exec(PHP_BINARY, ['-r', 'require $argv[1]; $c = unserialize(base64_decode($argv[3]));'
                    . '(new Luany\Database\Migration\MigrationRunner(Luany\Database\Connection::make($c)->getPdo(), $argv[2]))->run();',
                    dirname(__DIR__, 2) . '/vendor/autoload.php', $dir, base64_encode(serialize([
                        'driver' => $this->driver, 'host' => getenv('LUANY_DB_HOST'), 'port' => getenv('LUANY_DB_PORT'),
                        'database' => getenv('LUANY_DB_NAME'), 'username' => getenv('LUANY_DB_USER'), 'password' => getenv('LUANY_DB_PASS'),
                    ]))]);
                exit(1);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        $this->assertSame(1, $this->table('au_runs')->count());
        $this->assertSame(1, $this->table('_migrations')->count());
    }

    public function test_fresh_drops_views_and_any_table_name(): void
    {
        $pdo = $this->db->getPdo();
        $q   = $this->driver === 'pgsql' ? '"' : '`';
        $create = function () use ($pdo, $q): void {
            $pdo->exec("CREATE TABLE {$q}my-table{$q} (id INTEGER)");
            $pdo->exec("CREATE VIEW au_view AS SELECT id FROM {$q}my-table{$q}");
        };
        $create();
        (new MigrationRunner($pdo, '/none'))->dropAll($pdo);
        $create();
        (new MigrationRunner($pdo, '/none'))->dropAll($pdo);
        $this->assertFalse((new Schema($pdo))->hasTable('au_posts'));
    }

    public function test_schema_edges(): void
    {
        $schema = new Schema($this->db->getPdo());
        $long   = fn (Blueprint $t) => [
            $t->id(), $t->string('a_rather_long_column_name_for_an_index_one'), $t->string('a_rather_long_column_name_for_an_index_two'),
            $t->index(['a_rather_long_column_name_for_an_index_one', 'a_rather_long_column_name_for_an_index_two']),
            $t->json('meta')->default(Schema::raw("'{}'")), $t->text('note')->default('a'),
        ];
        $schema->createIfNotExists('au_long', $long);
        $schema->createIfNotExists('au_long', $long);
        $this->table('au_long')->insert(['a_rather_long_column_name_for_an_index_one' => 'x', 'a_rather_long_column_name_for_an_index_two' => 'y']);
        $row = $this->table('au_long')->first();
        $this->assertSame(['{}', 'a'], [$row['meta'] ?? null, $row['note'] ?? null]);
        $schema->table('au_long', fn (Blueprint $t) => $t->dropIndex(['a_rather_long_column_name_for_an_index_one', 'a_rather_long_column_name_for_an_index_two']));
    }
}
