<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Query;

use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Laravel\Connection;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Processors\Processor as BaseProcessor;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;

/**
 * The Elasticsearch query builder returned by Connection::query() and
 * Connection::table().
 *
 * Laravel's where methods build the where tree (where with `=`, `!=`, `<>`,
 * `<`, `<=`, `>`, `>=`, `like`, `not like`; whereIn, whereNotIn,
 * whereBetween, whereNull, whereNotNull, whereNot and nested closures, each
 * with its or-variant); wherePrefix is added here. Compiler turns the tree
 * into DSL the way pdphilip/elasticsearch 5.7.1 does, Processor turns hits
 * into rows (arrays with `id`, `_id` and `_meta`).
 *
 * A query without limit() asks for its defaultLimit (a model's
 * `$defaultLimit`), else the connection's default limit (1000).
 * Writes refresh the index unless withoutRefresh() or withRefresh() say
 * otherwise; update() and delete() run `_update_by_query` and
 * `_delete_by_query`, with an id when one is given.
 *
 * Vector and hybrid search: knn() adds top-level `knn`, semantic() a
 * `semantic` where, hybrid() and rerank() a `retriever` (the wheres then move
 * into it), minScore() `min_score`.
 */
final class Builder extends BaseBuilder
{
    /**
     * Extra top-level body params for searches (`track_total_hits` from the
     * connection's `options.track_total_hits`).
     *
     * @var array<string, mixed>
     */
    public array $bodyParameters = [];

    /**
     * The `size` of a search without limit(); null uses the connection's
     * default limit. Models set their `$defaultLimit` here.
     */
    public ?int $defaultLimit = null;

    /**
     * Point in time for search_after paging; the search then has no index.
     */
    public ?string $pitId = null;

    public string $keepAlive = '1m';

    /** @var list<mixed>|null */
    public ?array $searchAfter = null;

    /**
     * Refresh param for writes: true, false or `wait_for` (bulk only).
     */
    public bool|string $refresh = true;

    /**
     * `op_type` for every bulk action, unless a document sets `_op_type`.
     */
    public ?string $opType = null;

    /**
     * How `_delete_by_query` handles version conflicts: `abort` (pdphilip's
     * default) or `proceed`. `_update_by_query` always proceeds, as in pdphilip.
     */
    public string $conflicts = 'abort';

    /**
     * The values onConflicts() accepts.
     */
    public const array CONFLICTS = ['abort', 'proceed'];

    /**
     * Keep `id` in the stored source on insert (pdphilip's `store_ids_in_document`).
     */
    public bool $storeIds = false;

    /**
     * Appended to the prefixed index name (DynamicIndex suffixes).
     */
    public string $indexSuffix = '';

    /**
     * Field to query instead, per field (a text field to its keyword subfield).
     *
     * @var array<string, string>
     */
    public array $fieldMap = [];

    /**
     * Top-level kNN searches, one per knn() call.
     *
     * @var list<Knn>
     */
    public array $knn = [];

    /**
     * The retrievers of hybrid(); a search with them sends `retriever`.
     */
    public ?Retrievers $retrievers = null;

    /**
     * The text_similarity_reranker of rerank().
     *
     * @var array{field: string, text: string, inferenceId: string, rankWindowSize: int|null, minScore: float|null}|null
     */
    public ?array $rerank = null;

    /**
     * `min_score` of the search.
     */
    public ?float $minScore = null;

    public function __construct(ConnectionInterface $connection, ?Grammar $grammar = null, ?BaseProcessor $processor = null)
    {
        parent::__construct($connection, $grammar, $processor);

        if ($connection instanceof Connection && $connection->trackTotalHits !== null) {
            $this->bodyParameters['track_total_hits'] = $connection->trackTotalHits;
        }
    }

    // Where clauses

    /**
     * A prefix query on $column.
     *
     * @param  array<string, mixed>  $options  Extra prefix query options, such as `case_insensitive`.
     */
    public function wherePrefix(string $column, string $value, string $boolean = 'and', bool $not = false, array $options = []): static
    {
        $this->wheres[] = ['type' => 'Prefix', 'column' => $column, 'value' => $value, 'boolean' => $boolean, 'not' => $not, 'options' => $options];

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function orWherePrefix(string $column, string $value, array $options = []): static
    {
        return $this->wherePrefix($column, $value, 'or', false, $options);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function whereNotPrefix(string $column, string $value, array $options = []): static
    {
        return $this->wherePrefix($column, $value, 'and', true, $options);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function orWhereNotPrefix(string $column, string $value, array $options = []): static
    {
        return $this->wherePrefix($column, $value, 'or', true, $options);
    }

    /**
     * A raw query clause, as an array or JSON string.
     *
     * @param  array<string, mixed>|string|Expression  $sql
     * @param  array<array-key, mixed>  $bindings  Unused.
     * @param  string  $boolean
     */
    #[\Override]
    public function whereRaw($sql, $bindings = [], $boolean = 'and'): static
    {
        $this->wheres[] = ['type' => 'raw', 'sql' => $sql, 'boolean' => $boolean];

        return $this;
    }

    /**
     * A `semantic` query on a semantic_text field, combined with the other
     * wheres like any where.
     */
    public function semantic(string $column, string $text, string $boolean = 'and'): static
    {
        $this->wheres[] = ['type' => 'Semantic', 'column' => $column, 'value' => $text, 'boolean' => $boolean];

        return $this;
    }

    public function orSemantic(string $column, string $text): static
    {
        return $this->semantic($column, $text, 'or');
    }

    // Vector and hybrid search

    /**
     * A top-level kNN search on $field (each call adds one). $filter gets a
     * fresh builder whose wheres become the kNN `filter`. Without a vector,
     * $inferenceId embeds $text at search time (`query_vector_builder`).
     *
     * @param  list<float|int>|null  $vector
     * @param  (\Closure(Builder): mixed)|null  $filter
     */
    public function knn(
        string $field,
        ?array $vector = null,
        int $k = 10,
        ?int $candidates = null,
        ?float $similarity = null,
        ?\Closure $filter = null,
        ?float $boost = null,
        ?string $inferenceId = null,
        ?string $text = null,
    ): static {
        $this->knn[] = Knn::make($this, $field, $vector, $k, $candidates, $similarity, $filter, $boost, $inferenceId, $text);

        return $this;
    }

    /**
     * Search with retrievers: $callback gets a Retrievers to add standard()
     * and knn() retrievers to and pick rrf() (the default) or linear().
     * The builder's own wheres then filter every retriever.
     *
     * @param  \Closure(Retrievers): mixed  $callback
     */
    public function hybrid(\Closure $callback): static
    {
        $retrievers = new Retrievers($this);
        $callback($retrievers);
        $this->retrievers = $retrievers;

        return $this;
    }

    /**
     * Rerank the results (of hybrid(), else of the wheres and knn()) with
     * a text_similarity_reranker on $field against $text.
     */
    public function rerank(string $field, string $text, string $inferenceId, ?int $rankWindowSize = null, ?float $minScore = null): static
    {
        $this->rerank = ['field' => $field, 'text' => $text, 'inferenceId' => $inferenceId, 'rankWindowSize' => $rankWindowSize, 'minScore' => $minScore];

        return $this;
    }

    /**
     * Drop hits scoring below $score (`min_score`).
     */
    public function minScore(float $score): static
    {
        $this->minScore = $score;

        return $this;
    }

    // Ordering

    /**
     * @param  \Closure|BaseBuilder|Expression|string  $column
     * @param  \SortDirection|string|array<string, mixed>  $direction  A direction, or the options with asc.
     * @param  array<string, mixed>  $options  `missing`, `mode`, `nested`, `unmapped_type`.
     */
    #[\Override]
    public function orderBy($column, $direction = 'asc', array $options = []): static
    {
        if (is_array($direction)) {
            [$options, $direction] = [$direction, 'asc'];
        }

        // As pdphilip: anything but `asc` sorts descending.
        parent::orderBy($column, match (true) {
            $direction instanceof \SortDirection => $direction,
            strtolower($direction) === 'asc' => 'asc',
            default => 'desc',
        });

        $orders = (array) $this->orders;
        $orders[(int) array_key_last($orders)]['options'] = $options;
        $this->orders = $orders;

        return $this;
    }

    /**
     * @param  \Closure|BaseBuilder|Expression|string  $column
     * @param  array<string, mixed>  $options
     */
    #[\Override]
    public function orderByDesc($column, array $options = []): static
    {
        return $this->orderBy($column, 'desc', $options);
    }

    // Options

    public function withoutRefresh(): static
    {
        return $this->withRefresh(false);
    }

    public function withRefresh(bool|string $refresh): static
    {
        $this->refresh = $refresh;

        return $this;
    }

    /**
     * Count version conflicts in delete() instead of aborting on the first
     * (`conflicts=proceed`), as pdphilip's proceedOnConflicts().
     */
    public function proceedOnConflicts(): static
    {
        return $this->onConflicts('proceed');
    }

    /**
     * Set how delete() handles version conflicts: `abort` or `proceed`.
     *
     * @throws \InvalidArgumentException for any other value
     */
    public function onConflicts(string $option = 'proceed'): static
    {
        if (! in_array($option, self::CONFLICTS, true)) {
            throw new \InvalidArgumentException("{$option} is an invalid conflict option, valid options are: ".implode(', ', self::CONFLICTS));
        }

        $this->conflicts = $option;

        return $this;
    }

    public function withOpType(?string $opType): static
    {
        $this->opType = $opType;

        return $this;
    }

    public function withSuffix(string $suffix): static
    {
        $this->indexSuffix = $suffix;

        return $this;
    }

    /**
     * @param  array<string, string>  $map
     */
    public function withFieldMap(array $map): static
    {
        $this->fieldMap = $map;

        return $this;
    }

    public function withTrackTotalHits(bool|int $value = true): static
    {
        $this->bodyParameters['track_total_hits'] = $value;

        return $this;
    }

    /**
     * Search a point in time from $searchAfter on (the index is then implied by the PIT).
     *
     * @param  list<mixed>|null  $searchAfter
     */
    public function viaPit(string $pitId, ?array $searchAfter = null, ?string $keepAlive = null): static
    {
        $this->pitId = $pitId;
        $this->searchAfter = $searchAfter;
        $this->keepAlive = $keepAlive ?? $this->keepAlive;

        return $this;
    }

    /**
     * @param  list<mixed>|null  $searchAfter
     */
    public function searchAfter(?array $searchAfter): static
    {
        $this->searchAfter = $searchAfter;

        return $this;
    }

    /**
     * The index (or pattern) the query runs on: prefix, table, suffix.
     */
    public function getFrom(): string
    {
        $prefix = $this->esConnection()->getIndexPrefix();
        $table = is_string($this->from) ? $this->from : '';

        if ($prefix !== '' && str_starts_with($table, $prefix)) {
            $table = substr($table, strlen($prefix));
        }

        if ($this->indexSuffix !== '' && str_ends_with($table, $this->indexSuffix)) {
            $table = substr($table, 0, -strlen($this->indexSuffix));
        }

        return $prefix.$table.$this->indexSuffix;
    }

    /**
     * The `size` of a search: limit(), else defaultLimit, else the
     * connection's default limit.
     */
    public function resolvedSize(): int
    {
        return $this->limit ?? $this->defaultLimit ?? $this->esConnection()->getDefaultLimit();
    }

    // Reads

    /**
     * The search params get() would send (`index`, `body`, maybe `_source`).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toDsl(): array
    {
        $this->applyBeforeQueryCallbacks();

        return $this->compiler()->searchParams($this);
    }

    /**
     * The search params as JSON, for logs and dd().
     */
    #[\Override]
    public function toSql(): string
    {
        return json_encode($this->toDsl(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    // @phpstan-ignore method.childReturnType (a search Response, read by Processor)
    #[\Override]
    protected function runSelect(): Response
    {
        return $this->esConnection()->select($this->toDsl());
    }

    /**
     * Matching documents, from `_count`.
     *
     * @param  string|array<array-key, mixed>|Expression  $columns  Unused.
     */
    #[\Override]
    #[\NoDiscard]
    public function count($columns = '*'): int
    {
        $this->applyBeforeQueryCallbacks();

        return max(0, $this->esConnection()->count($this->compiler()->countParams($this)));
    }

    #[\Override]
    #[\NoDiscard]
    public function exists(): bool
    {
        return $this->totalHits(true) > 0;
    }

    /**
     * hits.total of the query (unlimited, unsorted, without source), with
     * `track_total_hits` from the builder, else true, so it is exact.
     *
     * @param  array<array-key, mixed>  $columns  Unused.
     */
    #[\Override]
    public function getCountForPagination($columns = ['*']): int
    {
        return max(0, $this->totalHits($this->bodyParameters['track_total_hits'] ?? true));
    }

    /**
     * Search with a raw body on this query's index and return the rows.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $options  Extra search params.
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function rawSearch(array $body, array $options = []): array
    {
        return Processor::rows($this->esConnection()->select(['index' => $this->getFrom(), 'body' => $body, ...$options]));
    }

    /**
     * Run search params as given (index included) and return the response.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function rawDsl(array $params): array
    {
        return $this->esConnection()->select($params)->asArray();
    }

    /**
     * chunkById by `_id` pages through a point in time with search_after
     * (sorting on `_id` needs `options.allow_id_sort`); other columns use
     * Laravel's where-after-last-id paging.
     *
     * @param  int  $count
     * @param  string|null  $column
     * @param  string|null  $alias
     * @param  bool|\SortDirection  $descending
     */
    #[\Override]
    public function orderedChunkById($count, callable $callback, $column = null, $alias = null, $descending = false): bool
    {
        if (in_array($column ?? '_id', ['_id', 'id'], true) && ! $this->esConnection()->allowIdSort) {
            return $this->chunkByPit($count, $callback); // @phpstan-ignore argument.type (rows are arrays, not stdClass)
        }

        return parent::orderedChunkById($count, $callback, $column ?? '_id', $alias, $descending);
    }

    /**
     * Page through every match with a point in time and search_after, in
     * `_shard_doc` order. $callback gets a Collection of rows and the page
     * number; returning false stops. The PIT is closed afterwards, also when
     * the callback stops or throws.
     *
     * @param  callable(Collection<int, array<string, mixed>>, int): mixed  $callback
     */
    public function chunkByPit(int $count, callable $callback, string $keepAlive = '1m'): bool
    {
        $connection = $this->esConnection();
        $pitId = $connection->openPit(['index' => $this->getFrom(), 'keep_alive' => $keepAlive]);
        $searchAfter = null;
        $page = 1;

        try {
            do {
                $clone = (clone $this)->limit($count)->viaPit($pitId, $searchAfter, $keepAlive);
                $rows = Processor::rows($connection->select($clone->toDsl()));

                if ($rows === []) {
                    break;
                }

                if ($callback(new Collection($rows), $page++) === false) {
                    return false;
                }

                $searchAfter = Processor::afterKey($rows);
            } while (count($rows) === $count && $searchAfter !== null);
        } finally {
            $connection->closePit(['body' => ['id' => $pitId]]);
        }

        return true;
    }

    // Writes

    /**
     * Bulk-index one document or a list of them.
     *
     * @param  array<array-key, mixed>  $values
     */
    #[\Override]
    public function insert(array $values): bool
    {
        if ($values === []) {
            return true;
        }

        $documents = array_all($values, static fn (mixed $value): bool => is_array($value)) ? array_values($values) : [$values];

        $response = $this->esConnection()->insert($this->compiler()->bulkParams($this, $documents));

        return ($response->asArray()['errors'] ?? false) !== true;
    }

    /**
     * Index one document and return its `_id` (the given one, or the one
     * Elasticsearch generated).
     *
     * @param  array<string, mixed>  $values
     * @param  string|null  $sequence  Unused.
     */
    // @phpstan-ignore method.childReturnType (document ids are strings)
    #[\Override]
    #[\NoDiscard]
    public function insertGetId(array $values, $sequence = null): string
    {
        $response = $this->esConnection()->insert($this->compiler()->bulkParams($this, [$values]))->asArray();
        $item = $response['items'][0] ?? [];
        $result = is_array($item) ? reset($item) : null;

        return is_array($result) ? (string) ($result['_id'] ?? '') : '';
    }

    /**
     * Set $values on every match (`_update_by_query` with a script); returns
     * the number of updated documents.
     *
     * @param  array<array-key, mixed>  $values
     */
    #[\Override]
    public function update(array $values): int
    {
        $this->applyBeforeQueryCallbacks();

        $response = $this->esConnection()->update($this->compiler()->updateByQueryParams($this, $values));

        return (int) ($response->asArray()['updated'] ?? 0);
    }

    /**
     * Delete every match (or the document with $id) with `_delete_by_query`;
     * returns the number of deleted documents.
     *
     * @param  mixed  $id
     */
    #[\Override]
    public function delete($id = null): int
    {
        if ($id !== null) {
            $this->where('id', '=', $id);
        }

        $this->applyBeforeQueryCallbacks();

        $response = $this->esConnection()->delete($this->compiler()->deleteByQueryParams($this));

        return (int) ($response->asArray()['deleted'] ?? 0);
    }

    #[\Override]
    public function newQuery(): static
    {
        $query = parent::newQuery();
        assert($query instanceof self);
        $query->fieldMap = $this->fieldMap;
        $query->indexSuffix = $this->indexSuffix;
        $query->defaultLimit = $this->defaultLimit;

        return $query;
    }

    /**
     * @param  int  $perPage
     * @param  array<array-key, mixed>|string  $columns
     * @param  string  $cursorName
     * @param  Cursor|string|null  $cursor
     */
    #[\Override]
    public function cursorPaginate($perPage = 15, $columns = ['*'], $cursorName = 'cursor', $cursor = null): never
    {
        throw new \BadMethodCallException('cursorPaginate() is not supported; use chunkById() or paginate().');
    }

    private function totalHits(bool|int $trackTotalHits): int
    {
        $this->applyBeforeQueryCallbacks();

        $query = $this->cloneWithout(['columns', 'orders', 'limit', 'offset'])->limit(0);
        $query->bodyParameters['track_total_hits'] = $trackTotalHits;

        return Processor::total($this->esConnection()->select($query->compiler()->searchParams($query)));
    }

    private function compiler(): Compiler
    {
        $grammar = $this->grammar;

        return $grammar instanceof Compiler ? $grammar : throw new \LogicException('The Elasticsearch builder needs the Compiler grammar.');
    }

    private function esConnection(): Connection
    {
        $connection = $this->connection;

        return $connection instanceof Connection ? $connection : throw new \LogicException('The Elasticsearch builder needs an Elasticsearch connection.');
    }
}
