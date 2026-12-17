<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Schema;

use Closure;
use Illuminate\Support\Fluent;

/**
 * A mapping property under construction. Any other chained call becomes a
 * mapping parameter as it is (`->ignore_above(256)`, `->index(false)`).
 *
 * @extends Fluent<string, mixed>
 *
 * @method $this boost(int|float $boost)
 * @method $this dynamic(bool $value)
 * @method $this fields(Closure $field)
 * @method $this format(string $format)
 * @method $this indexField(bool $value)
 * @method $this properties(Closure $field)
 * @method $this nullValue(mixed $value)
 * @method $this copyTo(string|array<int, string> $field)
 * @method $this analyzer(string $name)
 * @method $this searchAnalyzer(string $name)
 * @method $this searchQuoteAnalyzer(string $name)
 * @method $this coerce(bool $value)
 * @method $this docValues(bool $value)
 * @method $this norms(bool $value)
 * @method $this path(string $name)
 */
final class PropertyDefinition extends Fluent
{
    /**
     * Accepted so Laravel-style migrations run; Elasticsearch fields are nullable already.
     */
    public function nullable(): static
    {
        return $this;
    }

    public function unsigned(): static
    {
        return $this;
    }

    public function charset(): static
    {
        return $this;
    }

    public function default(mixed $default): static
    {
        return $this->nullValue($default);
    }
}
