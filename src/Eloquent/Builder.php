<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Eloquent;

use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The Eloquent builder for Elasticsearch models. Reads hydrate models from
 * the rows Query\Builder returns (sized by the model's `$defaultLimit`,
 * which the model hands to Query\Builder); where, order, limit and the write options
 * (withoutRefresh(), withOpType(), withSuffix(), searchAfter(), ...) forward
 * to Query\Builder, as do the vector and hybrid search methods (knn(),
 * semantic(), hybrid(), rerank(), minScore()).
 *
 * @template TModel of Model
 *
 * @extends EloquentBuilder<TModel>
 */
final class Builder extends EloquentBuilder
{
    /**
     * Search with a raw body on the model's index and hydrate the hits.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $options  Extra search params.
     * @return EloquentCollection<int, TModel>
     */
    #[\NoDiscard]
    public function rawSearch(array $body, array $options = []): EloquentCollection
    {
        return $this->hydrate($this->esQuery()->rawSearch($body, $options));
    }

    /**
     * Run search params as given (index included) and return the response array.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function rawDsl(array $params): array
    {
        return $this->esQuery()->rawDsl($params);
    }

    /**
     * The search params get() would send, scopes applied.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toDsl(): array
    {
        return $this->baseQuery()->toDsl();
    }

    /**
     * Bulk-index documents; a wildcard suffix (a DynamicIndex read) becomes
     * the model's write suffix.
     *
     * @param  array<array-key, mixed>  $values
     */
    public function insert(array $values): bool
    {
        return $this->writeQuery()->insert($values);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  string|null  $sequence  Unused.
     */
    #[\NoDiscard]
    public function insertGetId(array $values, $sequence = null): string
    {
        return $this->writeQuery()->insertGetId($values);
    }

    /**
     * By `_id` (the default) pages through a point in time with search_after,
     * unless the connection allows sorting on `_id`; other columns use
     * Laravel's where-after-last-id paging.
     *
     * @param  int  $count
     * @param  callable(Collection<int, TModel>, int): mixed  $callback  Gets an Eloquent Collection.
     * @param  string|null  $column
     * @param  string|null  $alias
     * @param  bool|\SortDirection  $descending
     */
    #[\Override]
    public function orderedChunkById($count, callable $callback, $column = null, $alias = null, $descending = false)
    {
        $column ??= $this->defaultKeyName();
        $connection = $this->esQuery()->getConnection();

        if (in_array($column, ['_id', 'id'], true) && $connection instanceof Connection && ! $connection->allowIdSort) {
            return $this->baseQuery()->chunkByPit(
                $count,
                fn (Collection $rows, int $page): mixed => $callback($this->hydrate($rows->all()), $page),
            );
        }

        return parent::orderedChunkById($count, $callback, $column, $alias, $descending);
    }

    private function writeQuery(): QueryBuilder
    {
        $query = clone $this->esQuery();

        if (str_contains($query->indexSuffix, '*')) {
            $this->model->routeWrite($query);
        }

        return $query;
    }

    /**
     * The query with global scopes applied.
     */
    private function baseQuery(): QueryBuilder
    {
        $query = $this->toBase();

        return $query instanceof QueryBuilder ? $query : throw new \LogicException('Elasticsearch models need the Elasticsearch query builder.');
    }

    private function esQuery(): QueryBuilder
    {
        $query = $this->query;

        return $query instanceof QueryBuilder ? $query : throw new \LogicException('Elasticsearch models need the Elasticsearch query builder.');
    }
}
