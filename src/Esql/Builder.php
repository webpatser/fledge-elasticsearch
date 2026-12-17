<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Esql;

use Closure;
use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\EsqlAsyncQuery;
use Fledge\Elasticsearch\Client\EsqlResult;
use Fledge\Elasticsearch\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Traits\Conditionable;
use InvalidArgumentException;

use function Fledge\Async\async;

/**
 * A fluent ES|QL query: each call appends a pipe command in call order, and
 * consecutive where() calls share one `WHERE a AND b` command.
 *
 *     Post::esql()->where('status', 'live')->sortDesc('published_at')->limit(10)->get();
 *
 * Values are always sent as named params (`?p0`, `?p1`, ...), never written
 * into the query; identifiers are validated and quoted by the Grammar. A
 * builder from Model::esql() reads `_id` metadata and hydrates models when
 * the rows still carry `_id`; otherwise get() returns plain rows.
 */
final class Builder
{
    use Conditionable;

    /**
     * Indices (or patterns) of the FROM command.
     *
     * @var list<string>
     */
    public private(set) array $from = [];

    /**
     * Metadata fields of FROM ... METADATA.
     *
     * @var list<string>
     */
    public private(set) array $metadata = [];

    /**
     * The pipe commands after FROM, in order.
     *
     * @var list<array<string, mixed>>
     */
    public private(set) array $commands = [];

    /**
     * Request options passed to the `_query` endpoint (locale, time_zone, filter, ...).
     *
     * @var array<string, mixed>
     */
    private array $options = [];

    public function __construct(private readonly Client $client, private readonly ?Model $model = null) {}

    /**
     * The source index or indices (`posts`, `logs-*`, `['posts', 'archive']`).
     *
     * @param  string|array<array-key, string>  $index
     */
    public function from(string|array $index): static
    {
        $indices = is_string($index) ? explode(',', $index) : array_values($index);
        $this->from = array_map(static fn (string $i): string => Grammar::index(trim($i)), $indices);

        return $this;
    }

    /**
     * Read metadata fields with the rows (`FROM posts METADATA _id, _score`).
     */
    public function withMetadata(string ...$fields): static
    {
        foreach ($fields as $field) {
            if (! in_array($field, Grammar::METADATA, true)) {
                throw new InvalidArgumentException(sprintf('Unknown ES|QL metadata field [%s].', $field));
            }

            if (! in_array($field, $this->metadata, true)) {
                $this->metadata[] = $field;
            }
        }

        return $this;
    }

    /**
     * Request options for the `_query` call (locale, time_zone, filter, profile, columnar...).
     *
     * @param  array<string, mixed>  $options
     */
    public function withOptions(array $options): static
    {
        $this->options = [...$this->options, ...$options];

        return $this;
    }

    /**
     * `where('status', 'live')`, `where('views', '>', 10)` or a nested `where(fn ($q) => ...)` group.
     * Operators: =, ==, !=, <>, <, <=, >, >=, like, not like, rlike, not rlike.
     */
    public function where(Closure|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        if ($column instanceof Closure) {
            return $this->whereNested($column, $boolean);
        }

        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        if (! is_string($operator)) {
            throw new InvalidArgumentException('An ES|QL where operator must be a string.');
        }

        $operator = Grammar::operator($operator);

        if ($value === null && ! in_array($operator, ['=', '==', '!=', '<>'], true)) {
            throw new InvalidArgumentException(sprintf('The ES|QL operator [%s] cannot compare with null.', $operator));
        }

        return $this->addWhere(['type' => 'basic', 'column' => $this->column($column), 'operator' => $operator, 'value' => $value], $boolean);
    }

    public function orWhere(Closure|string $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->where($column, $operator, $value, 'or');
    }

    /**
     * @param  iterable<mixed>  $values
     */
    public function whereIn(string $column, iterable $values, string $boolean = 'and', bool $not = false): static
    {
        $values = array_values(is_array($values) ? $values : iterator_to_array($values, false));

        return $this->addWhere(['type' => 'in', 'column' => $this->column($column), 'values' => $values, 'not' => $not], $boolean);
    }

    /**
     * @param  iterable<mixed>  $values
     */
    public function orWhereIn(string $column, iterable $values): static
    {
        return $this->whereIn($column, $values, 'or');
    }

    /**
     * @param  iterable<mixed>  $values
     */
    public function whereNotIn(string $column, iterable $values, string $boolean = 'and'): static
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    /**
     * @param  iterable<mixed>  $values
     */
    public function orWhereNotIn(string $column, iterable $values): static
    {
        return $this->whereIn($column, $values, 'or', true);
    }

    public function whereNull(string $column, string $boolean = 'and', bool $not = false): static
    {
        return $this->addWhere(['type' => 'null', 'column' => $this->column($column), 'not' => $not], $boolean);
    }

    public function orWhereNull(string $column): static
    {
        return $this->whereNull($column, 'or');
    }

    public function whereNotNull(string $column, string $boolean = 'and'): static
    {
        return $this->whereNull($column, $boolean, true);
    }

    public function orWhereNotNull(string $column): static
    {
        return $this->whereNull($column, 'or', true);
    }

    /**
     * Inclusive range: `(col >= ?p0 AND col <= ?p1)`.
     *
     * @param  array<array-key, mixed>  $values  [min, max]
     */
    public function whereBetween(string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        $values = array_values($values);

        if (count($values) !== 2) {
            throw new InvalidArgumentException('whereBetween() needs exactly two values.');
        }

        return $this->addWhere(['type' => 'between', 'column' => $this->column($column), 'values' => $values, 'not' => $not], $boolean);
    }

    /**
     * @param  array<array-key, mixed>  $values  [min, max]
     */
    public function whereNotBetween(string $column, array $values, string $boolean = 'and'): static
    {
        return $this->whereBetween($column, $values, $boolean, true);
    }

    /**
     * A raw condition; `?name` / `?` placeholders take $bindings, sent as params.
     *
     * @param  array<array-key, mixed>  $bindings
     */
    public function whereRaw(string $expression, array $bindings = [], string $boolean = 'and'): static
    {
        if (trim($expression) === '') {
            throw new InvalidArgumentException('An ES|QL where expression cannot be empty.');
        }

        return $this->addWhere(['type' => 'raw', 'expression' => $expression, 'bindings' => $bindings], $boolean);
    }

    /**
     * @param  array<array-key, mixed>  $bindings
     */
    public function orWhereRaw(string $expression, array $bindings = []): static
    {
        return $this->whereRaw($expression, $bindings, 'or');
    }

    /**
     * Keep only these columns (wildcards allowed: `KEEP title, author.*`).
     *
     * @param  string|list<string>  ...$columns
     */
    public function keep(string|array ...$columns): static
    {
        return $this->push(['type' => 'keep', 'columns' => $this->columns($columns, wildcard: true)]);
    }

    /**
     * Drop these columns (wildcards allowed).
     *
     * @param  string|list<string>  ...$columns
     */
    public function drop(string|array ...$columns): static
    {
        return $this->push(['type' => 'drop', 'columns' => $this->columns($columns, wildcard: true)]);
    }

    /**
     * Computed columns: `eval('total = price * qty')` or `eval(['total' => 'price * qty'])`.
     * Expressions are code, not values: bind values through where() or raw().
     *
     * @param  string|array<array-key, string>  $expressions
     */
    public function eval(string|array $expressions): static
    {
        return $this->push(['type' => 'eval', 'fields' => self::fields($expressions)]);
    }

    /**
     * Rename columns: `rename(['old' => 'new'])` becomes `RENAME old AS new`.
     *
     * @param  array<string, string>  $columns
     */
    public function rename(array $columns): static
    {
        if ($columns === []) {
            throw new InvalidArgumentException('rename() needs at least one column.');
        }

        $pairs = [];

        foreach ($columns as $from => $to) {
            $pairs[] = [$this->column((string) $from), $this->column($to)];
        }

        return $this->push(['type' => 'rename', 'pairs' => $pairs]);
    }

    /**
     * Aggregate: `stats('count = COUNT(*)', by: 'category')`, or
     * `stats(['count' => 'COUNT(*)'], by: ['category', 'bucket' => 'BUCKET(published_at, 1 month)'])`.
     *
     * @param  string|array<array-key, string>  $aggregations
     * @param  string|array<array-key, string>|null  $by  columns, or alias => grouping expression
     */
    public function stats(string|array $aggregations, string|array|null $by = null): static
    {
        $groups = [];

        foreach ((array) $by as $alias => $expression) {
            $groups[] = is_string($alias)
                ? ['alias' => $this->column($alias), 'expression' => Grammar::expression($expression)]
                : ['alias' => null, 'expression' => $this->column($expression), 'column' => true];
        }

        return $this->push(['type' => 'stats', 'aggregations' => self::fields($aggregations), 'by' => $groups]);
    }

    /**
     * Sort by a column; consecutive sort() calls share one SORT command.
     *
     * @param  string|null  $nulls  first or last
     */
    public function sort(string $column, string $direction = 'asc', ?string $nulls = null): static
    {
        if ($nulls !== null && ! in_array(strtolower($nulls), ['first', 'last'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported ES|QL nulls order [%s].', $nulls));
        }

        $order = [
            'column' => $this->column($column),
            'direction' => Grammar::direction($direction),
            'nulls' => $nulls === null ? null : strtoupper($nulls),
        ];

        $last = array_key_last($this->commands);

        if ($last !== null && $this->commands[$last]['type'] === 'sort') {
            $this->commands[$last]['orders'][] = $order;

            return $this;
        }

        return $this->push(['type' => 'sort', 'orders' => [$order]]);
    }

    /**
     * @param  string|null  $nulls  first or last
     */
    public function sortDesc(string $column, ?string $nulls = null): static
    {
        return $this->sort($column, 'desc', $nulls);
    }

    /**
     * Alias of sort(), as on Laravel's query builder.
     */
    public function orderBy(string $column, string $direction = 'asc'): static
    {
        return $this->sort($column, $direction);
    }

    public function orderByDesc(string $column): static
    {
        return $this->sort($column, 'desc');
    }

    /**
     * `LIMIT n`, or `LIMIT n BY col, ...` (n rows per group; preview in ES 9.4 and 9.5).
     *
     * @param  string|list<string>|null  $by
     */
    public function limit(int $count, string|array|null $by = null): static
    {
        if ($count < 0) {
            throw new InvalidArgumentException('An ES|QL limit cannot be negative.');
        }

        return $this->push(['type' => 'limit', 'count' => $count, 'by' => $this->columns([$by ?? []])]);
    }

    /**
     * Alias of limit(), as on Laravel's query builder.
     */
    public function take(int $count): static
    {
        return $this->limit($count);
    }

    /**
     * Keep the first row per value of these columns: `LIMIT 1 BY col, ...`.
     * ES|QL's own DEDUP command takes no columns and is a 9.6 preview, so this
     * compiles to LIMIT BY (preview in 9.4 and 9.5); sort() first to choose the survivor.
     *
     * @param  string|list<string>  ...$columns
     */
    public function dedup(string|array ...$columns): static
    {
        $columns = $this->columns($columns);

        if ($columns === []) {
            throw new InvalidArgumentException('dedup() needs at least one column.');
        }

        return $this->push(['type' => 'limit', 'count' => 1, 'by' => $columns]);
    }

    /**
     * `LOOKUP JOIN authors ON author_id` (several columns: `on: ['a', 'b']`).
     *
     * @param  string|list<string>  $on
     */
    public function lookupJoin(string $index, string|array $on): static
    {
        if (str_contains($index, '*') || str_contains($index, ',')) {
            throw new InvalidArgumentException(sprintf('A LOOKUP JOIN needs one concrete index, [%s] given.', $index));
        }

        $columns = $this->columns([$on]);

        if ($columns === []) {
            throw new InvalidArgumentException('lookupJoin() needs at least one join column.');
        }

        return $this->push(['type' => 'lookup_join', 'index' => Grammar::index($index), 'on' => $columns]);
    }

    /**
     * Run 2 to 8 branches over the same input (`FORK (...) (...)`), each
     * built in a closure; rows carry the branch name in `_fork`. Combine
     * them with fuse().
     *
     * @param  Closure(self): mixed  ...$branches
     */
    public function fork(Closure ...$branches): static
    {
        if (count($branches) < 2 || count($branches) > 8) {
            throw new InvalidArgumentException('An ES|QL FORK takes 2 to 8 branches.');
        }

        $built = [];

        foreach ($branches as $branch) {
            $builder = new self($this->client);
            $branch($builder);

            if ($builder->from !== [] || $builder->metadata !== [] || $builder->commands === []) {
                throw new InvalidArgumentException('A FORK branch takes commands only, no from() or metadata, and at least one command.');
            }

            $built[] = $builder;
        }

        return $this->push(['type' => 'fork', 'branches' => $built]);
    }

    /**
     * Merge FORK branches into one ranking: `FUSE RRF` (default) or `FUSE LINEAR`.
     * Needs `_id`, `_index` and `_score` metadata (or keyBy/scoreBy) and a LIMIT in each branch.
     *
     * @param  string  $method  rrf or linear
     * @param  string|list<string>|null  $keyBy
     * @param  string|null  $normalizer  none or minmax, LINEAR only
     * @param  array<array-key, mixed>  $weights  branch name (`fork1`) => weight
     */
    public function fuse(
        string $method = 'rrf',
        ?string $scoreBy = null,
        ?string $groupBy = null,
        string|array|null $keyBy = null,
        ?int $rankConstant = null,
        ?string $normalizer = null,
        array $weights = [],
    ): static {
        $method = strtoupper($method);

        if (! in_array($method, ['RRF', 'LINEAR'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported FUSE method [%s]: use rrf or linear.', $method));
        }

        if ($rankConstant !== null && ($method !== 'RRF' || $rankConstant < 1)) {
            throw new InvalidArgumentException('rankConstant is a positive integer, for RRF only.');
        }

        if ($normalizer !== null && ($method !== 'LINEAR' || ! in_array($normalizer, ['none', 'minmax'], true))) {
            throw new InvalidArgumentException('normalizer is none or minmax, for LINEAR only.');
        }

        $normalizedWeights = [];

        foreach ($weights as $branch => $weight) {
            if (preg_match('/^[A-Za-z0-9_]+$/D', (string) $branch) !== 1 || ! is_numeric($weight)) {
                throw new InvalidArgumentException(sprintf('Invalid FUSE weight for [%s].', $branch));
            }

            $normalizedWeights[] = [(string) $branch, (float) $weight];
        }

        return $this->push([
            'type' => 'fuse',
            'method' => $method,
            'scoreBy' => $scoreBy === null ? null : $this->column($scoreBy),
            'groupBy' => $groupBy === null ? null : $this->column($groupBy),
            'keyBy' => $this->columns([$keyBy ?? []]),
            'rankConstant' => $rankConstant,
            'normalizer' => $normalizer,
            'weights' => $normalizedWeights,
        ]);
    }

    /**
     * Append a raw pipe command. Its `?name` or `?` placeholders take
     * $bindings, which are sent as params like every other value.
     *
     * @param  array<array-key, mixed>  $bindings
     */
    public function raw(string $segment, array $bindings = []): static
    {
        $segment = ltrim($segment, " \t\n\r|");

        if (trim($segment) === '') {
            throw new InvalidArgumentException('A raw ES|QL segment cannot be empty.');
        }

        return $this->push(['type' => 'raw', 'segment' => $segment, 'bindings' => $bindings]);
    }

    /**
     * The query with `?p0`-style placeholders, like toSql().
     */
    public function toEsql(): string
    {
        return new Grammar()->compile($this)[0];
    }

    /**
     * The named params, `['p0' => 'live', ...]`.
     *
     * @return array<string, mixed>
     */
    public function getBindings(): array
    {
        return new Grammar()->compile($this)[1];
    }

    /**
     * Run the query and return the raw result.
     */
    public function result(): EsqlResult
    {
        [$query, $bindings] = new Grammar()->compile($this);

        return $this->client->esql()->query($query, $bindings, $this->options);
    }

    /**
     * The rows as associative arrays, or models when bound to one and the rows carry `_id`.
     *
     * @return Collection<int, mixed>
     */
    public function get(): Collection
    {
        return $this->hydrate($this->result());
    }

    /**
     * @return Future<Collection<int, mixed>>
     */
    public function getAsync(): Future
    {
        return async($this->get(...));
    }

    /**
     * The first row (or model), with `LIMIT 1` appended.
     *
     * @return array<string, mixed>|Model|null
     */
    public function first(): array|Model|null
    {
        $first = (clone $this)->limit(1)->get()->first();

        return is_array($first) || $first instanceof Model ? $first : null;
    }

    /**
     * One column's values.
     *
     * @return Collection<int, mixed>
     */
    public function pluck(string $column): Collection
    {
        return $this->result()->pluck($column);
    }

    /**
     * The row count, through `STATS count = COUNT(*)`.
     */
    public function count(): int
    {
        $row = (clone $this)->stats(['count' => 'COUNT(*)'])->result()->first();

        return (int) ($row['count'] ?? 0);
    }

    /**
     * Submit the query as async ES|QL; poll the handle with wait().
     *
     * @param  array<string, mixed>  $options  wait_for_completion_timeout, keep_alive, keep_on_completion, ...
     */
    public function async(array $options = []): EsqlAsyncQuery
    {
        [$query, $bindings] = new Grammar()->compile($this);

        return $this->client->esql()->submit($query, $bindings, [...$this->options, ...$options]);
    }

    public function getModel(): ?Model
    {
        return $this->model;
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function addWhere(array $where, string $boolean): static
    {
        $boolean = strtolower($boolean);

        if (! in_array($boolean, ['and', 'or'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported ES|QL boolean [%s].', $boolean));
        }

        $where['boolean'] = $boolean;
        $last = array_key_last($this->commands);

        if ($last !== null && $this->commands[$last]['type'] === 'where') {
            $this->commands[$last]['wheres'][] = $where;

            return $this;
        }

        return $this->push(['type' => 'where', 'wheres' => [$where]]);
    }

    private function whereNested(Closure $callback, string $boolean): static
    {
        $nested = new self($this->client);
        $callback($nested);

        if ($nested->commands === []) {
            return $this;
        }

        if (count($nested->commands) !== 1 || $nested->commands[0]['type'] !== 'where' || $nested->from !== []) {
            throw new InvalidArgumentException('A nested where group may only add where clauses.');
        }

        return $this->addWhere(['type' => 'nested', 'wheres' => $nested->commands[0]['wheres']], $boolean);
    }

    /**
     * @param  array<string, mixed>  $command
     */
    private function push(array $command): static
    {
        $this->commands[] = $command;

        return $this;
    }

    private function column(string $column): string
    {
        Grammar::column($column);

        return $column;
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @return list<string>
     */
    private function columns(array $columns, bool $wildcard = false): array
    {
        $flat = [];

        array_walk_recursive($columns, static function (mixed $column) use (&$flat, $wildcard): void {
            if (! is_string($column)) {
                throw new InvalidArgumentException('ES|QL column names must be strings.');
            }

            Grammar::column($column, $wildcard);
            $flat[] = $column;
        });

        return $flat;
    }

    /**
     * @param  string|array<array-key, string>  $expressions
     * @return list<array{alias: string|null, expression: string}>
     */
    private static function fields(string|array $expressions): array
    {
        $fields = [];

        foreach ((array) $expressions as $alias => $expression) {
            if (is_string($alias)) {
                Grammar::column($alias);
            }

            $fields[] = ['alias' => is_string($alias) ? $alias : null, 'expression' => Grammar::expression($expression)];
        }

        if ($fields === []) {
            throw new InvalidArgumentException('An ES|QL command needs at least one expression.');
        }

        return $fields;
    }

    /**
     * Models when bound to one and the rows carry `_id` (rows shaped like the
     * DSL Processor's: `id` from `_id`, `_index` and `_score` under `_meta`),
     * else the plain rows.
     *
     * @return Collection<int, mixed>
     */
    private function hydrate(EsqlResult $result): Collection
    {
        if ($this->model === null || ! array_key_exists('_id', $result->columns())) {
            return $result->rows();
        }

        $rows = $result->rows()->map(static function (array $row): array {
            $meta = ['_index' => $row['_index'] ?? null, '_score' => $row['_score'] ?? null];
            unset($row['_index'], $row['_score']);
            $row['id'] ??= $row['_id'];
            $row['_meta'] = $meta;

            return $row;
        })->all();

        return $this->model->newModelQuery()->hydrate($rows);
    }
}
