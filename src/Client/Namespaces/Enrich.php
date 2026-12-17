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
 * The `enrich` endpoints, with elasticsearch-php v9 param names; every endpoint has an `*Async()` twin.
 */
final readonly class Enrich extends Namespaced
{
    /**
     * Create an enrich policy (`PUT /_enrich/policy/{name}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when name, body is missing
     */
    public function putPolicy(array $params): Response
    {
        Endpoint::required($params, 'name', 'body');
        $body = $params['body'] ?? null;

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path('_enrich', 'policy', $params['name']),
            Endpoint::query($params, [
                'master_timeout',
            ]),
            $body,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function putPolicyAsync(array $params): Future
    {
        return async($this->putPolicy(...), $params);
    }

    /**
     * Execute an enrich policy (`PUT /_enrich/policy/{name}/_execute`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when name is missing
     */
    public function executePolicy(array $params): Response
    {
        Endpoint::required($params, 'name');

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path('_enrich', 'policy', $params['name'], '_execute'),
            Endpoint::query($params, [
                'wait_for_completion', 'master_timeout',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function executePolicyAsync(array $params): Future
    {
        return async($this->executePolicy(...), $params);
    }

    /**
     * Delete an enrich policy (`DELETE /_enrich/policy/{name}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when name is missing
     */
    public function deletePolicy(array $params): Response
    {
        Endpoint::required($params, 'name');

        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path('_enrich', 'policy', $params['name']),
            Endpoint::query($params, [
                'master_timeout',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function deletePolicyAsync(array $params): Future
    {
        return async($this->deletePolicy(...), $params);
    }

    /**
     * Get enrich policies (`GET /_enrich/policy/{name}`).
     *
     * @param  array<string, mixed>  $params
     */
    public function getPolicy(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_enrich', 'policy', $params['name'] ?? null),
            Endpoint::query($params, [
                'master_timeout',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getPolicyAsync(array $params = []): Future
    {
        return async($this->getPolicy(...), $params);
    }
}
