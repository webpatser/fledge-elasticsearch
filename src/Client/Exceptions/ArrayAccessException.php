<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

/**
 * Raised when code tries to write to a read-only Response.
 */
final class ArrayAccessException extends \RuntimeException implements ElasticsearchException {}
