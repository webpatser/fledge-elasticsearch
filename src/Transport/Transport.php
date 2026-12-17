<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

use Fledge\Elasticsearch\Client\Exceptions\NoNodeAvailableException;
use Fledge\Elasticsearch\Client\Exceptions\TransportException;
use Fledge\Elasticsearch\Client\Response;

/**
 * Sends one request to a node and returns its response, whatever the status.
 *
 * Status handling (4xx and 5xx exceptions) belongs to the Client, so a fake
 * transport gets the same error mapping as the real one.
 */
interface Transport
{
    /**
     * @throws TransportException when the request failed on the network on every attempt
     * @throws NoNodeAvailableException when no node is alive
     */
    public function send(Request $request): Response;
}
