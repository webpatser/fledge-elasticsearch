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
 * The `ingest` endpoints, with elasticsearch-php v9 param names; every endpoint has an `*Async()` twin.
 */
final readonly class Ingest extends Namespaced
{
    /**
     * Create or update a pipeline (`PUT /_ingest/pipeline/{id}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when id, body is missing
     */
    public function putPipeline(array $params): Response
    {
        Endpoint::required($params, 'id', 'body');
        $body = $params['body'] ?? null;

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path('_ingest', 'pipeline', $params['id']),
            Endpoint::query($params, [
                'if_version', 'master_timeout', 'timeout',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function putPipelineAsync(array $params): Future
    {
        return async($this->putPipeline(...), $params);
    }

    /**
     * Get pipelines (`GET /_ingest/pipeline/{id}`).
     *
     * @param  array<string, mixed>  $params
     */
    public function getPipeline(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_ingest', 'pipeline', $params['id'] ?? null),
            Endpoint::query($params, [
                'summary', 'master_timeout',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getPipelineAsync(array $params = []): Future
    {
        return async($this->getPipeline(...), $params);
    }

    /**
     * Delete a pipeline (`DELETE /_ingest/pipeline/{id}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when id is missing
     */
    public function deletePipeline(array $params): Response
    {
        Endpoint::required($params, 'id');

        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path('_ingest', 'pipeline', $params['id']),
            Endpoint::query($params, [
                'master_timeout', 'timeout',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function deletePipelineAsync(array $params): Future
    {
        return async($this->deletePipeline(...), $params);
    }
}
