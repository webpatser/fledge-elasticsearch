<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures;

use Fledge\Elasticsearch\Eloquent\Concerns\DynamicIndex;
use Fledge\Elasticsearch\Eloquent\Model;

/**
 * @property string $type
 *
 * fulmo style: monthly indices, no constructor.
 */
final class MonthlyEvent extends Model
{
    use DynamicIndex;

    protected $index = 'monthly_events';

    protected $fillable = ['type'];

    public $timestamps = false;
}
