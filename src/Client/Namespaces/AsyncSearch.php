<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Namespaces;

use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\AsyncSearchHandle;
use Fledge\Elasticsearch\Client\Endpoint;
use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;

use function Fledge\Async\async;

/**
 * The `async_search` endpoints; every endpoint has an `*Async()` twin.
 *
 * `submit()` returns an AsyncSearchHandle: `->wait()` polls until the search is done.
 */
final readonly class AsyncSearch extends Namespaced
{
    /**
     * Submit a search (`POST /{index}/_async_search`, all indices without one).
     *
     * @param  string|list<string>|null  $index
     * @param  array<string, mixed>  $body  The search body (`query`, `aggs`, ...).
     * @param  array<string, mixed>  $params  Query params such as `wait_for_completion_timeout`, `keep_alive`, `keep_on_completion`.
     */
    public function submit(string|array|null $index = null, array $body = [], array $params = []): AsyncSearchHandle
    {
        return new AsyncSearchHandle($this, $this->submitRaw($index, $body, $params));
    }

    /**
     * @param  string|list<string>|null  $index
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $params
     * @return Future<AsyncSearchHandle>
     */
    public function submitAsync(string|array|null $index = null, array $body = [], array $params = []): Future
    {
        return async($this->submit(...), $index, $body, $params);
    }

    /**
     * Get the current result of an async search (`GET /_async_search/{id}`).
     *
     * @param  array<string, mixed>  $params  `wait_for_completion_timeout`, `keep_alive`, `typed_keys`, `rest_total_hits_as_int`.
     *
     * @throws MissingParameterException when the id is empty
     */
    public function get(string $id, array $params = []): Response
    {
        Endpoint::required(['id' => $id === '' ? null : $id], 'id');

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_async_search', $id),
            Endpoint::query($params, [
                'wait_for_completion_timeout', 'keep_alive', 'typed_keys', 'rest_total_hits_as_int',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getAsync(string $id, array $params = []): Future
    {
        return async($this->get(...), $id, $params);
    }

    /**
     * Get the status of an async search without its results (`GET /_async_search/status/{id}`).
     *
     * @throws MissingParameterException when the id is empty
     */
    public function status(string $id): Response
    {
        Endpoint::required(['id' => $id === '' ? null : $id], 'id');

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_async_search', 'status', $id),
            readOnly: true,
        );
    }

    /**
     * @return Future<Response>
     */
    public function statusAsync(string $id): Future
    {
        return async($this->status(...), $id);
    }

    /**
     * Cancel a running async search and delete its result (`DELETE /_async_search/{id}`).
     *
     * @throws MissingParameterException when the id is empty
     */
    public function delete(string $id): Response
    {
        Endpoint::required(['id' => $id === '' ? null : $id], 'id');

        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path('_async_search', $id),
        );
    }

    /**
     * @return Future<Response>
     */
    public function deleteAsync(string $id): Future
    {
        return async($this->delete(...), $id);
    }

    /**
     * @param  string|list<string>|null  $index
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $params
     */
    private function submitRaw(string|array|null $index, array $body, array $params): Response
    {
        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path($index, '_async_search'),
            Endpoint::query($params, [
                'wait_for_completion_timeout', 'keep_alive', 'keep_on_completion',
                'ccs_minimize_roundtrips', 'analyzer', 'analyze_wildcard', 'batched_reduce_size',
                'default_operator', 'df', 'explain', 'ignore_throttled', 'ignore_unavailable',
                'allow_no_indices', 'expand_wildcards', 'lenient', 'max_concurrent_shard_requests',
                'preference', 'request_cache', 'routing', 'search_type', 'stats', 'stored_fields',
                'suggest_field', 'suggest_mode', 'suggest_size', 'suggest_text', 'terminate_after',
                'timeout', 'track_total_hits', 'track_scores', 'typed_keys', 'rest_total_hits_as_int',
                'version', 'seq_no_primary_term', 'q', 'size', 'from', 'sort', '_source',
                '_source_excludes', '_source_includes', 'allow_partial_search_results',
            ]),
            $body,
            readOnly: false,
        );
    }
}
