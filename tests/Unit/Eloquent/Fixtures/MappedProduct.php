<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures;

use Fledge\Elasticsearch\Eloquent\Model;
use Fledge\Elasticsearch\Schema\Blueprint;

/**
 * A model with a mapping definition, used when auto_create_index creates its index.
 */
final class MappedProduct extends Model
{
    protected $index = 'products';

    public static function mappingDefinition(Blueprint $index): void
    {
        $index->keyword('sku');
    }
}
