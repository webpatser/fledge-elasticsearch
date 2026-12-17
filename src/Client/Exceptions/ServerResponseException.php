<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

/**
 * A 5xx response, with the same code and message shape as ClientResponseException.
 */
final class ServerResponseException extends ResponseException {}
