<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Schema;

use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Compiles a Blueprint to the body of `PUT /{index}`, byte for byte what
 * pdphilip/laravel-elasticsearch 5.7.1 sends: field names in snake case,
 * camelCase modifiers renamed to their snake case mapping parameters, a field
 * declared twice folded into the first one's `fields`.
 */
final class Grammar
{
    /**
     * @return array<string, mixed>
     */
    public function compile(Blueprint $blueprint): array
    {
        $body = [
            'mappings' => [...['properties' => $this->properties($blueprint)], ...$blueprint->getMeta()],
        ];

        if (($settings = $blueprint->getIndexSettings()) !== []) {
            $body['settings'] = $settings;
        }

        return $body;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function properties(Blueprint $blueprint): array
    {
        $properties = [];

        foreach ($blueprint->getColumns() as $definition) {
            $column = $this->modify($blueprint, $definition->getAttributes());
            $field = Str::snake((string) $column['name']);
            unset($column['name']);

            if (! empty($properties[$field])) {
                $type = $column['type'];

                foreach ($column as $key => $value) {
                    $properties[$field]['fields'][$type][$key] = $value;
                }

                continue;
            }

            foreach ($column as $key => $value) {
                $properties[$field][$key] = $value;
            }
        }

        return $properties;
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for a malformed boost, dynamic, format or text null_value
     */
    private function modify(Blueprint $blueprint, array $column): array
    {
        if (isset($column['boost']) && ! is_numeric($column['boost'])) {
            throw new InvalidArgumentException('Boost modifier must be numeric', 400);
        }

        if (isset($column['dynamic']) && ! is_bool($column['dynamic'])) {
            throw new InvalidArgumentException('Dynamic modifier must be a boolean', 400);
        }

        foreach (['fields', 'properties'] as $key) {
            if (($column[$key] ?? null) instanceof Closure) {
                $column[$key]($child = $blueprint->child());
                $column[$key] = $this->properties($child);
            }
        }

        if (isset($column['format']) && ! is_string($column['format'])) {
            throw new InvalidArgumentException('Format modifier must be a string', 400);
        }

        if (isset($column['nullValue']) && $column['type'] === 'text') {
            throw new InvalidArgumentException('text fields can\'t have a nullValue', 400);
        }

        // Same order as pdphilip, so the renamed keys land in the same place.
        foreach ([
            'indexField' => 'index',
            'nullValue' => 'null_value',
            'copyTo' => 'copy_to',
            'searchAnalyzer' => 'search_analyzer',
            'searchQuoteAnalyzer' => 'search_quote_analyzer',
            'docValues' => 'doc_values',
        ] as $from => $to) {
            if (array_key_exists($from, $column)) {
                $column[$to] = $column[$from];
                unset($column[$from]);
            }
        }

        return $column;
    }
}
