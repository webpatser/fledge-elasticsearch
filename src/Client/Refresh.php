<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

/**
 * The `refresh` query parameter of write endpoints.
 */
enum Refresh: string
{
    case True = 'true';
    case False = 'false';
    case WaitFor = 'wait_for';
}
