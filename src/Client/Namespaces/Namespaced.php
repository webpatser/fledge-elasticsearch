<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Namespaces;

use Fledge\Elasticsearch\Client\Client;

/**
 * Base of the endpoint namespaces reached from the Client (`$client->indices()`).
 */
abstract readonly class Namespaced
{
    public function __construct(protected Client $client) {}
}
