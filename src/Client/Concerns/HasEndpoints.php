<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Concerns;

use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\Endpoint;
use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Namespaces\AsyncSearch;
use Fledge\Elasticsearch\Client\Namespaces\Cluster;
use Fledge\Elasticsearch\Client\Namespaces\Enrich;
use Fledge\Elasticsearch\Client\Namespaces\Esql;
use Fledge\Elasticsearch\Client\Namespaces\Ilm;
use Fledge\Elasticsearch\Client\Namespaces\Indices;
use Fledge\Elasticsearch\Client\Namespaces\Inference;
use Fledge\Elasticsearch\Client\Namespaces\Ingest;
use Fledge\Elasticsearch\Client\Namespaces\Tasks;
use Fledge\Elasticsearch\Client\PendingTask;
use Fledge\Elasticsearch\Client\Reindex;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Transport\Ndjson;

use function Fledge\Async\async;

/**
 * The document, multi-document and search-context endpoints of the Client,
 * each with an `*Async()` twin, and the namespace accessors. Follows the
 * pattern documented on Client::search().
 */
trait HasEndpoints
{
    public function indices(): Indices
    {
        return new Indices($this);
    }

    public function tasks(): Tasks
    {
        return new Tasks($this);
    }

    public function ingest(): Ingest
    {
        return new Ingest($this);
    }

    public function enrich(): Enrich
    {
        return new Enrich($this);
    }

    public function cluster(): Cluster
    {
        return new Cluster($this);
    }

    public function ilm(): Ilm
    {
        return new Ilm($this);
    }

    public function esql(): Esql
    {
        return new Esql($this);
    }

    public function inference(): Inference
    {
        return new Inference($this);
    }

    public function asyncSearch(): AsyncSearch
    {
        return new AsyncSearch($this);
    }

    /**
     * Reindex (`POST /_reindex`), the elasticsearch-php call shape; see reindexTask() for a polled background task.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when body is missing
     */
    public function reindex(array $params): Response
    {
        Endpoint::required($params, 'body');

        return $this->request(
            HttpMethod::Post,
            Endpoint::path('_reindex'),
            Endpoint::query($params, [
                'refresh', 'timeout', 'wait_for_active_shards', 'wait_for_completion', 'requests_per_second',
                'scroll', 'slices', 'max_docs', 'require_alias',
            ]),
            $params['body'],
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function reindexAsync(array $params): Future
    {
        return async($this->reindex(...), $params);
    }

    /**
     * Reindex `$from` into `$to` as a background task (`POST /_reindex?wait_for_completion=false`);
     * `->wait()` on the returned task polls it to completion.
     *
     * @param  array<string, mixed>  $body  extra reindex body keys (script, conflicts, max_docs, ...)
     * @param  array<string, mixed>  $params  query params (refresh, requests_per_second, slices, ...)
     */
    public function reindexTask(string $from, string $to, array $body = [], array $params = []): PendingTask
    {
        return (new Reindex($this))->start($from, $to, $body, $params);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $params
     * @return Future<PendingTask>
     */
    public function reindexTaskAsync(string $from, string $to, array $body = [], array $params = []): Future
    {
        return async(fn () => $this->reindexTask($from, $to, $body, $params));
    }

    /**
     * Multi search (`POST /{index}/_msearch`), the body streamed as NDJSON (header and search lines).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when body is missing
     */
    public function msearch(array $params): Response
    {
        Endpoint::required($params, 'body');

        return $this->request(
            HttpMethod::Post,
            Endpoint::path($params['index'] ?? null, '_msearch'),
            Endpoint::query($params, [
                'search_type', 'max_concurrent_searches', 'typed_keys', 'pre_filter_shard_size',
                'max_concurrent_shard_requests', 'rest_total_hits_as_int', 'ccs_minimize_roundtrips',
                'ignore_unavailable', 'ignore_throttled', 'allow_no_indices', 'expand_wildcards', 'routing',
                'include_named_queries_score',
            ]),
            Ndjson::from($params['body']),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function msearchAsync(array $params): Future
    {
        return async($this->msearch(...), $params);
    }

    /**
     * Count documents (`GET|POST /{index}/_count`).
     *
     * @param  array<string, mixed>  $params
     */
    public function count(array $params = []): Response
    {
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::forBody($body),
            Endpoint::path($params['index'] ?? null, '_count'),
            Endpoint::query($params, [
                'ignore_unavailable', 'ignore_throttled', 'allow_no_indices', 'expand_wildcards', 'min_score',
                'preference', 'routing', 'q', 'analyzer', 'analyze_wildcard', 'default_operator', 'df', 'lenient',
                'terminate_after',
            ]),
            $body,
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function countAsync(array $params = []): Future
    {
        return async($this->count(...), $params);
    }

    /**
     * Get a document (`GET /{index}/_doc/{id}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, id is missing
     */
    public function get(array $params): Response
    {
        Endpoint::required($params, 'index', 'id');

        return $this->request(
            HttpMethod::Get,
            Endpoint::path($params['index'], '_doc', $params['id']),
            Endpoint::query($params, [
                'force_synthetic_source', 'stored_fields', 'preference', 'realtime', 'refresh', 'routing',
                '_source', '_source_excludes', '_source_includes', 'version', 'version_type',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getAsync(array $params): Future
    {
        return async($this->get(...), $params);
    }

    /**
     * Get several documents (`POST /{index}/_mget`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when body is missing
     */
    public function mget(array $params): Response
    {
        Endpoint::required($params, 'body');
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::forBody($body),
            Endpoint::path($params['index'] ?? null, '_mget'),
            Endpoint::query($params, [
                'force_synthetic_source', 'stored_fields', 'preference', 'realtime', 'refresh', 'routing',
                '_source', '_source_excludes', '_source_includes',
            ]),
            $body,
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function mgetAsync(array $params): Future
    {
        return async($this->mget(...), $params);
    }

    /**
     * Index a document (`PUT /{index}/_doc/{id}`, or POST without an id).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, body is missing
     */
    public function index(array $params): Response
    {
        Endpoint::required($params, 'index', 'body');
        $body = $params['body'] ?? null;

        return $this->request(
            isset($params['id']) ? HttpMethod::Put : HttpMethod::Post,
            Endpoint::path($params['index'], '_doc', $params['id'] ?? null),
            Endpoint::query($params, [
                'wait_for_active_shards', 'op_type', 'refresh', 'routing', 'timeout', 'version', 'version_type',
                'if_seq_no', 'if_primary_term', 'pipeline', 'require_alias', 'require_data_stream',
                'include_source_on_error',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function indexAsync(array $params): Future
    {
        return async($this->index(...), $params);
    }

    /**
     * Create a document, failing on a conflict (`PUT /{index}/_create/{id}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, id, body is missing
     */
    public function create(array $params): Response
    {
        Endpoint::required($params, 'index', 'id', 'body');
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::Put,
            Endpoint::path($params['index'], '_create', $params['id']),
            Endpoint::query($params, [
                'wait_for_active_shards', 'refresh', 'routing', 'timeout', 'version', 'version_type', 'pipeline',
                'include_source_on_error', 'require_alias', 'require_data_stream',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function createAsync(array $params): Future
    {
        return async($this->create(...), $params);
    }

    /**
     * Update a document (`POST /{index}/_update/{id}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, id, body is missing
     */
    public function update(array $params): Response
    {
        Endpoint::required($params, 'index', 'id', 'body');
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::Post,
            Endpoint::path($params['index'], '_update', $params['id']),
            Endpoint::query($params, [
                'wait_for_active_shards', '_source', '_source_excludes', '_source_includes', 'lang', 'refresh',
                'retry_on_conflict', 'routing', 'timeout', 'if_seq_no', 'if_primary_term', 'require_alias',
                'include_source_on_error',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function updateAsync(array $params): Future
    {
        return async($this->update(...), $params);
    }

    /**
     * Delete a document (`DELETE /{index}/_doc/{id}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, id is missing
     */
    public function delete(array $params): Response
    {
        Endpoint::required($params, 'index', 'id');

        return $this->request(
            HttpMethod::Delete,
            Endpoint::path($params['index'], '_doc', $params['id']),
            Endpoint::query($params, [
                'wait_for_active_shards', 'refresh', 'routing', 'timeout', 'if_seq_no', 'if_primary_term',
                'version', 'version_type',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function deleteAsync(array $params): Future
    {
        return async($this->delete(...), $params);
    }

    /**
     * Delete by query (`POST /{index}/_delete_by_query`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, body is missing
     */
    public function deleteByQuery(array $params): Response
    {
        Endpoint::required($params, 'index', 'body');
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::Post,
            Endpoint::path($params['index'], '_delete_by_query'),
            Endpoint::query($params, [
                'analyzer', 'analyze_wildcard', 'default_operator', 'df', 'from', 'ignore_unavailable',
                'allow_no_indices', 'conflicts', 'expand_wildcards', 'lenient', 'preference', 'q', 'routing',
                'scroll', 'search_type', 'search_timeout', 'max_docs', 'sort', 'terminate_after', 'stats',
                'version', 'request_cache', 'refresh', 'timeout', 'wait_for_active_shards', 'scroll_size',
                'wait_for_completion', 'requests_per_second', 'slices',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function deleteByQueryAsync(array $params): Future
    {
        return async($this->deleteByQuery(...), $params);
    }

    /**
     * Update by query (`POST /{index}/_update_by_query`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index is missing
     */
    public function updateByQuery(array $params): Response
    {
        Endpoint::required($params, 'index');
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::Post,
            Endpoint::path($params['index'], '_update_by_query'),
            Endpoint::query($params, [
                'analyzer', 'analyze_wildcard', 'default_operator', 'df', 'from', 'ignore_unavailable',
                'allow_no_indices', 'conflicts', 'expand_wildcards', 'lenient', 'pipeline', 'preference', 'q',
                'routing', 'scroll', 'search_type', 'search_timeout', 'max_docs', 'sort', 'terminate_after',
                'stats', 'version', 'version_type', 'request_cache', 'refresh', 'timeout', 'wait_for_active_shards',
                'scroll_size', 'wait_for_completion', 'requests_per_second', 'slices',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function updateByQueryAsync(array $params): Future
    {
        return async($this->updateByQuery(...), $params);
    }

    /**
     * Continue a scroll (`POST /_search/scroll`); `scroll_id` in the params or the body.
     *
     * @param  array<string, mixed>  $params
     */
    public function scroll(array $params = []): Response
    {
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::forBody($body),
            Endpoint::path('_search', 'scroll', $params['scroll_id'] ?? null),
            Endpoint::query($params, [
                'scroll', 'rest_total_hits_as_int',
            ]),
            $body,
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function scrollAsync(array $params = []): Future
    {
        return async($this->scroll(...), $params);
    }

    /**
     * Clear scroll contexts (`DELETE /_search/scroll`).
     *
     * @param  array<string, mixed>  $params
     */
    public function clearScroll(array $params = []): Response
    {
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::Delete,
            Endpoint::path('_search', 'scroll', $params['scroll_id'] ?? null),
            Endpoint::query($params, []),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function clearScrollAsync(array $params = []): Future
    {
        return async($this->clearScroll(...), $params);
    }

    /**
     * Open a point in time (`POST /{index}/_pit`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, keep_alive is missing
     */
    public function openPointInTime(array $params): Response
    {
        Endpoint::required($params, 'index', 'keep_alive');
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::Post,
            Endpoint::path($params['index'], '_pit'),
            Endpoint::query($params, [
                'preference', 'routing', 'ignore_unavailable', 'expand_wildcards', 'keep_alive',
                'allow_partial_search_results', 'max_concurrent_shard_requests',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function openPointInTimeAsync(array $params): Future
    {
        return async($this->openPointInTime(...), $params);
    }

    /**
     * Close a point in time (`DELETE /_pit`, body `{"id": ...}`).
     *
     * @param  array<string, mixed>  $params
     */
    public function closePointInTime(array $params = []): Response
    {
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::Delete,
            Endpoint::path('_pit'),
            Endpoint::query($params, []),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function closePointInTimeAsync(array $params = []): Future
    {
        return async($this->closePointInTime(...), $params);
    }

    /**
     * Field capabilities (`GET|POST /{index}/_field_caps`).
     *
     * @param  array<string, mixed>  $params
     */
    public function fieldCaps(array $params = []): Response
    {
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::forBody($body),
            Endpoint::path($params['index'] ?? null, '_field_caps'),
            Endpoint::query($params, [
                'fields', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards', 'include_unmapped',
                'filters', 'types', 'include_empty_fields',
            ]),
            $body,
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function fieldCapsAsync(array $params = []): Future
    {
        return async($this->fieldCaps(...), $params);
    }

    /**
     * Whether a document exists (`HEAD /{index}/_doc/{id}`); read with `asBool()`, never throws.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, id is missing
     */
    public function exists(array $params): Response
    {
        Endpoint::required($params, 'index', 'id');

        return $this->request(
            HttpMethod::Head,
            Endpoint::path($params['index'], '_doc', $params['id']),
            Endpoint::query($params, [
                'stored_fields', 'preference', 'realtime', 'refresh', 'routing', '_source', '_source_excludes',
                '_source_includes', 'version', 'version_type',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function existsAsync(array $params): Future
    {
        return async($this->exists(...), $params);
    }
}
