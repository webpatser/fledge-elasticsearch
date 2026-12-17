<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

/**
 * A task finished with an error or with failures (for example a reindex that could not index some documents).
 */
final class TaskFailedException extends \RuntimeException implements ElasticsearchException {}
