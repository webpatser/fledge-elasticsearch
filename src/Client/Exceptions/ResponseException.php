<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

use Fledge\Elasticsearch\Client\Response;

/**
 * An error status from Elasticsearch, carrying the response it came with.
 */
abstract class ResponseException extends \RuntimeException implements ElasticsearchException
{
    final public function __construct(public readonly Response $response, ?\Throwable $previous = null)
    {
        parent::__construct(
            sprintf('%d %s: %s', $response->statusCode, $response->reason, $response->asString()),
            $response->statusCode,
            $previous,
        );
    }

    /**
     * The client exception for a 4xx response, the server exception for a 5xx one.
     */
    public static function fromResponse(Response $response): ClientResponseException|ServerResponseException
    {
        return $response->statusCode >= 500
            ? new ServerResponseException($response)
            : new ClientResponseException($response);
    }

    public function getResponse(): Response
    {
        return $this->response;
    }
}
