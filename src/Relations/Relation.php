<?php

namespace Luany\Database\Relations;

use Luany\Database\Model;
use Luany\Database\ModelQuery;
use Luany\Database\QueryBuilder;

/**
 * Base class of relation descriptors.
 *
 * — Lazy loading:  $model->relation           → getResults()
 * — Eager loading: Model::with('relation')    → batchLoad() (ONE query for all parents)
 * — Constraints:   with(['relation' => fn ($q) => …]) → constrain()
 * — Existence:     whereHas('relation') / withCount('relation') → existenceQuery()
 *
 * $post->comments() in a foreach or in JSON gives the same models as $post->comments.
 *
 * @implements \IteratorAggregate<int, Model>
 */
abstract class Relation implements \IteratorAggregate, \JsonSerializable
{
    /** @var (\Closure(ModelQuery<Model>): mixed)|null */
    protected ?\Closure $constraint = null;

    /** Leaves room for the parameters of the constraint on SQLite. */
    private const KEYS_PER_QUERY = 30000;

    private static int $aliasCounter = 0;

    abstract public function getResults(): mixed;

    public function getIterator(): \Traversable
    {
        $results = $this->getResults();

        return new \ArrayIterator(is_array($results) ? $results : array_filter([$results]));
    }

    public function jsonSerialize(): mixed
    {
        return $this->getResults();
    }

    /**
     * @param array<int, Model> $models
     */
    abstract public function batchLoad(array $models, string $relationName): void;

    /**
     * Extra conditions for the related query (constrained eager loading).
     *
     * @param (\Closure(ModelQuery<Model>): mixed)|null $constraint
     */
    public function constrain(?\Closure $constraint): static
    {
        $this->constraint = $constraint;
        return $this;
    }

    /**
     * Correlated subquery (no SELECT list yet) matching related rows of a
     * parent row of $parentTable. Used by whereHas() / withCount().
     *
     * @param (\Closure(ModelQuery<Model>): mixed)|null $constraint
     */
    public function existenceQuery(string $parentTable, ?\Closure $constraint = null): QueryBuilder
    {
        throw new \LogicException(static::class . ' does not support whereHas() / withCount().');
    }

    /**
     * Base query for the related model: its global scopes (SoftDeletes) plus
     * the eager-load constraint, if any.
     *
     * @param class-string<Model> $class
     */
    protected function newRelatedQuery(string $class): QueryBuilder
    {
        $query = $class::query();

        if ($this->constraint !== null) {
            ($this->constraint)($query);
        }

        return $query->toBase();
    }

    /**
     * Only the rows of the given parent (or parents): kept apart from the
     * conditions of the constraint, so an orWhere() there stays inside.
     *
     * @param mixed $value the key, or a list of keys
     */
    protected function keyed(QueryBuilder $query, string $column, mixed $value): QueryBuilder
    {
        return $query->scope('luany.key.' . $column, static fn (QueryBuilder $q) => is_array($value)
            ? $q->whereIn($column, array_values($value))
            : $q->where($column, '=', $value));
    }

    /**
     * Rows of every parent in $keys. Drivers accept at most 65,535 parameters
     * in a query (SQLite 32,766): longer lists take one query per block. Each
     * parent is in one block only, so its rows keep their order. A constraint
     * with limit() counts rows of all parents together and is not split.
     *
     * @param list<mixed> $keys
     * @return array<int, array<string, mixed>>
     */
    protected function rowsFor(QueryBuilder $query, string $column, array $keys): array
    {
        $blocks = $query->isLimited() ? [$keys] : array_chunk($keys, self::KEYS_PER_QUERY);
        $rows   = [];
        foreach ($blocks as $block) {
            $rows = array_merge($rows, $this->keyed(clone $query, $column, $block)->get());
        }

        return $rows;
    }

    protected function correlated(QueryBuilder $query, string $column, string $parentColumn): QueryBuilder
    {
        return $query->scope('luany.key.' . $column, static fn (QueryBuilder $q) => $q->whereColumn($column, '=', $parentColumn));
    }

    /**
     * Related query aliased for use inside a correlated subquery, with the
     * user constraint applied after aliasing (so nested whereHas() inside the
     * constraint correlates with the alias).
     *
     * @param class-string<Model>                       $class
     * @param (\Closure(ModelQuery<Model>): mixed)|null $constraint
     * @return array{0: QueryBuilder, 1: string} [query, alias]
     */
    protected function aliasedRelatedQuery(string $class, ?\Closure $constraint): array
    {
        $alias = 'luany_rel_' . (++self::$aliasCounter);
        $query = $class::query();
        $query->toBase()->alias($alias);
        $query->setTableReference($alias);

        if ($constraint !== null) {
            $constraint($query);
        }

        return [$query->toBase(), $alias];
    }
}
