<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Namespaces;

use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\Endpoint;
use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;

use function Fledge\Async\async;

/**
 * The `indices` endpoints, with elasticsearch-php v9 param names; every endpoint has an `*Async()` twin.
 */
final readonly class Indices extends Namespaced
{
    /**
     * Create an index (`PUT /{index}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index is missing
     */
    public function create(array $params): Response
    {
        Endpoint::required($params, 'index');
        $body = $params['body'] ?? null;

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path($params['index']),
            Endpoint::query($params, [
                'wait_for_active_shards', 'timeout', 'master_timeout',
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
     * Delete indices (`DELETE /{index}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index is missing
     */
    public function delete(array $params): Response
    {
        Endpoint::required($params, 'index');

        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path($params['index']),
            Endpoint::query($params, [
                'timeout', 'master_timeout', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards',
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
     * Whether indices exist (`HEAD /{index}`); read with `asBool()`.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index is missing
     */
    public function exists(array $params): Response
    {
        Endpoint::required($params, 'index');

        return $this->client->request(
            HttpMethod::Head,
            Endpoint::path($params['index']),
            Endpoint::query($params, [
                'local', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards', 'flat_settings',
                'include_defaults',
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

    /**
     * Get indices (`GET /{index}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index is missing
     */
    public function get(array $params): Response
    {
        Endpoint::required($params, 'index');

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path($params['index']),
            Endpoint::query($params, [
                'local', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards', 'features', 'flat_settings',
                'include_defaults', 'master_timeout',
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
     * Refresh indices (`POST /{index}/_refresh`).
     *
     * @param  array<string, mixed>  $params
     */
    public function refresh(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path($params['index'] ?? null, '_refresh'),
            Endpoint::query($params, [
                'ignore_unavailable', 'allow_no_indices', 'expand_wildcards',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function refreshAsync(array $params = []): Future
    {
        return async($this->refresh(...), $params);
    }

    /**
     * Update mappings (`PUT /{index}/_mapping`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index, body is missing
     */
    public function putMapping(array $params): Response
    {
        Endpoint::required($params, 'index', 'body');
        $body = $params['body'] ?? null;

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path($params['index'], '_mapping'),
            Endpoint::query($params, [
                'timeout', 'master_timeout', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards',
                'write_index_only',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function putMappingAsync(array $params): Future
    {
        return async($this->putMapping(...), $params);
    }

    /**
     * Get mappings (`GET /{index}/_mapping`).
     *
     * @param  array<string, mixed>  $params
     */
    public function getMapping(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path($params['index'] ?? null, '_mapping'),
            Endpoint::query($params, [
                'ignore_unavailable', 'allow_no_indices', 'expand_wildcards', 'master_timeout', 'local',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getMappingAsync(array $params = []): Future
    {
        return async($this->getMapping(...), $params);
    }

    /**
     * Get field mappings (`GET /{index}/_mapping/field/{fields}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when fields is missing
     */
    public function getFieldMapping(array $params): Response
    {
        Endpoint::required($params, 'fields');

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path($params['index'] ?? null, '_mapping', 'field', $params['fields']),
            Endpoint::query($params, [
                'include_defaults', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards', 'local',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getFieldMappingAsync(array $params): Future
    {
        return async($this->getFieldMapping(...), $params);
    }

    /**
     * Update index settings (`PUT /{index}/_settings`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when body is missing
     */
    public function putSettings(array $params): Response
    {
        Endpoint::required($params, 'body');
        $body = $params['body'] ?? null;

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path($params['index'] ?? null, '_settings'),
            Endpoint::query($params, [
                'master_timeout', 'timeout', 'preserve_existing', 'reopen', 'ignore_unavailable',
                'allow_no_indices', 'expand_wildcards', 'flat_settings',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function putSettingsAsync(array $params): Future
    {
        return async($this->putSettings(...), $params);
    }

    /**
     * Get index settings (`GET /{index}/_settings/{name}`).
     *
     * @param  array<string, mixed>  $params
     */
    public function getSettings(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path($params['index'] ?? null, '_settings', $params['name'] ?? null),
            Endpoint::query($params, [
                'master_timeout', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards', 'flat_settings',
                'local', 'include_defaults',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getSettingsAsync(array $params = []): Future
    {
        return async($this->getSettings(...), $params);
    }

    /**
     * Get aliases (`GET /{index}/_alias/{name}`); a missing alias is a 404 ClientResponseException with a readable body.
     *
     * @param  array<string, mixed>  $params
     */
    public function getAlias(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path($params['index'] ?? null, '_alias', $params['name'] ?? null),
            Endpoint::query($params, [
                'ignore_unavailable', 'allow_no_indices', 'expand_wildcards', 'local',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getAliasAsync(array $params = []): Future
    {
        return async($this->getAlias(...), $params);
    }

    /**
     * Add and remove aliases atomically (`POST /_aliases`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when body is missing
     */
    public function updateAliases(array $params): Response
    {
        Endpoint::required($params, 'body');
        $body = $params['body'] ?? null;

        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path('_aliases'),
            Endpoint::query($params, [
                'timeout', 'master_timeout',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function updateAliasesAsync(array $params): Future
    {
        return async($this->updateAliases(...), $params);
    }

    /**
     * Force merge (`POST /{index}/_forcemerge`).
     *
     * @param  array<string, mixed>  $params
     */
    public function forcemerge(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path($params['index'] ?? null, '_forcemerge'),
            Endpoint::query($params, [
                'flush', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards', 'max_num_segments',
                'only_expunge_deletes', 'wait_for_completion',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function forcemergeAsync(array $params = []): Future
    {
        return async($this->forcemerge(...), $params);
    }

    /**
     * Create or update an index template (`PUT /_index_template/{name}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when name, body is missing
     */
    public function putIndexTemplate(array $params): Response
    {
        Endpoint::required($params, 'name', 'body');
        $body = $params['body'] ?? null;

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path('_index_template', $params['name']),
            Endpoint::query($params, [
                'create', 'cause', 'master_timeout',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function putIndexTemplateAsync(array $params): Future
    {
        return async($this->putIndexTemplate(...), $params);
    }

    /**
     * Get index templates (`GET /_index_template/{name}`).
     *
     * @param  array<string, mixed>  $params
     */
    public function getIndexTemplate(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_index_template', $params['name'] ?? null),
            Endpoint::query($params, [
                'flat_settings', 'master_timeout', 'local', 'include_defaults',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getIndexTemplateAsync(array $params = []): Future
    {
        return async($this->getIndexTemplate(...), $params);
    }

    /**
     * Delete an index template (`DELETE /_index_template/{name}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when name is missing
     */
    public function deleteIndexTemplate(array $params): Response
    {
        Endpoint::required($params, 'name');

        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path('_index_template', $params['name']),
            Endpoint::query($params, [
                'timeout', 'master_timeout',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function deleteIndexTemplateAsync(array $params): Future
    {
        return async($this->deleteIndexTemplate(...), $params);
    }

    /**
     * Whether an index template exists (`HEAD /_index_template/{name}`); read with `asBool()`.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when name is missing
     */
    public function existsIndexTemplate(array $params): Response
    {
        Endpoint::required($params, 'name');

        return $this->client->request(
            HttpMethod::Head,
            Endpoint::path('_index_template', $params['name']),
            Endpoint::query($params, [
                'flat_settings', 'master_timeout', 'local',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function existsIndexTemplateAsync(array $params): Future
    {
        return async($this->existsIndexTemplate(...), $params);
    }

    /**
     * Create a data stream (`PUT /_data_stream/{name}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when name is missing
     */
    public function createDataStream(array $params): Response
    {
        Endpoint::required($params, 'name');

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path('_data_stream', $params['name']),
            Endpoint::query($params, [
                'timeout', 'master_timeout',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function createDataStreamAsync(array $params): Future
    {
        return async($this->createDataStream(...), $params);
    }

    /**
     * Get data streams (`GET /_data_stream/{name}`), all without a name.
     *
     * @param  array<string, mixed>  $params
     */
    public function getDataStream(array $params = []): Response
    {
        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_data_stream', $params['name'] ?? null),
            Endpoint::query($params, [
                'expand_wildcards', 'include_defaults', 'master_timeout', 'verbose',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getDataStreamAsync(array $params = []): Future
    {
        return async($this->getDataStream(...), $params);
    }

    /**
     * Delete data streams (`DELETE /_data_stream/{name}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when name is missing
     */
    public function deleteDataStream(array $params): Response
    {
        Endpoint::required($params, 'name');

        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path('_data_stream', $params['name']),
            Endpoint::query($params, [
                'expand_wildcards', 'master_timeout',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function deleteDataStreamAsync(array $params): Future
    {
        return async($this->deleteDataStream(...), $params);
    }

    /**
     * Close indices (`POST /{index}/_close`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index is missing
     */
    public function close(array $params): Response
    {
        Endpoint::required($params, 'index');

        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path($params['index'], '_close'),
            Endpoint::query($params, [
                'timeout', 'master_timeout', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards',
                'wait_for_active_shards',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function closeAsync(array $params): Future
    {
        return async($this->close(...), $params);
    }

    /**
     * Open closed indices (`POST /{index}/_open`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index is missing
     */
    public function open(array $params): Response
    {
        Endpoint::required($params, 'index');

        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path($params['index'], '_open'),
            Endpoint::query($params, [
                'timeout', 'master_timeout', 'ignore_unavailable', 'allow_no_indices', 'expand_wildcards',
                'wait_for_active_shards',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function openAsync(array $params): Future
    {
        return async($this->open(...), $params);
    }

    /**
     * Roll a data stream or alias over to a new index (`POST /{alias}/_rollover/{new_index}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when alias is missing
     */
    public function rollover(array $params): Response
    {
        Endpoint::required($params, 'alias');

        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path($params['alias'], '_rollover', $params['new_index'] ?? null),
            Endpoint::query($params, [
                'timeout', 'dry_run', 'master_timeout', 'wait_for_active_shards', 'lazy',
            ]),
            $params['body'] ?? null,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function rolloverAsync(array $params): Future
    {
        return async($this->rollover(...), $params);
    }
}
