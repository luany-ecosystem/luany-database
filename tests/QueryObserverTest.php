<?php

namespace Luany\Database\Tests;

use Luany\Database\Cache\SqlDependencies;
use Luany\Database\Concerns\SoftDeletes;
use Luany\Database\Connection;
use Luany\Database\Model;
use Luany\Database\QueryBuilder;
use Luany\Database\QueryObserver;
use Luany\Database\Relations\BelongsTo;
use Luany\Database\Relations\HasMany;

class ObservedAuthor extends Model
{
    protected string $table = 'authors';
    protected array $fillable = ['name'];

    public function articles(): HasMany
    {
        return $this->hasMany(ObservedArticle::class, 'author_id');
    }
}

class ObservedArticle extends Model
{
    use SoftDeletes;

    protected string $table = 'articles';
    protected array $fillable = ['author_id', 'title'];

    public function author(): BelongsTo
    {
        return $this->belongsTo(ObservedAuthor::class, 'author_id');
    }
}

/** Records the tags of every statement, as the page cache will. */
class TagRecorder implements QueryObserver
{
    /** @var array<int, string> */
    public array $reads = [];
    /** @var array<int, string> */
    public array $invalidated = [];
    /** @var array<int, string> */
    public array $log = [];

    public function querying(string $sql, array $bindings, Connection $connection): void
    {
        $this->log[] = 'querying';
        foreach (SqlDependencies::analyse($sql, $bindings)->reads as $tag) {
            $this->reads[] = $tag;
        }
    }

    public function queried(string $sql, array $bindings, Connection $connection): void
    {
        $this->log[] = 'queried';
        $deps = SqlDependencies::analyse($sql, $bindings);
        if ($deps->writes) {
            $tags = $deps->invalidatesAfter($deps->insertedInto !== null ? $connection->lastInsertId() : null);
            $connection->afterCommit(function () use ($tags): void {
                foreach ($tags as $tag) {
                    $this->invalidated[] = $tag;
                }
            });
        }
    }

    /** @return array{0: array<int, string>, 1: array<int, string>} */
    public function take(): array
    {
        $taken = [array_values(array_unique($this->reads)), array_values(array_unique($this->invalidated))];
        $this->reads = $this->invalidated = $this->log = [];
        return $taken;
    }
}

class QueryObserverTest extends TestCase
{
    private TagRecorder $recorder;

    protected function setUpSchema(): void
    {
        $this->pdo->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, created_at TEXT, updated_at TEXT)');
        $this->pdo->exec('CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, title TEXT NOT NULL, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        $this->pdo->exec("INSERT INTO authors (name) VALUES ('Ana'), ('Bruno')");
        $this->pdo->exec("INSERT INTO articles (author_id, title) VALUES (1, 'A1'), (1, 'A2'), (2, 'B1')");

        Model::setConnection($this->connection);
        SqlDependencies::flush();
        $this->recorder = new TagRecorder();
        $this->connection->observe($this->recorder);
    }

    public function test_observer_runs_before_and_after_each_statement(): void
    {
        ObservedAuthor::find(1);

        $this->assertSame(['querying', 'queried'], $this->recorder->log);
        $this->assertSame($this->recorder, $this->connection->observer());
    }

    public function test_failed_statement_only_gets_querying(): void
    {
        try {
            $this->connection->execute('SELECT * FROM missing_table');
        } catch (\PDOException) {
        }

        $this->assertSame(['querying'], $this->recorder->log);
    }

    public function test_find_reads_one_row(): void
    {
        ObservedAuthor::find(2);

        $this->assertEqualsCanonicalizing(['row:authors:2', 'rows:authors'], $this->recorder->take()[0]);
    }

    public function test_find_with_soft_deletes_reads_one_row(): void
    {
        ObservedArticle::find(3);

        $this->assertEqualsCanonicalizing(['row:articles:3', 'rows:articles'], $this->recorder->take()[0]);
    }

    public function test_listing_reads_the_table(): void
    {
        ObservedArticle::query()->where('author_id', 1)->orderBy('id')->get();

        $this->assertSame(['table:articles'], $this->recorder->take()[0]);
    }

    public function test_eager_loading_reads_parents_by_key(): void
    {
        ObservedArticle::query()->with('author')->get();

        $this->assertEqualsCanonicalizing(
            ['table:articles', 'row:authors:1', 'row:authors:2', 'rows:authors'],
            $this->recorder->take()[0]
        );
    }

    public function test_has_many_reads_the_child_table(): void
    {
        $author = ObservedAuthor::find(1);
        $this->recorder->take();

        $author?->articles()->getResults();

        $this->assertSame(['table:articles'], $this->recorder->take()[0]);
    }

    public function test_with_count_and_where_has_read_the_related_table(): void
    {
        ObservedAuthor::query()->withCount('articles')->get();
        $this->assertEqualsCanonicalizing(['table:authors', 'table:articles'], $this->recorder->take()[0]);

        ObservedAuthor::query()->whereHas('articles')->get();
        $this->assertEqualsCanonicalizing(['table:authors', 'table:articles'], $this->recorder->take()[0]);
    }

    public function test_create_invalidates_listings_and_the_new_key_only(): void
    {
        ObservedArticle::create(['author_id' => 1, 'title' => 'New']);

        // row:articles:4 — a page may have looked up article 4 before it existed
        $this->assertEqualsCanonicalizing(['table:articles', 'row:articles:4'], $this->recorder->take()[1]);
    }

    public function test_save_and_delete_invalidate_the_row_and_listings(): void
    {
        $article = ObservedArticle::find(2);
        $this->recorder->take();

        $article?->update(['title' => 'Edited']);
        $this->assertEqualsCanonicalizing(['table:articles', 'row:articles:2'], $this->recorder->take()[1]);

        $article?->delete(); // soft delete: an UPDATE by key
        $this->assertEqualsCanonicalizing(['table:articles', 'row:articles:2'], $this->recorder->take()[1]);
    }

    public function test_mass_update_and_upsert_invalidate_every_row(): void
    {
        (new QueryBuilder($this->connection))->table('articles')->where('author_id', 1)->update(['title' => 'x']);
        $this->assertEqualsCanonicalizing(['table:articles', 'rows:articles'], $this->recorder->take()[1]);

        (new QueryBuilder($this->connection))->table('authors')->upsert([['id' => 1, 'name' => 'Ana M.']], ['id']);
        $this->assertEqualsCanonicalizing(['table:authors', 'rows:authors'], $this->recorder->take()[1]);
    }

    public function test_raw_statements_are_tracked_too(): void
    {
        (new QueryBuilder($this->connection))->table('x')->statement('DELETE FROM articles WHERE id = ?', [1]);

        $this->assertEqualsCanonicalizing(['table:articles', 'row:articles:1'], $this->recorder->take()[1]);
    }

    public function test_invalidation_waits_for_the_outermost_commit(): void
    {
        $this->connection->transaction(function (): void {
            ObservedArticle::create(['author_id' => 2, 'title' => 'In a transaction']);
            $this->connection->transaction(function (): void {
                (new QueryBuilder($this->connection))->table('authors')->where('id', 2)->update(['name' => 'B.']);
            });
            $this->assertSame([], $this->recorder->invalidated, 'nothing before the commit');
        });

        $this->assertEqualsCanonicalizing(['table:articles', 'row:articles:4', 'table:authors', 'row:authors:2'], $this->recorder->take()[1]);
    }

    public function test_rollback_drops_the_invalidation(): void
    {
        try {
            $this->connection->transaction(function (): void {
                ObservedArticle::create(['author_id' => 2, 'title' => 'Rolled back']);
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->recorder->take()[1]);
    }

    public function test_inner_rollback_keeps_the_outer_invalidation(): void
    {
        $this->connection->transaction(function (): void {
            ObservedArticle::create(['author_id' => 2, 'title' => 'Kept']);
            try {
                $this->connection->transaction(function (): void {
                    (new QueryBuilder($this->connection))->table('authors')->where('id', 1)->update(['name' => 'gone']);
                    throw new \RuntimeException('inner');
                });
            } catch (\RuntimeException) {
            }
        });

        // The savepoint's work was undone; invalidating it as well is harmless.
        $this->assertContains('table:articles', $this->recorder->take()[1]);
    }

    public function test_after_commit_runs_at_once_outside_a_transaction(): void
    {
        $ran = false;
        $this->connection->afterCommit(function () use (&$ran): void {
            $ran = true;
        });

        $this->assertTrue($ran);
    }

    public function test_roll_back_all_drops_pending_callbacks(): void
    {
        $ran = false;
        $this->connection->beginTransaction();
        $this->connection->afterCommit(function () use (&$ran): void {
            $ran = true;
        });
        $this->connection->rollBackAll();
        $this->connection->beginTransaction();
        $this->connection->commit();

        $this->assertFalse($ran);
    }

    public function test_without_an_observer_nothing_is_recorded(): void
    {
        $this->connection->observe(null);
        ObservedAuthor::find(1);

        $this->assertSame([], $this->recorder->log);
        $this->assertNull($this->connection->observer());
    }
}
