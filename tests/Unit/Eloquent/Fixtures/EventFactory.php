<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Event>
 */
final class EventFactory extends Factory
{
    protected $model = Event::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['type' => 'view', 'count' => 1];
    }
}
