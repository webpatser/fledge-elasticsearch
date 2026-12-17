<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Eloquent;

use Fledge\Elasticsearch\Esql\Builder as EsqlBuilder;
use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Query\Builder as QueryBuilder;
use Fledge\Elasticsearch\Schema\Blueprint;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model as BaseModel;

/**
 * An Eloquent model on an Elasticsearch index.
 *
 * The index is `$index` (else the table name) behind the connection's
 * `index_prefix`. Keys are the documents' string `_id`s; rows carry them as
 * `id` (the source's own `id` wins) and `_id`, so models with either key
 * name work. Casts, accessors, events, scopes and factories behave as in
 * any Eloquent model. Ported in part from pdphilip/elasticsearch 5.7.1
 * (MIT, Peter David Philip).
 *
 * The per-model options are untyped properties, because apps redeclare them
 * untyped (`protected $index = 'x';`), which a typed parent property forbids.
 *
 * @method static Builder<static> withoutRefresh()
 * @method static Builder<static> withRefresh(bool|string $refresh)
 * @method static Builder<static> withOpType(?string $opType)
 * @method static Builder<static> proceedOnConflicts()
 * @method static Builder<static> onConflicts(string $option = 'proceed')
 * @method static Builder<static> withSuffix(string $suffix)
 * @method static Builder<static> withTrackTotalHits(bool|int $value = true)
 * @method static Builder<static> searchAfter(?array<int, mixed> $searchAfter)
 * @method static Builder<static> wherePrefix(string $column, string $value, string $boolean = 'and', bool $not = false, array<string, mixed> $options = [])
 * @method static \Illuminate\Database\Eloquent\Collection<int, static> rawSearch(array<string, mixed> $body, array<string, mixed> $options = [])
 * @method static array<string, mixed> rawDsl(array<string, mixed> $params)
 * @method static array<string, mixed> toDsl()
 */
abstract class Model extends BaseModel
{
    /** @var string|null */
    protected $connection = 'elasticsearch';

    /**
     * The index name without prefix; the table name when empty.
     *
     * @var string|null
     */
    protected $index;

    /** @var string */
    protected $keyType = 'string';

    /** @var bool */
    public $incrementing = false;

    /**
     * The search `size` when a query has no limit(); 0 uses the connection's.
     *
     * @var int
     */
    protected $defaultLimit = 0;

    /**
     * Keep `id` in the stored source on insert.
     *
     * @var bool
     */
    protected $storeIdInDocument = false;

    /**
     * Field to query instead, per field (a text field to its keyword subfield).
     *
     * @var array<string, string>
     */
    protected $queryFieldMap = [];

    /**
     * The hit metadata of a retrieved document: `_index`, `_score`, and
     * `sort` and `highlight` when present.
     *
     * @var array<string, mixed>
     */
    public protected(set) array $documentMeta = [];

    #[\Override]
    public function getTable()
    {
        return is_string($this->index) && $this->index !== '' ? $this->index : parent::getTable();
    }

    /**
     * Keys are never qualified: Elasticsearch has no `index.id` columns.
     */
    #[\Override]
    public function getQualifiedKeyName()
    {
        return $this->getKeyName();
    }

    /**
     * The index mapping, used when auto_create_index creates the missing
     * index on a query (pdphilip). Override to declare fields.
     */
    public static function mappingDefinition(Blueprint $index): void
    {
        //
    }

    /**
     * Whether this model overrides mappingDefinition().
     */
    final public static function hasMappingDefinition(): bool
    {
        return new \ReflectionMethod(static::class, 'mappingDefinition')->getDeclaringClass()->getName() !== self::class;
    }

    /**
     * A fluent ES|QL query on this model's index (prefix and DynamicIndex
     * read suffix included), reading `_id` metadata so get() hydrates models
     * while the rows still carry `_id`.
     */
    public static function esql(): EsqlBuilder
    {
        $model = new static; // @phpstan-ignore new.static (Eloquent's own static constructors do the same)
        $connection = $model->getConnection();

        if (! $connection instanceof Connection) {
            throw new \LogicException(sprintf('%s::esql() needs an Elasticsearch connection.', static::class));
        }

        $query = $model->newModelQuery()->getQuery();
        $index = $query instanceof QueryBuilder ? $query->getFrom() : $model->baseIndexName();

        return new EsqlBuilder($connection->getClient(), $model)->from($index)->withMetadata('_id');
    }

    public function getDefaultLimit(): int
    {
        return (int) $this->defaultLimit;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->documentMeta;
    }

    /**
     * Dates are stored as ISO 8601 (`2026-12-17T12:00:00+00:00`).
     */
    #[\Override]
    public function getDateFormat()
    {
        return $this->dateFormat ?: \DateTimeInterface::ATOM;
    }

    /**
     * @param  array<string, mixed>|object  $attributes
     * @param  \UnitEnum|string|null  $connection
     */
    #[\Override]
    public function newFromBuilder($attributes = [], $connection = null): static
    {
        $attributes = (array) $attributes;
        $meta = $attributes['_meta'] ?? [];
        unset($attributes['_meta']);

        $model = $this->newInstance([], true);
        $model->documentMeta = is_array($meta) ? $meta : [];
        $model->setRawAttributes($attributes, true);
        $model->setConnection($connection ?? $this->getConnectionName());
        $model->fireModelEvent('retrieved', false);

        return $model;
    }

    /**
     * The document's `id` (from `_id` when the source has none), without `_id`.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();
        $attributes['id'] ??= $this->attributes['_id'] ?? null;
        unset($attributes['_id']);

        return $attributes;
    }

    /**
     * @param  QueryBuilder  $query
     * @return Builder<static>
     */
    #[\Override]
    public function newEloquentBuilder($query)
    {
        /** @var Builder<static> $builder */
        $builder = new Builder($query);

        return $builder;
    }

    #[\Override]
    protected function newBaseQueryBuilder()
    {
        $query = parent::newBaseQueryBuilder();

        $connection = $query->getConnection();

        if ($connection instanceof Connection && static::hasMappingDefinition()) {
            $connection->registerMappingDefinition(
                $connection->getIndexPrefix().$this->getTable(),
                static fn (Blueprint $index) => static::mappingDefinition($index),
            );
        }

        if ($query instanceof QueryBuilder) {
            $query->storeIds = (bool) $this->storeIdInDocument;
            $query->defaultLimit = $this->getDefaultLimit() > 0 ? $this->getDefaultLimit() : null;

            if ($this->queryFieldMap !== []) {
                $query->withFieldMap($this->queryFieldMap);
            }
        }

        return $query;
    }

    /**
     * Point a write query at the index this model writes to. DynamicIndex
     * picks the suffix here; plain models keep the query as it is.
     */
    public function routeWrite(QueryBuilder $query): void {}

    /**
     * Index the document. Without a key, Elasticsearch generates the `_id`
     * and the model takes it.
     *
     * @param  EloquentBuilder<static>  $query
     */
    #[\Override]
    protected function performInsert(EloquentBuilder $query)
    {
        if ($this->usesUniqueIds()) {
            $this->setUniqueIds();
        }

        if ($this->fireModelEvent('creating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $base = $this->esQuery($query);
        $this->routeWrite($base);
        $attributes = $this->getAttributesForInsert();
        $key = $this->getKey();

        if ($key === null || $key === '') {
            unset($attributes[$this->getKeyName()]);
            $this->setAttribute($this->getKeyName(), $base->insertGetId($attributes));
        } else {
            $base->insert($attributes);
        }

        $this->documentMeta['_index'] = $base->getFrom();
        $this->exists = true;
        $this->wasRecentlyCreated = true;
        $this->refreshSavedAttributes();
        $this->fireModelEvent('created', false);

        return true;
    }

    /**
     * @param  EloquentBuilder<static>  $query
     * @return EloquentBuilder<static>
     */
    #[\Override]
    protected function setKeysForSaveQuery($query)
    {
        $this->routeWrite($this->esQuery($query));
        $query->where($this->getKeyName(), '=', $this->getKeyForSaveQuery());

        return $query;
    }

    /**
     * The connection's index prefix plus the table: the index without suffix.
     */
    protected function baseIndexName(): string
    {
        $connection = $this->getConnection();

        return ($connection instanceof Connection ? $connection->getIndexPrefix() : '').$this->getTable();
    }

    /**
     * @param  EloquentBuilder<static>  $query
     */
    private function esQuery(EloquentBuilder $query): QueryBuilder
    {
        $base = $query->getQuery();

        return $base instanceof QueryBuilder ? $base : throw new \LogicException('Elasticsearch models need the Elasticsearch query builder.');
    }
}
