<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Integration');

// Integration tests: tag with ->group('integration'); run with `vendor/bin/pest --group=integration`.
// They read ES_HOST (default http://127.0.0.1:9200).
