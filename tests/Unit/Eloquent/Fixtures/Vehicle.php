<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures;

use Fledge\Elasticsearch\Eloquent\Model;

/**
 * kentekens.eu style: `_id` as key name, a fixed index and a default limit.
 */
final class Vehicle extends Model
{
    protected $index = 'openrdw_v3';

    protected $primaryKey = '_id';

    protected $defaultLimit = 50;

    public $timestamps = false;
}
