<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

/**
 * The `op_type` query parameter of the index endpoint.
 */
enum OpType: string
{
    case Index = 'index';
    case Create = 'create';
}
