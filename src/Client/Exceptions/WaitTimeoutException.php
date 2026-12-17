<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

/**
 * Waiting for an async search or a task ran past its timeout; the work itself may still be running.
 */
final class WaitTimeoutException extends \RuntimeException implements ElasticsearchException {}
