<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Query;

use Fledge\Elasticsearch\Client\Response;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Processors\Processor as BaseProcessor;

/**
 * Turns search responses into rows, the way pdphilip/elasticsearch 5.7.1
 * does (Processor::documentFromResult, MIT, Peter David Philip): the
 * `_source` fields, `_id`, and a `_meta` array with `_index`, `_score`,
 * `sort` and `highlight`. Rows also carry `id` (the source's own `id`, else
 * `_id`), which pdphilip's model computed in getIdAttribute().
 */
final class Processor extends BaseProcessor
{
    /**
     * @param  Response|array<string, mixed>  $results
     * @return list<array<string, mixed>>
     */
    #[\Override]
    public function processSelect(BaseBuilder $query, $results): array
    {
        return self::rows($results);
    }

    /**
     * @param  Response|array<string, mixed>  $response
     * @return list<array<string, mixed>>
     */
    public static function rows(Response|array $response): array
    {
        $response = $response instanceof Response ? $response->asArray() : $response;
        $hits = $response['hits']['hits'] ?? [];

        return is_array($hits) ? array_values(array_map(self::row(...), array_filter($hits, is_array(...)))) : [];
    }

    /**
     * @param  array<string, mixed>  $hit
     * @return array<string, mixed>
     */
    public static function row(array $hit): array
    {
        $row = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
        $row['_id'] = $hit['_id'] ?? null;
        $row['id'] ??= $row['_id'];

        $meta = ['_index' => $hit['_index'] ?? null, '_score' => $hit['_score'] ?? null];

        if (isset($hit['sort'])) {
            $meta['sort'] = $hit['sort'];
        }

        if (! empty($hit['highlight'])) {
            $meta['highlight'] = $hit['highlight'];
        }

        $row['_meta'] = $meta;

        return $row;
    }

    /**
     * hits.total as an int, from either the object or the legacy int form.
     *
     * @param  Response|array<string, mixed>  $response
     */
    public static function total(Response|array $response): int
    {
        $response = $response instanceof Response ? $response->asArray() : $response;
        $total = $response['hits']['total'] ?? 0;

        return (int) (is_array($total) ? $total['value'] ?? 0 : $total);
    }

    /**
     * The `sort` values of the last hit, for search_after.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<mixed>|null
     */
    public static function afterKey(array $rows): ?array
    {
        $last = $rows === [] ? null : $rows[array_key_last($rows)];
        $sort = $last['_meta']['sort'] ?? null;

        return is_array($sort) ? array_values($sort) : null;
    }
}
