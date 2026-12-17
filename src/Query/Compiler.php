<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Query;

use Fledge\Elasticsearch\Laravel\Connection;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Support\Str;

/**
 * Turns a Builder into client params: the where tree into bool DSL, orders
 * into `sort`, writes into `_bulk`, `_update_by_query` and `_delete_by_query`
 * bodies.
 *
 * Port of pdphilip/elasticsearch 5.7.1 (Grammar, CompilesWheres,
 * CompilesOrders, QueryCompiler; MIT, Peter David Philip). The bool layout
 * matches it clause for clause, so fixtures written against pdphilip hold:
 * AND clauses collect in `must` (negations in `must_not`), each OR closes the
 * running bool into a `should` entry, and a lone positive clause is returned
 * without a bool around it.
 *
 * Exact-match clauses and sorts resolve text fields to their keyword
 * subfield from the index mapping, as pdphilip does, unless the connection
 * sets `options.bypass_map_validation`; Builder::withFieldMap() overrides a
 * field either way (pdphilip's `mapping_map` option).
 */
final class Compiler extends Grammar
{
    private const array RANGE_OPERATORS = ['>' => 'gt', '>=' => 'gte', '<' => 'lt', '<=' => 'lte'];

    private const array SORT_OPTIONS = ['missing', 'mode', 'nested', 'unmapped_type'];

    /**
     * Params for Client::search().
     *
     * @return array<string, mixed>
     */
    public function searchParams(Builder $query): array
    {
        $params = ['index' => $query->getFrom()];
        $body = [];

        if (($clause = $this->queryClause($query, $query->wheres)) !== []) {
            $body['query'] = $clause;
        }

        if ($query->orders) {
            $body['sort'] = $this->sort($query);
        }

        if ($query->offset) {
            $body['from'] = $query->offset;
        }

        $body['size'] = $query->resolvedSize();

        foreach ($query->bodyParameters as $name => $value) {
            $body[$name] = $value;
        }

        if ($query->pitId !== null) {
            unset($params['index']);
            $body['pit'] = ['id' => $query->pitId, 'keep_alive' => $query->keepAlive];
            $body['sort'] = [...$body['sort'] ?? [], ['_shard_doc' => ['order' => 'asc']]];
        }

        if ($query->searchAfter !== null) {
            $body['search_after'] = $query->searchAfter;
        }

        $params['body'] = $body;

        if (is_array($query->columns) && $query->columns !== ['*']) {
            $params['_source'] = array_values(array_map(fn (mixed $column): string => $this->column($query, $column), $query->columns));
        }

        return $params;
    }

    /**
     * Params for Client::count().
     *
     * @return array{index: string, body: array{query: array<string, mixed>}}
     */
    public function countParams(Builder $query): array
    {
        return ['index' => $query->getFrom(), 'body' => ['query' => $this->queryOrMatchAll($query)]];
    }

    /**
     * Params for Connection::insert(): one `index` action per document, with
     * `_id` taken from `_id` or `id` (and dropped from the source), `_routing`
     * and `_op_type` lifted into the action, and the builder's refresh.
     *
     * @param  list<array<string, mixed>>  $documents
     * @return array{body: list<array<string, mixed>>, refresh: bool|string}
     */
    public function bulkParams(Builder $query, array $documents): array
    {
        $lines = [];

        foreach ($documents as $document) {
            $id = $document['_id'] ?? $document['id'] ?? null;
            $action = ['_index' => $query->getFrom()];

            if (isset($document['_routing'])) {
                $action['routing'] = $document['_routing'];
            }

            if (! empty($document['_op_type'])) {
                $action['op_type'] = $document['_op_type'];
            } elseif ($query->opType !== null) {
                $action['op_type'] = $query->opType;
            }

            if ($id !== null) {
                $action['_id'] = $id;
            }

            unset($document['_id'], $document['_routing'], $document['_op_type']);

            if (! $query->storeIds) {
                unset($document['id']);
            }

            $lines[] = ['index' => $action];
            $lines[] = array_map(self::value(...), $document);
        }

        return ['body' => $lines, 'refresh' => $query->refresh];
    }

    /**
     * Params for Client::updateByQuery(): a painless script that assigns each
     * value (`ctx._source.a = params.a;`, dots in the param name as `_`).
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    public function updateByQueryParams(Builder $query, array $values): array
    {
        $scripts = [];
        $params = [];

        foreach ($values as $column => $value) {
            $column = $this->column($query, $column);
            $param = str_replace('.', '_', $column);
            $params[$param] = self::value($value);
            $scripts[] = 'ctx._source.'.$column.' = params.'.$param.';';
        }

        $body = ['query' => $this->queryOrMatchAll($query), 'conflicts' => 'proceed'];

        if ($query->limit !== null) {
            $body['max_docs'] = $query->limit;
        }

        if ($scripts !== []) {
            $body['script'] = ['source' => implode(' ', $scripts), 'params' => $params];
        }

        return ['index' => $query->getFrom(), 'body' => $body, 'refresh' => self::boolRefresh($query)];
    }

    /**
     * Params for Client::deleteByQuery().
     *
     * @return array<string, mixed>
     */
    public function deleteByQueryParams(Builder $query): array
    {
        $body = ['query' => $this->queryOrMatchAll($query)];

        if ($query->limit !== null) {
            $body['max_docs'] = $query->limit;
        }

        return ['index' => $query->getFrom(), 'body' => $body, 'refresh' => self::boolRefresh($query), 'conflicts' => $query->conflicts];
    }

    /**
     * The where tree as one query clause, or [] without wheres.
     *
     * @param  array<int, array<string, mixed>>  $wheres
     * @return array<string, mixed>
     */
    public function queryClause(BaseBuilder $query, array $wheres): array
    {
        if ($wheres === []) {
            return [];
        }

        return $wheres
            |> (fn (array $wheres): array => array_values(array_map(fn (array $where): array => $this->clause($query, $where), $wheres)))
            |> self::assemble(...);
    }

    /**
     * @return array<string, mixed>
     */
    private function queryOrMatchAll(Builder $query): array
    {
        return $this->queryClause($query, $query->wheres) ?: ['match_all' => new \stdClass];
    }

    /**
     * Fold [clause, or, not] triples into pdphilip's bool layout.
     *
     * @param  list<array{0: array<string, mixed>, 1: bool, 2: bool}>  $clauses
     * @return array<string, mixed>
     */
    private static function assemble(array $clauses): array
    {
        $should = [];
        $bool = [];
        $count = 0;
        $last = [];

        foreach ($clauses as [$clause, $or, $not]) {
            if ($or && $bool !== []) {
                $should[] = ['bool' => $bool];
                $bool = [];
            }

            if ($not) {
                $bool['must_not'][] = $clause;
                $count += 2;
            } else {
                $bool['must'][] = $clause;
                $count++;
                $last = $clause;
            }
        }

        return match (true) {
            $should !== [] => ['bool' => ['should' => [...$should, ['bool' => $bool]]]],
            $count === 1 => $last,
            default => ['bool' => $bool],
        };
    }

    /**
     * One where as [clause, or, not].
     *
     * @param  array<string, mixed>  $where
     * @return array{0: array<string, mixed>, 1: bool, 2: bool}
     */
    private function clause(BaseBuilder $query, array $where): array
    {
        $boolean = (string) $where['boolean'];
        $or = str_starts_with($boolean, 'or');
        $not = str_ends_with($boolean, 'not') || ! empty($where['not']);
        $type = strtolower((string) $where['type']);

        if (isset($where['column'])) {
            $where['column'] = $this->column($query, $where['column']);
        }

        if ($type === 'basic') {
            [$where['operator'], $negated] = self::negation(strtolower((string) $where['operator']), $where['value']);
            $not = $not !== $negated;
        }

        $clause = match ($type) {
            'basic' => $this->basic($query, $where),
            'in', 'notin' => ['terms' => [$this->indexable($query, $where['column']) => array_values(array_map(self::value(...), $where['values']))]],
            'null', 'notnull' => ['exists' => ['field' => $where['column']]],
            'between' => $this->between($where),
            'prefix' => ['prefix' => [$this->indexable($query, $where['column']) => ['value' => $where['value'], ...$where['options']]]],
            'nested' => $this->queryClause($where['query'], $where['query']->wheres),
            'raw' => is_array($where['sql']) ? $where['sql'] : (array) json_decode((string) $where['sql'], true, 512, JSON_THROW_ON_ERROR),
            default => throw new \InvalidArgumentException("Unsupported where type: {$where['type']}"),
        };

        if ($type === 'notin' || $type === 'null') {
            $not = ! $not;
        }

        return [$clause, $or, $not];
    }

    /**
     * @param  array<string, mixed>  $where
     * @return array<string, mixed>
     */
    private function basic(BaseBuilder $query, array $where): array
    {
        $value = self::value($where['value']);
        $operator = $where['operator'];

        if ($value === null || $operator === 'exists') {
            return ['exists' => ['field' => $where['column']]];
        }

        $field = $this->indexable($query, $where['column']);

        if ($operator === 'like') {
            $pattern = str_replace('%', '*', (string) $value);

            return ['wildcard' => [$field => ['value' => str_contains($pattern, '*') ? $pattern : '*'.$pattern.'*']]];
        }

        if (isset(self::RANGE_OPERATORS[$operator])) {
            return ['range' => [$field => [self::RANGE_OPERATORS[$operator] => $value]]];
        }

        return ['term' => [$field => ['value' => $value]]];
    }

    /**
     * @param  array<string, mixed>  $where
     * @return array<string, mixed>
     */
    private function between(array $where): array
    {
        $values = array_values(is_array($where['values']) ? $where['values'] : [$where['values']]);

        return ['range' => [$where['column'] => ['gte' => self::value($values[0] ?? null), 'lte' => self::value($values[1] ?? null)]]];
    }

    /**
     * @return list<array<string, array<string, mixed>>>
     */
    private function sort(Builder $query): array
    {
        $sort = [];

        foreach ($query->orders ?? [] as $order) {
            if (! isset($order['column'])) {
                throw new \InvalidArgumentException('Raw orders are not supported; use rawSearch().');
            }

            $options = array_intersect_key($order['options'] ?? [], array_flip(self::SORT_OPTIONS));
            $sort[] = [$this->indexable($query, $this->column($query, $order['column'])) => [...$options, 'order' => $order['direction']]];
        }

        return $sort;
    }

    /**
     * pdphilip's negation operators: `!=`, `<>` and `not like` (with a value)
     * and `=` with null flip the clause into must_not.
     *
     * @return array{0: string, 1: bool}
     */
    private static function negation(string $operator, mixed $value): array
    {
        return match (true) {
            $operator === 'not like' && $value !== null => ['like', true],
            $operator === '<>' && $value !== null => ['<>', true],
            $operator === '!=' && $value !== null => ['=', true],
            $operator === '=' && $value === null => ['=', true],
            $operator === 'exists' && ! $value => ['exists', true],
            default => [$operator, false],
        };
    }

    /**
     * A column without the `{from}.` qualifier, with `id` as `_id`.
     */
    private function column(BaseBuilder $query, mixed $column): string
    {
        $column = (string) (is_string($column) || is_int($column) ? $column : $this->getValue($column));

        if (is_string($query->from) && str_starts_with($column, $query->from.'.')) {
            $column = Str::after($column, $query->from.'.');
        }

        return $column === 'id' ? '_id' : $column;
    }

    /**
     * The field to query for term-level clauses (term, terms, wildcard,
     * range, prefix) and sorts, as pdphilip's getIndexableField(): `_id`,
     * `_count` and `_score` as they are, then Builder::withFieldMap(), then,
     * unless the connection bypasses map validation, the first field in the
     * sorted index mapping that starts with $field and is not text or binary
     * (a text field resolves to its `.keyword` subfield).
     *
     * @throws \InvalidArgumentException when the mapping has no such field
     */
    private function indexable(BaseBuilder $query, string $field): string
    {
        if (in_array($field, ['_id', '_count', '_score'], true) || ! $query instanceof Builder) {
            return $field;
        }

        if (isset($query->fieldMap[$field])) {
            return $query->fieldMap[$field];
        }

        $connection = $query->getConnection();

        if (! $connection instanceof Connection || $connection->bypassMapValidation) {
            return $field;
        }

        $mapping = $connection->fieldMapping($query->getFrom());

        if ($mapping === null) {
            return $field;
        }

        foreach ($mapping as $name => $type) {
            if (str_starts_with($name, $field) && ! in_array($type, ['text', 'binary'], true)) {
                return $name;
            }
        }

        throw new \InvalidArgumentException("{$field} does not have a keyword field.");
    }

    private static function boolRefresh(Builder $query): bool
    {
        return $query->refresh !== false;
    }

    /**
     * Values as Elasticsearch takes them: dates in ISO 8601 (`c`), enums by value.
     */
    public static function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('c'),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            is_array($value) => array_map(self::value(...), $value),
            default => $value,
        };
    }
}
