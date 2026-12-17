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
 * The `ilm` (index lifecycle management) endpoints, with elasticsearch-php v9 param names; every endpoint has an `*Async()` twin.
 */
final readonly class Ilm extends Namespaced
{
    /**
     * Create or update a lifecycle policy (`PUT /_ilm/policy/{policy}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when policy, body is missing
     */
    public function putLifecycle(array $params): Response
    {
        Endpoint::required($params, 'policy', 'body');

        return $this->client->request(
            HttpMethod::Put,
            Endpoint::path('_ilm', 'policy', $params['policy']),
            Endpoint::query($params, [
                'master_timeout', 'timeout',
            ]),
            $params['body'],
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function putLifecycleAsync(array $params): Future
    {
        return async($this->putLifecycle(...), $params);
    }

    /**
     * Get lifecycle policies (`GET /_ilm/policy/{policy}`), all without a policy.
     *
     * @param  array<string, mixed>  $params
     */
    public function getLifecycle(array $params = []): Response
    {
        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_ilm', 'policy', $params['policy'] ?? null),
            Endpoint::query($params, [
                'master_timeout', 'timeout',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function getLifecycleAsync(array $params = []): Future
    {
        return async($this->getLifecycle(...), $params);
    }

    /**
     * Delete a lifecycle policy (`DELETE /_ilm/policy/{policy}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when policy is missing
     */
    public function deleteLifecycle(array $params): Response
    {
        Endpoint::required($params, 'policy');

        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path('_ilm', 'policy', $params['policy']),
            Endpoint::query($params, [
                'master_timeout', 'timeout',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function deleteLifecycleAsync(array $params): Future
    {
        return async($this->deleteLifecycle(...), $params);
    }

    /**
     * Explain the lifecycle state of indices (`GET /{index}/_ilm/explain`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when index is missing
     */
    public function explainLifecycle(array $params): Response
    {
        Endpoint::required($params, 'index');

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path($params['index'], '_ilm', 'explain'),
            Endpoint::query($params, [
                'only_managed', 'only_errors', 'expand_wildcards', 'master_timeout',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function explainLifecycleAsync(array $params): Future
    {
        return async($this->explainLifecycle(...), $params);
    }
}
