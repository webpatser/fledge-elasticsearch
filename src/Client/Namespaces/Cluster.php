<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Namespaces;

use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\Endpoint;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;

use function Fledge\Async\async;

/**
 * The `cluster` endpoints, with elasticsearch-php v9 param names; every endpoint has an `*Async()` twin.
 */
final readonly class Cluster extends Namespaced
{
    /**
     * Cluster health (`GET /_cluster/health/{index}`).
     *
     * @param  array<string, mixed>  $params
     */
    public function health(array $params = []): Response
    {

        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_cluster', 'health', $params['index'] ?? null),
            Endpoint::query($params, [
                'expand_wildcards', 'level', 'local', 'master_timeout', 'timeout', 'wait_for_active_shards',
                'wait_for_nodes', 'wait_for_events', 'wait_for_no_relocating_shards',
                'wait_for_no_initializing_shards', 'wait_for_status',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function healthAsync(array $params = []): Future
    {
        return async($this->health(...), $params);
    }
}
