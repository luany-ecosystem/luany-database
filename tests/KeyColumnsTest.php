<?php

namespace Luany\Database\Tests;

use Luany\Database\Connection;
use Luany\Database\Model;
use Luany\Database\ModelQuery;
use Luany\Database\QueryBuilder;
use Luany\Database\Relations\BelongsTo;
use Luany\Database\Relations\HasMany;
use Luany\Database\Relations\HasOne;
use Luany\Database\Relations\MorphMany;
use Luany\Database\Relations\MorphTo;
use Luany\Database\Schema\Blueprint;
use Luany\Database\Schema\Schema;
use PHPUnit\Framework\TestCase as BaseTestCase;

class KeyAuthor extends Model
{
    protected string $table = 'key_authors';
    protected array $fillable = ['name'];

    public function books(): HasMany
    {
        return $this->hasMany(KeyBook::class, 'author_id');
    }

    public function book(): HasOne
    {
        return $this->hasOne(KeyBook::class, 'author_id');
    }

    public function notes(): MorphMany
    {
        return $this->morphMany(KeyNote::class, 'notable');
    }
}

class KeyBook extends Model
{
    protected string $table = 'key_books';
    protected array $fillable = ['title', 'author_id'];

    public function author(): BelongsTo
    {
        return $this->belongsTo(KeyAuthor::class, 'author_id');
    }
}

class KeyNote extends Model
{
    protected string $table = 'key_notes';
    protected array $fillable = ['body', 'notable_type', 'notable_id'];

    public function notable(): MorphTo
    {
        return $this->morphTo();
    }
}

/** Relations when a select() leaves out the key column, and with very many parents. */
class KeyColumnsTest extends BaseTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Connection::make(['driver' => 'sqlite', 'database' => ':memory:']);
        Model::setConnection($this->db);
        $schema = Schema::for($this->db);
        $schema->create('key_authors', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        $schema->create('key_books', function (Blueprint $t) {
            $t->id();
            $t->integer('author_id')->nullable();
            $t->string('title');
        });
        $schema->create('key_notes', function (Blueprint $t) {
            $t->id();
            $t->string('body');
            $t->string('notable_type');
            $t->integer('notable_id');
        });
        $ana  = KeyAuthor::create(['name' => 'Ana']);
        $rui  = KeyAuthor::create(['name' => 'Rui']);
        foreach ([[$ana, 'B'], [$ana, 'A'], [$rui, 'C']] as [$author, $title]) {
            KeyBook::create(['author_id' => $author->id, 'title' => $title]);
        }
        $rui->notes()->create(['body' => 'n1']);
    }

    /** @param array<int, Model> $models */
    private static function titles(array $models): array
    {
        return array_map(fn (Model $m) => $m->title, $models);
    }

    public function test_a_constraint_may_select_without_the_key_column(): void
    {
        $title = fn (ModelQuery $q) => $q->select('title')->orderBy('title');
        [$ana, $rui] = KeyAuthor::with(['books' => $title, 'book' => $title, 'notes' => fn (ModelQuery $q) => $q->select('body')])->get();
        $this->assertSame(['A', 'B'], self::titles($ana->books));
        $this->assertSame(['C'], self::titles($rui->books));
        $this->assertSame('A', $ana->book->title);
        $this->assertSame([], $ana->notes);
        $this->assertSame('n1', $rui->notes[0]->body);

        $books = KeyBook::with(['author' => fn (ModelQuery $q) => $q->select('name')])->orderBy('id')->get();
        $this->assertSame(['Ana', 'Ana', 'Rui'], array_map(fn ($b) => $b->author->name, $books));
        $notes = KeyNote::with(['notable' => fn (ModelQuery $q) => $q->select('name')])->get();
        $this->assertSame('Rui', $notes[0]->notable->name);
    }

    public function test_a_selected_key_is_not_added_twice(): void
    {
        foreach ([[], ['*'], ['k.*'], ['author_id', 'title'], ['k.author_id']] as $columns) {
            $query = (new QueryBuilder($this->db))->table('key_books')->alias('k')->select(...$columns);
            $before = $query->toSql();
            $this->assertSame($before, $query->selectKey('author_id')->toSql());
        }
        $raw = (new QueryBuilder($this->db))->table('key_books')->selectRaw('COUNT(*) + ? AS n', [1])->groupBy('author_id')->orderBy('author_id')->selectKey('author_id')->get();
        $this->assertSame([['n' => 3, 'author_id' => 1], ['n' => 2, 'author_id' => 2]], $raw);
    }

    public function test_a_model_read_without_the_key_column_says_so(): void
    {
        $book = KeyBook::query()->select('id', 'title')->first();
        $note = KeyNote::query()->select('id', 'body')->first();
        $author = KeyAuthor::query()->select('name')->first();
        $cases = [
            [fn () => $book->author, 'author_id'],
            [fn () => KeyBook::with('author')->select('id', 'title')->get(), 'author_id'],
            [fn () => $note->notable, 'notable_type'],
            [fn () => $author->books, 'id'],
            [fn () => $author->notes, 'id'],
            [fn () => KeyAuthor::with(['books' => fn (ModelQuery $q) => $q->select('title'), 'books.author'])->select('name')->get(), 'id'],
        ];
        foreach ($cases as [$read, $column]) {
            try {
                $read();
                $this->fail("No exception for {$column}");
            } catch (\LogicException $e) {
                $this->assertStringContainsString("needs the column [{$column}]", $e->getMessage());
            }
        }
        $book->author_id = 2;
        $this->assertSame('Rui', $book->author->name);
    }

    public function test_a_model_that_was_not_read_from_the_database_keeps_an_empty_relation(): void
    {
        $this->assertNull((new KeyBook(['title' => 'x']))->author);
        $this->assertNull(KeyBook::create(['title' => 'x'])->author); // author_id was not given: NULL in the table
        $this->assertSame([], (new KeyAuthor())->books);
        $this->assertNull(KeyBook::query()->where('title', '=', 'x')->first()->author);
    }

    public function test_eager_loading_splits_a_long_list_of_parents(): void
    {
        $this->db->execute('WITH RECURSIVE n(i) AS (SELECT 3 UNION ALL SELECT i + 1 FROM n WHERE i < 70000) INSERT INTO key_authors (id, name) SELECT i, i FROM n');
        $this->db->execute("INSERT INTO key_books (author_id, title) SELECT id, 'z' || id FROM key_authors WHERE id > 2");
        $this->db->execute("INSERT INTO key_books (author_id, title) SELECT id, 'a' || id FROM key_authors WHERE id > 2");

        $authors = KeyAuthor::with(['books' => fn (ModelQuery $q) => $q->where('title', '!=', 'B')->orderBy('title')])->orderBy('id')->get();
        $this->assertCount(70000, $authors);
        foreach ([3, 29999, 30000, 30001, 60001, 70000] as $id) {
            $this->assertSame(["a{$id}", "z{$id}"], self::titles($authors[$id - 1]->books));
        }
        $this->assertSame(['A'], self::titles($authors[0]->books));
        unset($authors);

        $books = KeyBook::with('author')->where('id', '>', 3)->orderBy('id')->limit(69000)->get();
        $this->assertSame((string) $books[68999]->author_id, $books[68999]->author->name);
    }

    public function test_a_limit_in_the_constraint_still_counts_all_parents_together(): void
    {
        $authors = KeyAuthor::with(['books' => fn (ModelQuery $q) => $q->orderBy('id')->limit(2)])->orderBy('id')->get();
        $this->assertSame([['B', 'A'], []], array_map(fn ($a) => self::titles($a->books), $authors));
    }
}
