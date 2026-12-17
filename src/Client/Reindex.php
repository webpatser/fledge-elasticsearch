<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\Exceptions\ElasticsearchException;
use Fledge\Elasticsearch\Client\Exceptions\TaskFailedException;

use function Fledge\Async\async;

/**
 * Start a reindex as a background task (`POST /_reindex?wait_for_completion=false`).
 *
 * `(new Reindex($client))->start('posts_v1', 'posts_v2')->wait()`
 */
final readonly class Reindex
{
    public function __construct(private Client $client) {}

    /**
     * @param  array<string, mixed>  $body  Extra reindex body: `query`, `script`, `conflicts`, `max_docs`, `source.remote`, `dest.op_type`, ...
     * @param  array<string, mixed>  $params  Query params: `refresh`, `requests_per_second`, `slices`, `timeout`, ...
     *
     * @throws ElasticsearchException when the request fails
     * @throws TaskFailedException when Elasticsearch answers without a task id
     */
    public function start(string $from, string $to, array $body = [], array $params = []): PendingTask
    {
        $body['source'] = [...(is_array($body['source'] ?? null) ? $body['source'] : []), 'index' => $from];
        $body['dest'] = [...(is_array($body['dest'] ?? null) ? $body['dest'] : []), 'index' => $to];

        $response = $this->client->request(
            HttpMethod::Post,
            Endpoint::path('_reindex'),
            ['wait_for_completion' => 'false'] + Endpoint::query($params, [
                'refresh', 'requests_per_second', 'slices', 'timeout', 'wait_for_active_shards',
                'scroll', 'require_alias', 'max_docs',
            ]),
            $body,
        );

        $task = $response['task'] ?? null;

        if (! is_string($task) || $task === '') {
            throw new TaskFailedException('Elasticsearch did not return a task id for the reindex.');
        }

        return new PendingTask($this->client, $task);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $params
     * @return Future<PendingTask>
     */
    public function startAsync(string $from, string $to, array $body = [], array $params = []): Future
    {
        return async($this->start(...), $from, $to, $body, $params);
    }
}
