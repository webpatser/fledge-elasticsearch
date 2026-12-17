<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Eloquent\Concerns;

use Fledge\Elasticsearch\Eloquent\Builder;
use Fledge\Elasticsearch\Eloquent\Model;
use Fledge\Elasticsearch\Query\Builder as QueryBuilder;

/**
 * Time-suffixed indices (`{prefix}{table}{suffix}`), such as monthly
 * `events_2026_12`.
 *
 * Reads go to readSuffix() (`*`: every month), writes of new documents to
 * writeSuffix() (the current month), and updates and deletes of a retrieved
 * document to the index it came from. setSuffix() pins one suffix for this
 * instance's reads and writes; a wildcard pinned suffix only affects reads.
 * Override readSuffix() or writeSuffix() to change the scheme.
 *
 * @phpstan-require-extends Model
 */
trait DynamicIndex
{
    protected ?string $pinnedSuffix = null;

    public static function readSuffix(): string
    {
        return '*';
    }

    public static function writeSuffix(): string
    {
        return static::currentMonthSuffix();
    }

    public static function currentMonthSuffix(): string
    {
        return '_'.now()->format('Y_m');
    }

    public function setSuffix(?string $suffix): static
    {
        $this->pinnedSuffix = $suffix;

        return $this;
    }

    /**
     * The suffix reads of this instance use.
     */
    public function getSuffix(): string
    {
        return $this->pinnedSuffix ?? ($this->exists ? $this->getRecordSuffix() : null) ?? static::readSuffix();
    }

    /**
     * The suffix of the index a retrieved or saved document lives in.
     */
    public function getRecordSuffix(): ?string
    {
        $index = $this->documentMeta['_index'] ?? null;
        $base = $this->baseIndexName();

        return is_string($index) && str_starts_with($index, $base) ? substr($index, strlen($base)) : null;
    }

    /**
     * @return Builder<static>
     */
    #[\Override]
    public function newModelQuery()
    {
        /** @var Builder<static> $builder */
        $builder = parent::newModelQuery();
        $query = $builder->getQuery();

        if ($query instanceof QueryBuilder) {
            $query->withSuffix($this->getSuffix());
        }

        return $builder; // @phpstan-ignore return.type (static vs the final using class)
    }

    #[\Override]
    public function routeWrite(QueryBuilder $query): void
    {
        $pinned = $this->pinnedSuffix !== null && ! str_contains($this->pinnedSuffix, '*') ? $this->pinnedSuffix : null;
        $record = $this->exists ? $this->getRecordSuffix() ?? static::readSuffix() : null;

        $query->withSuffix($pinned ?? $record ?? static::writeSuffix());
    }
}
