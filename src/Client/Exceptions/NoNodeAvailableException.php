<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

/**
 * No configured node is alive or past its resurrect window.
 */
final class NoNodeAvailableException extends \RuntimeException implements ElasticsearchException {}
