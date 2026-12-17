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
 * The `tasks` endpoints, with elasticsearch-php v9 param names; every endpoint has an `*Async()` twin.
 */
final readonly class Tasks extends Namespaced
{
    /**
     * Get a task (`GET /_tasks/{task_id}`).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException when task_id is missing
     */
    public function get(array $params): Response
    {
        Endpoint::required($params, 'task_id');

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_tasks', $params['task_id']),
            Endpoint::query($params, [
                'wait_for_completion', 'timeout',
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
     * Cancel tasks (`POST /_tasks/{task_id}/_cancel`).
     *
     * @param  array<string, mixed>  $params
     */
    public function cancel(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path('_tasks', $params['task_id'] ?? null, '_cancel'),
            Endpoint::query($params, [
                'nodes', 'actions', 'parent_task_id', 'wait_for_completion',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function cancelAsync(array $params = []): Future
    {
        return async($this->cancel(...), $params);
    }

    /**
     * List tasks (`GET /_tasks`).
     *
     * @param  array<string, mixed>  $params
     */
    public function list(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_tasks'),
            Endpoint::query($params, [
                'nodes', 'actions', 'detailed', 'parent_task_id', 'wait_for_completion', 'group_by', 'timeout',
            ]),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function listAsync(array $params = []): Future
    {
        return async($this->list(...), $params);
    }
}
