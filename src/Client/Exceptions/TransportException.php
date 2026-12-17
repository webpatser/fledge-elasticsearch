<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

/**
 * A request failed on the network (connect, TLS, timeout, broken connection), not with an HTTP status.
 */
final class TransportException extends \RuntimeException implements ElasticsearchException {}
