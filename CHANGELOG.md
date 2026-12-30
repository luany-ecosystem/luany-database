# Changelog — luany/database

All notable changes to this package are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versioning follows [Semantic Versioning](https://semver.org/).

---

## [2.0.0] — Unreleased

### Changed
- **`Model::where()` starts a query**, like `Model::query()->where()`: `User::where('active', 1)->orderBy('name')->get()`. It used to take SQL and return an array.
- **`Model::firstWhere()`** takes a column and a value: `User::firstWhere('email', $email)`.
- **`Model::count()`** takes no arguments: `User::where('active', 1)->count()`.
- **`withTrashed()` and `onlyTrashed()`** start a query: `Post::withTrashed()->orderBy('title')->get()`.
- `where()` and `orWhere()` refuse an array as the value, which reached the database as an error. Use `whereIn()`.

The 1.x forms with SQL throw, and the message says what to write.

**Check by hand:** `if (Post::onlyTrashed())` and `empty(Post::withTrashed())`, without arguments, do not throw and are now always "not empty", because a query is an object. Write `Post::onlyTrashed()->exists()`.

| 1.x | 2.0 |
|---|---|
| `User::where('active = ?', [1])` | `User::where('active', 1)->get()` |
| `User::where($sql, $bindings)` | `User::whereRaw($sql, $bindings)->get()` |
| `User::firstWhere('email = ?', [$email])` | `User::firstWhere('email', $email)` |
| `User::count('active = ?', [1])` | `User::where('active', 1)->count()` |
| `Post::withTrashed('title DESC')` | `Post::withTrashed()->orderByDesc('title')->get()` |

### Added
- **`Model::whereRaw()`** starts a query with a condition in SQL.
- Methods that read can start a query: `Post::whereIn(…)`, `Post::orderBy(…)`, `Post::with(…)`, `Post::paginate(…)`. Bulk writes always need `query()`.
- `foreach` over a query runs it, and so does JSON: `foreach (Post::where('active', 1) as $post)`, `return ['posts' => Post::where('active', 1)];`. The same for a relation: `$user->posts()`. They used to give nothing, and `{}`.

### Removed
- `EagerProxy` and `Model::setEagerLoad()`, unused since `Model::with()` returns a query.

## [1.16.0] — 2026-12-29

### Added
- **`change()`** changes the type, `NULL` or default of an existing column in `Schema::table()`, on SQLite, MySQL and PostgreSQL: `$table->text('title')->nullable()->change()`. The new definition replaces the old one, so repeat the modifiers you want to keep. Indexes and foreign keys stay. Auto-increment columns and primary keys cannot be changed.
- **Foreign keys on existing SQLite tables:** `foreign()`, `constrained()` and `dropForeign()` now work in `Schema::table()`. They used to throw.

On SQLite both rebuild the table and keep its rows, indexes, triggers and id counter. If the rows do not fit the change, the table stays as it was. The rows of other tables that reference it are not deleted.

## [1.15.0] — 2026-12-29

### Added
- **Row locks:** `lockForUpdate()` and `sharedLock()`, on MySQL and PostgreSQL. They throw a `LogicException` outside a transaction, where they would do nothing. SQLite has no row locks and ignores them.
- **`increment()` and `decrement()`** change a number in the database, so simultaneous requests do not lose each other's changes. On a query they return the rows changed: `->where('stock', '>=', 2)->decrement('stock', 2) === 1`. On a model they read the new value and set `updated_at`, without events.
- `whereBetween()`, `whereNotBetween()`, `orWhereIn()`, `orWhereNotIn()`, `orWhereBetween()`, `orWhereNotBetween()`.
- **`when($value, $callback)`** applies a condition only when the value is present, such as a search filter. `0` and `'0'` are values; `null`, `''`, `false` and `[]` are not.
- **Enum casts:** `'status' => Status::class` with a backed enum. A value the enum does not have throws, with the list of its values. Enums can also be used as values in queries.

## [1.14.0] — 2026-12-29

### Added
- **`cursor(stream: true)`** reads the rows as MySQL or PostgreSQL send them, instead of holding the whole result in memory. It uses a second connection while the loop runs, so the loop can run other queries, and it is not available inside a transaction. `cursor()` works as before.

### Fixed
- Eager loading failed with more than about 65,000 parents (32,766 on SQLite). The list of keys is split into several queries. A constraint with `limit()` is not split.
- Eager loading with a `select()` that left out the key column gave empty relations. The column is added.
- MySQL: `count()` and `paginate()` with `distinct()` or `groupBy()` failed when two joined tables had a column with the same name.
- SQLite: adding a `useCurrent()` column to a table with rows failed. The existing rows get the current time, as on MySQL and PostgreSQL.

### Changed
- **A relation of a model read without its key column throws a `LogicException`** that names the column. `Post::query()->select('id', 'title')->first()->author` returned `null`, as if there were no author. `isset($post->author)` and `$post->author ?? null` throw too. Add the column to `select()`.

## [1.13.0] — 2026-12-28

Fixes for the defects found by a full audit. Read "Changed" before updating.

### Fixed
- **`orWhere()` escaped the conditions the framework adds.** `where(a)->orWhere(b)` returned soft-deleted rows, `find($id)` could return another row, `whereHas()` / `withCount()` / constrained eager loading matched rows of other parents, and `chunkById()` never ended. The framework's conditions are now kept apart: `WHERE scope AND (your conditions)`.
- **`limit(1)->delete()` emptied the table**, and `limit()->update()` changed every row: the limit was ignored. Both now throw a `LogicException`, as they already did for joins.
- **Text changes that look like the same number were not saved**: `'01234'` → `'1234'`, `'1000'` → `'1e3'`, long account numbers. `save()` returned `true` and wrote nothing.
- **`Post::query()->…->delete()` removed the rows** of a model with soft deletes. It sets `deleted_at` now; `forceDelete()` removes them. Rows already in the trash keep their date.
- Saving a soft-deleted model wrote nothing and returned `true`. Edits made before `restore()` or `delete()` were lost.
- **SQLite: rebuilding a table inside a migration deleted its child rows** (`ON DELETE CASCADE`). Foreign keys are off during a migration, and references are checked before the commit.
- PostgreSQL: `false` as a value failed (`invalid input syntax for type boolean`).
- SQLite: fractional numbers in `whereRaw()` / `havingRaw()` were compared as text, with different results from MySQL and PostgreSQL.
- `whereDoesntHave('posts.comments')` left out the rows with no posts at all.
- `transaction()` opens the connection again when the server closed it while idle, as single queries already did.
- "Ambiguous column `deleted_at`" with joins and `hasManyThrough()`. Rows of a soft-deleted intermediate model are no longer followed.
- Default foreign keys: `movies` → `movie_id` (was `movy_id`), and `cookies`, `caches`, `sizes`, `viruses`, `aliases`, `leaves`…
- Two `luany migrate` at the same time both ran the migration. The second waits for the first (MySQL, PostgreSQL).
- `sync([1 => ['level' => 'boss']])` updates the columns of an id already attached. `attach()` is all or none, and accepts models.
- `decimal:N` lost digits beyond 15. A `DateTime` in another time zone was stored without converting it.
- `afterCommit()` callbacks of a rolled-back savepoint still ran; one that failed stopped the others.
- `?page=99999999999999999999` gave a 500. `offset()` without `limit()` was a syntax error on MySQL and SQLite. `chunk()` ignored `limit()`. `count()` ignored `having()` without `groupBy()`. `select()` after `selectRaw()` failed. A `CROSS` join failed on PostgreSQL.
- `clone $query` shared its conditions with the original. `firstWhere()` loaded every match. `isset($user->accessor)` was false.
- `createIfNotExists()` with an index failed the second time. `migrate:fresh` failed with views or a table named `my-table`. Default index names over 64 characters are shortened. `json()` / `text()` columns accept `default()` on MySQL 8.0.13+.

### Added
- `QueryBuilder::scope(name, closure)` / `withoutScope(name)`: conditions an `orWhere()` cannot escape. `qualify(column)` gives `table.column` (or the alias).
- `Post::query()->withTrashed()` / `->onlyTrashed()`: filter, paginate and find in the trash.
- Models and `PaginationResult` are `JsonSerializable`: `Response::json(['user' => $user])` gives the same as `toArray()` (it gave `{}`).

### Changed
- `limit()`, `offset()`, `groupBy()` and `having()` before `update()` / `delete()` throw.
- Saving or deleting a model selected without its primary key throws (it did nothing).
- `sync()` also returns `updated`.
- On SQLite, `ON DELETE` rules do not run inside a migration: one that leaves orphans fails and changes nothing.
- An app that relied on a wrong default key such as `movy_id` must pass the key to the relation.

## [1.12.0] — 2026-12-27

What a statement reads and writes, for luany/framework's automatic page cache.

### Added
- **`Connection::observe(QueryObserver)`**: sees every statement the connection runs.
  - `querying()` runs before the statement, `queried()` after it succeeds.
  - This covers the ORM, the query builder and raw `query()` / `statement()` calls alike; only work done directly on the PDO bypasses it.
  - Without an observer, `execute()` is unchanged.
- **`Connection::afterCommit(callable)`**:
  - outside a transaction, the callback runs at once;
  - inside one, it runs after the outermost commit;
  - a rollback of the outermost transaction, or `rollBackAll()`, drops it.
- **`Cache\SqlDependencies::analyse($sql, $bindings)`**: the tables and rows a statement reads or changes, as tags.
  - Tags: `table:posts`, `row:posts:42`, `rows:posts`, and `*` for everything.
  - It works on any SQL, not only the builder's: string literals and comments are skipped; subqueries, joins, CTEs, `UNION`, upserts and `UPDATE … JOIN` are followed.
  - Reads and writes by key (`id = ?`, `id IN (…)`, soft-delete conditions allowed) give row tags; anything else gives table tags.
  - Statements it cannot analyse (DDL, `CALL`, `MERGE`, writing CTEs) invalidate everything.
  - The shape of each statement is remembered, so a repeated statement costs about 1 µs.
  - A one-row `INSERT` also invalidates the new row's key (`Dependencies::invalidatesAfter($lastInsertId)`): a page may have looked that key up before the row existed.

## [1.11.0] — 2026-12-27

For long-running processes (luany/framework worker mode, queues).

### Added
- **Reconnect after a lost connection.** When the server has closed the connection (MySQL `wait_timeout`, a database restart, PostgreSQL terminating the backend), `Connection::execute()` reopens it once and repeats the statement. Never inside a transaction: the work done before the loss is gone, so the error surfaces. Connections made with `Connection::make()` reconnect with the same settings (SQLite foreign keys included); `fromPdo($pdo, $reconnector)` takes an optional factory.
- `Connection::reconnect()`, `reconnects()` (count), `causedByLostConnection($e)`.
- `Connection::rollBackAll()`: rolls back every open level, savepoints included, and returns how many there were. The framework calls it at the end of each request in worker mode.

## [1.10.0] — 2026-12-27

### Added
- **`where()` and `orWhere()` with two arguments mean `=`**: `->where('id', 5)` is `->where('id', '=', 5)`, and `->where('deleted_at', null)` compiles to `IS NULL`. A second argument that looks like an operator is still a value (`->where('symbol', '=')` matches the text `=`). The three-argument form is unchanged; with three arguments a non-string operator is rejected.

## [1.9.0] — 2026-11-22

### Added
- **Schema extension points** (for luany/pt): `Schema`, `Blueprint`, `ColumnDefinition`, `ForeignIdColumnDefinition` and `ForeignKeyDefinition` are no longer `final`. `Schema::newBlueprint()`, `Blueprint::newColumn()`, `Blueprint::newForeignId()` and `Blueprint::newForeignKey()` decide the classes used, `Schema::for()` returns `static`, and column / foreign-key modifiers return `static`, so a subclass keeps its type through a chain.

## [1.8.0] — 2026-11-16

### Added
- `MigrationRunner::rollbackLast(int $migrations)` — roll back the last N migrations regardless of batches (used by `luany migrate:rollback --step=N`); `MigrationRepository::getLast()`.

### Fixed
- `QueryBuilder::first()` no longer leaves `LIMIT 1` on the builder, so a later `get()` on the same builder returns every row. `ModelQuery::first()` / `find()` likewise no longer leave a `LIMIT 1` / primary-key `WHERE` behind.
- SQLite connections created by `Connection::make()` now enable `PRAGMA foreign_keys = ON`, so foreign keys and `ON DELETE` actions are enforced as on MySQL / PostgreSQL (opt out with `'foreign_keys' => false`). `Connection::fromPdo()` leaves the given PDO unchanged.
- `Seeder` docblock and README seeder example use portable SQL instead of MySQL-only `INSERT IGNORE`.
- Changelog note: the 0.3.0 entry lists `Connection::table()` and `QueryBuilder::find()`, which were never shipped — use `(new QueryBuilder($connection))->table(...)` and `Model::find()` / `ModelQuery::find()`.

---

## [1.7.0] — 2026-11-11

### Added
- **Schema builder** — `Schema::for($pdo)->create() / createIfNotExists() / table() / drop() / dropIfExists() / rename() / hasTable() / hasColumn() / getColumnListing()`, with per-driver DDL for MySQL, PostgreSQL and SQLite. (#21)
- `Blueprint` columns: `id`, `increments`, `bigIncrements`, `foreignId()->constrained()`, `string`, `char`, `text`, `longText`, `uuid`, `enum`, integer family, `decimal`, `float`, `double`, `boolean`, `date`, `dateTime`, `time`, `timestamp`, `json`, `binary`, `timestamps()`, `softDeletes()`, `morphs()`; modifiers `nullable`, `default`, `unsigned`, `unique`, `index`, `primary`, `useCurrent`; indexes, composite keys and foreign keys with `onDelete` / `onUpdate`. (#21)
- Alter operations: add / drop / rename columns, add / drop indexes and foreign keys (explicit errors where SQLite cannot). (#21)
- `Migration::schema($pdo)` helper; `Schema::raw()` for expression defaults.

Validated against real MySQL 8 and PostgreSQL 16 in CI.

---

## [1.6.0] — 2026-11-11

### Added
- **Relationship queries** — `whereHas()`, `orWhereHas()`, `whereDoesntHave()`, `has()` (with count operators), `doesntHave()`, dot notation for nested relations; correlated subqueries with table aliases, so self-referencing relations work; global scopes apply inside. (#21)
- **`withCount()`** — `{relation}_count` columns, constrained and aliased (`'posts as published_count' => fn …`). (#21)
- **Constrained eager loading** — `with(['posts' => fn ($q) => …])`, also on nested paths (`'posts.comments' => fn …`). (#21)
- **Accessors & mutators** — `get{Name}Attribute()` / `set{Name}Attribute()`, `$appends` for virtual attributes in `toArray()`. (#21)
- **`fresh()`, `firstOrNew()`, `firstOrCreate()`, `updateOrCreate()`**. (#21)
- **Batch insert** (`insert([[…], […]])`) and **`upsert()`** with per-driver SQL. (#21)
- **`chunk()`, `chunkById()`, `cursor()`** on QueryBuilder (rows) and model queries (models). (#21)
- QueryBuilder: `alias()`, `whereColumn()`, `toSql()`, `getBindings()`, `hasDefaultColumns()`, `getTableName()`.

---

## [1.5.0] — 2026-11-11

### Added
- **Model events** — `creating`, `created`, `updating`, `updated`, `saving`, `saved`, `deleting`, `deleted`, `restoring`, `restored`; static registration (`Post::creating(...)`), `observe()`, `booted()` hook; `-ing` listeners returning `false` cancel the operation. (#14)
- **`hasManyThrough`** — distant one-to-many via an intermediate table, lazy and eager (one JOIN query). (#14)
- **Polymorphic relations** — `morphMany`, `morphOne`, `morphTo` (name inferred from the method), `associate()`, `save()` / `create()` on morph relations, eager loading with one query per type, `Model::morphMap()` aliases. (#14)
- Nested eager loading groups children by class (works through `morphTo`).

---

## [1.4.1] — 2026-11-11

### Fixed
- `datetime` / `date` / `timestamp` casts normalise string input on write (e.g. `2026-11-02T10:30` from `<input type="datetime-local">` is stored as `2026-11-02 10:30:00`), so stored values share one format and sort/compare correctly in SQL. Unparseable values throw `InvalidArgumentException` naming the attribute.

---

## [1.4.0] — 2026-11-11

### Added
- **Joins** — `join()`, `leftJoin()` (column-to-column, identifiers validated), table aliases (`'posts AS p'`). (#14)
- **Grouping** — `groupBy()`, `having()`, `havingRaw()`, `distinct()`; `count()` and `paginate()` honour joins, DISTINCT and GROUP BY. (#14)
- **Aggregates** — `sum()`, `avg()`, `min()`, `max()` on QueryBuilder and model queries. (#14)
- **`belongsToMany`** — many-to-many through a pivot table with conventional defaults, `withPivot()`, `->pivot`, `attach()`, `detach()`, `sync()` (transactional), lazy and eager loading. (#14)
- **Nested eager loading** — `with('posts.comments.author')`, one query per level. (#14)

### Fixed
- Integer bindings are sent as integers on MySQL and SQLite; on SQLite, comparing an aggregate with a text parameter (`SUM(x) > '10'`) was always false.

### Changed
- `update()` / `delete()` throw on joined queries instead of producing invalid SQL.

---

## [1.3.0] — 2026-11-11

### Added
- **`ModelQuery`** — fluent model queries returning hydrated models: every QueryBuilder method plus `with()`, `get()`, `all()`, `first()`, `firstOrFail()`, `find()`, `findOrFail()`, `paginate()` (models in `data`), `pluck()`, `toBase()`. Global scopes (SoftDeletes) apply. (#14)
- **Local scopes** — `scopeXxx(ModelQuery $q, ...$args)` methods, callable statically (`Post::published()`) or chained. (#14)
- **Attribute casting** — `$casts` with `int`, `float`, `decimal:N`, `bool`, `string`, `array`/`json`, `datetime`, `date`, `timestamp` and custom `CastsAttributes` classes; `getRawAttribute()`, `$dateFormat`. (#14)
- **Timestamps** — opt-in `$timestamps = true`, overridable `CREATED_AT` / `UPDATED_AT` (or `null`), `touch()`, `freshTimestamp()`. (#14)
- `Model::findOrFail()` and `ModelNotFoundException`.
- `Model::setAttribute()` is now public and applies casts.

### Changed
- **`Model::query()` returns a `ModelQuery`** (models) instead of a `QueryBuilder` (rows). It was introduced in 1.2.0 one day earlier; use `->toBase()` for raw rows.
- `Model::with()` returns a `ModelQuery`; `->all()` and `->find()` keep working. `EagerProxy` is no longer used.
- Dirty tracking treats numerically equal values as unchanged ("5" vs 5).

---

## [1.2.0] — 2026-11-10

### Security

- **SQL injection through identifiers and operators fixed (#2).** Tables, columns, aliases and `insert`/`update` keys are validated and quoted by a new driver-aware `Grammar`; operators are whitelisted. Invalid input throws `InvalidArgumentException`.
- **Mass assignment now fails closed (#3).** A model with an empty `$fillable` is fully guarded (`$guarded = ['*']`). Opt in with `$fillable`, a `$guarded` blacklist, or `$guarded = []`.
- `SoftDeletes` is applied to `Model::where()`, `firstWhere()`, `count()`, and lazy/eager relations (#7). Raw conditions are parenthesised so `OR` cannot escape the scope.

### Added

- `QueryBuilder`: `selectRaw()`, `whereRaw()`, `orWhereRaw()`, `orderByRaw()`, `whereNested()`, `orWhereNested()`, `whereNotIn()`, `orderByDesc()`.
- `Model`: `query()`, `update()`, `refresh()`, `forceFill()`, `isFillable()`, `getKey()`, `getDirty()`, `isDirty()`, `getOriginal()`, `$guarded`, `$incrementing`, `$keyType`, `singularize()`.
- `Connection`: nested transactions with savepoints, `transactionLevel()`, `getDriverName()`, `getGrammar()`; `make()` supports `driver` = `mysql` | `pgsql` | `sqlite`.
- Migrations: anonymous-class migrations, `rollback($output, $steps)`, `reset()`, PostgreSQL support.
- `LICENSE` (MIT).

### Fixed

- `where(col, '=', null)` compiles to `IS NULL` (#9).
- `save()` persists directly assigned attributes and updates only dirty columns (#4).
- Columns named like base methods (`count`, `delete`, …) are read correctly; `isset()`/`empty()` work on relations (#5).
- Eager-load state can no longer leak into later queries (#6).
- `create()` works with UUID / string primary keys (#8).
- Nested `transaction()` no longer throws; the original exception is never masked by a failed rollback (#10).
- `dropAll()` works on SQLite; migrations run atomically on SQLite/PostgreSQL; duplicate class names give a clear error; any timestamp format is accepted (#11).
- Foreign-key guessing handles `addresses`, `categories`, `statuses`, … (#12).

### Upgrade notes

- Models that relied on an empty `$fillable` accepting every column must now declare `$fillable` (recommended) or `$guarded = []`.
- Identifiers that are not plain `[A-Za-z_][A-Za-z0-9_]*` (optionally `table.column` / `AS alias`) now throw. Move expressions to the `*Raw()` methods.

---

## [1.1.0] — 2026-04-11

### Added

- `src/Seeder/Seeder.php` — abstract base class for all seeders. Defines `run(\PDO $pdo): void` contract. Exposes `call(string ...$seederClasses): void` for chaining seeders from within `DatabaseSeeder`. PDO injected via `setPdo()` before `run()` — managed by `SeederRunner`, not intended for manual use.
- `src/Seeder/SeederRunner.php` — discovers and executes seeders from a given directory. Loads all PHP files in the seeders directory before running so `call()` chains always resolve. Accepts an optional output callback `fn(string $class, string $status): void`. Throws `\RuntimeException` if the target class is not found or does not extend `Seeder`.
- `tests/Seeder/SeederRunnerTest.php` — 9 tests covering: single seeder execution, output callback, class-not-found, non-Seeder class, `call()` chaining, broken chain, and `loadAll()` ensuring all files are available before any seeder runs.

**Tests: 178 → 187. Assertions: 284 → 296. All green.**

## [1.0.0] — 2026-03-23

No changes in this phase. Package is stable at v0.3.0.

---

## [0.3.0] — Phase 3

### Added

- `QueryBuilder` — fluent SQL builder. `table()`, `select()`, `where()`, `orWhere()`, `whereIn()`, `whereNull()`, `whereNotNull()`, `orderBy()`, `limit()`, `offset()`, `get()`, `first()`, `find()`, `count()`, `exists()`, `insert()`, `update()`, `delete()`.
- `Model` — Active Record base class. `$table`, `$primaryKey`, `$fillable`, `$hidden`, `$casts`, `$timestamps`. Static methods: `all()`, `find()`, `create()`, `where()`. Instance methods: `save()`, `delete()`, `fill()`, `toArray()`.
- Relations — `hasOne()`, `hasMany()`, `belongsTo()`. Lazy-loaded via magic property access.
- `Paginator` — `paginate(int $perPage)` returns `PaginatorResult` with `items`, `total`, `perPage`, `currentPage`, `lastPage`, `hasMorePages()`, `links()`.
- Soft deletes — `SoftDelete` trait. `delete()` sets `deleted_at` instead of removing the row. `withTrashed()`, `onlyTrashed()`, `restore()`, `forceDelete()`.
- `Connection` — `Connection::make(array $config)` static factory. Wraps PDO with `getPdo()`, `table()` (returns QueryBuilder), `transaction(callable)`, `beginTransaction()`, `commit()`, `rollback()`.
- `Migration` — base class for migrations with `up(PDO $pdo)` and `down(PDO $pdo)`.
- `MigrationRunner` — discovers and runs migration files. `run()`, `rollback()`, `fresh()`, `status()`. Tracks batches in `_migrations` table.
- Type casting in `Model` — `$casts = ['active' => 'bool', 'price' => 'float', 'qty' => 'int']`.

### Fixed

- N+A — initial implementation, no prior bugs.
