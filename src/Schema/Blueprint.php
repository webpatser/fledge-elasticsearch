<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Schema;

/**
 * The fields and settings of one index, as pdphilip's Blueprint declares them.
 *
 * Field methods keep pdphilip's names and argument order, so a migration only
 * changes its imports. Nested `properties()` and `fields()` closures receive
 * a Blueprint of their own.
 */
final class Blueprint
{
    public const array DYNAMIC = [
        'TRUE' => true,
        'FALSE' => false,
        'RUNTIME' => 'runtime',
    ];

    public const array VECTOR_SIMILARITIES = ['l2_norm', 'dot_product', 'cosine', 'max_inner_product'];

    public const array VECTOR_ELEMENT_TYPES = ['float', 'byte', 'bit', 'bfloat16'];

    /** @var list<PropertyDefinition> */
    private array $columns = [];

    /** @var array<string, mixed> */
    private array $indexSettings = [];

    /** @var array<string, mixed> */
    private array $meta = [];

    private ?string $alias = null;

    public function __construct(private readonly string $table) {}

    public function getTable(): string
    {
        return $this->table;
    }

    public function getIndex(): string
    {
        return $this->table;
    }

    public function getAlias(): string
    {
        return $this->alias ?? $this->table;
    }

    public function alias(string $alias): void
    {
        $this->alias = $alias;
    }

    /**
     * An index setting (`number_of_shards`, `refresh_interval`, ...).
     */
    public function withSetting(string $key, mixed $value): void
    {
        $this->indexSettings[$key] = $value;
    }

    /**
     * An extra top-level mapping key (`dynamic`, `_source`, `_meta`, ...).
     */
    public function withMapping(string $key, mixed $value): void
    {
        $this->meta[$key] = $value;
    }

    /**
     * @throws \InvalidArgumentException for an unknown dynamic option
     */
    public function dynamic(string|bool $option = self::DYNAMIC['TRUE']): void
    {
        if (! in_array($option, self::DYNAMIC, true)) {
            throw new \InvalidArgumentException("$option is an invalid dynamic option, valid options are: true, false, runtime");
        }

        $this->meta['dynamic'] = $option;
    }

    /**
     * @return array<string, mixed>
     */
    public function getIndexSettings(): array
    {
        return $this->indexSettings;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * @return list<PropertyDefinition>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function addColumn(string $type, string $name, array $parameters = []): PropertyDefinition
    {
        return $this->columns[] = new PropertyDefinition(['name' => $name, 'type' => $type, ...$parameters]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function property(string $type, string $name, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn($type, $name, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function field(string $type, string $field, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn($type, $field, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function addField(string $name, string $type, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn($type, $name, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function keyword(string $name, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('keyword', $name, $parameters);
    }

    /**
     * With $hasKeyword the field gets a `keyword` sub-field (`ignore_above` 256).
     *
     * @param  array<string, mixed>  $parameters
     */
    public function text(string $name, bool $hasKeyword = false, array $parameters = []): PropertyDefinition
    {
        $column = $this->addColumn('text', $name, $parameters);

        if (! $hasKeyword) {
            return $column;
        }

        return $column->fields(static function (Blueprint $field): void {
            $field->keyword('keyword', ['ignore_above' => 256]);
        });
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function integer(string $column, bool $autoIncrement = false, bool $unsigned = false, array $parameters = [], string $type = 'integer'): PropertyDefinition
    {
        return $this->addColumn($unsigned ? 'unsigned_long' : $type, $column, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function long(string $name, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('long', $name, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function short(string $field, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('short', $field, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function byte(string $field, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('byte', $field, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function unsignedLong(string $field, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('unsigned_long', $field, $parameters);
    }

    /**
     * A float up to 24 bits of precision, a double up to 53, a scaled_float above.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function float(string $column, ?int $total = null, ?int $precision = null, bool $unsigned = false, array $parameters = []): PropertyDefinition
    {
        if ($precision <= 24) {
            return $this->addColumn('float', $column, $parameters);
        }

        if ($precision <= 53) {
            return $this->addColumn('double', $column, $parameters);
        }

        return $this->addColumn('scaled_float', $column, ['scaling_factor' => 10 ** ($precision - 1), ...$parameters]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function double(string $column, ?int $total = null, ?int $places = null, bool $unsigned = false, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('double', $column, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function boolean(string $column, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('boolean', $column, $parameters);
    }

    /**
     * A date field; a string $parameters is the `format`.
     *
     * @param  array<string, mixed>|string  $parameters
     */
    public function date(string $name, array|string $parameters = []): PropertyDefinition
    {
        return $this->addColumn('date', $name, is_string($parameters) ? ['format' => $parameters] : $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function geoPoint(string $name, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('geo_point', $name, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function geoShape(string $name, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('geo_shape', $name, $parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function geo(string $field, array $parameters = []): PropertyDefinition
    {
        return $this->geoPoint($field, $parameters);
    }

    /**
     * Chain `->properties(function (Blueprint $nested) {...})` to define the inner fields.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function nested(string $name, array $parameters = []): PropertyDefinition
    {
        return $this->addColumn('nested', $name, $parameters);
    }

    /**
     * A `dense_vector` field. Null options are left out of the mapping, so the
     * Elasticsearch defaults apply.
     *
     * @param  array<string, mixed>|null  $indexOptions  e.g. `['type' => 'hnsw', 'm' => 16]`
     *
     * @throws \InvalidArgumentException for an unknown similarity or element type
     */
    public function denseVector(string $name, ?int $dims = null, ?string $similarity = null, bool $index = true, ?string $elementType = null, ?array $indexOptions = null): PropertyDefinition
    {
        if ($similarity !== null && ! in_array($similarity, self::VECTOR_SIMILARITIES, true)) {
            throw new \InvalidArgumentException("$similarity is an invalid similarity, valid options are: ".implode(', ', self::VECTOR_SIMILARITIES));
        }

        if ($elementType !== null && ! in_array($elementType, self::VECTOR_ELEMENT_TYPES, true)) {
            throw new \InvalidArgumentException("$elementType is an invalid element type, valid options are: ".implode(', ', self::VECTOR_ELEMENT_TYPES));
        }

        return $this->addColumn('dense_vector', $name, array_filter([
            'dims' => $dims,
            'similarity' => $similarity,
            'index' => $index,
            'element_type' => $elementType,
            'index_options' => $indexOptions,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * A `semantic_text` field, embedded by an inference endpoint at index time.
     *
     * @param  array<string, mixed>|null  $chunkingSettings
     */
    public function semanticText(string $name, ?string $inferenceId = null, ?string $searchInferenceId = null, ?array $chunkingSettings = null): PropertyDefinition
    {
        return $this->addColumn('semantic_text', $name, array_filter([
            'inference_id' => $inferenceId,
            'search_inference_id' => $searchInferenceId,
            'chunking_settings' => $chunkingSettings,
        ], static fn (mixed $value): bool => $value !== null));
    }

    public function sparseVector(string $name): PropertyDefinition
    {
        return $this->addColumn('sparse_vector', $name);
    }

    /**
     * A single `rank_feature` field; $positiveScoreImpact false lets a lower value score higher.
     */
    public function rankFeature(string $name, bool $positiveScoreImpact = true): PropertyDefinition
    {
        return $this->addColumn('rank_feature', $name, $this->positiveScoreImpact($positiveScoreImpact));
    }

    /**
     * A `rank_features` field, a map of feature names to values.
     */
    public function rankFeatures(string $name, bool $positiveScoreImpact = true): PropertyDefinition
    {
        return $this->addColumn('rank_features', $name, $this->positiveScoreImpact($positiveScoreImpact));
    }

    /**
     * Only a non-default value is sent.
     *
     * @return array<string, bool>
     */
    private function positiveScoreImpact(bool $positive): array
    {
        return $positive ? [] : ['positive_score_impact' => false];
    }

    /**
     * A Blueprint for the inner fields of a `properties()` or `fields()` closure.
     */
    public function child(): self
    {
        return new self($this->table);
    }
}
