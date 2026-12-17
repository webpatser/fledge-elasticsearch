<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures;

use Carbon\CarbonInterface;
use Fledge\Elasticsearch\Eloquent\Builder;
use Fledge\Elasticsearch\Eloquent\Model;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property string $id
 * @property string $type
 * @property int $count
 * @property CarbonInterface|null $at
 * @property-read string $label
 */
final class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    protected $index = 'events';

    protected $fillable = ['id', 'type', 'count', 'at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['count' => 'integer', 'at' => 'datetime'];
    }

    /**
     * @param  Builder<self>  $query
     */
    protected function scopeOfType(Builder $query, string $type): void
    {
        $query->where('type', $type);
    }

    /**
     * @return Attribute<string, never>
     */
    protected function label(): Attribute
    {
        return Attribute::get(fn (): string => $this->labelText());
    }

    private function labelText(): string
    {
        return strtoupper((string) $this->type).'#'.$this->count;
    }

    protected static function newFactory(): EventFactory
    {
        return EventFactory::new();
    }
}
