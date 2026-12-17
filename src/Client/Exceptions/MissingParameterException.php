<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Exceptions;

/**
 * A required endpoint parameter is missing ("The parameter <name> is required").
 */
final class MissingParameterException extends \RuntimeException implements ElasticsearchException {}
