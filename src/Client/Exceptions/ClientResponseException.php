<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

/**
 * A 4xx response. Like elasticsearch-php, the code is the HTTP status and the
 * message reads "<status> <reason>: <response body>", so the ES error JSON is
 * part of getMessage() and the full response stays readable via getResponse().
 */
final class ClientResponseException extends ResponseException
{
    /**
     * Whether Elasticsearch reported a missing index (`index_not_found_exception`).
     */
    public function isMissingIndex(): bool
    {
        return $this->getCode() === 404 && str_contains($this->getMessage(), 'index_not_found_exception');
    }
}
