<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;

/**
 * Helpers every typed endpoint uses to turn an elasticsearch-php style params
 * array into a request: required-parameter checks, path building and the
 * split of params into query string values (the endpoint's whitelist plus the
 * common keys). `body` is never a query param; the endpoint passes it on.
 */
final class Endpoint
{
    /**
     * Query parameters every endpoint accepts.
     */
    public const array COMMON = ['pretty', 'human', 'error_trace', 'source', 'filter_path'];

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws MissingParameterException "The parameter <name> is required", as elasticsearch-php words it
     */
    public static function required(array $params, string ...$names): void
    {
        foreach ($names as $name) {
            if (! isset($params[$name])) {
                throw new MissingParameterException(sprintf('The parameter %s is required', $name));
            }
        }
    }

    /**
     * Build a path from segments: null segments are skipped, arrays become
     * comma lists, everything is URL encoded. `path($params['index'] ?? null, '_search')`
     * gives `/my-index/_search` or `/_search`.
     */
    public static function path(mixed ...$segments): string
    {
        $path = '';

        foreach ($segments as $segment) {
            if ($segment === null) {
                continue;
            }

            $path .= '/'.rawurlencode(self::value($segment));
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * Pick the endpoint's query parameters (plus COMMON) from the params,
     * converted to strings the way elasticsearch-php does.
     *
     * @param  array<string, mixed>  $params
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function query(array $params, array $keys): array
    {
        $query = [];

        foreach ([...$keys, ...self::COMMON] as $key) {
            if (isset($params[$key])) {
                $query[$key] = self::value($params[$key]);
            }
        }

        return $query;
    }

    /**
     * A query or path value as a string: booleans as `true`/`false`, flat
     * lists as comma lists, backed enums by their value.
     */
    public static function value(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof \BackedEnum => (string) $value->value,
            is_array($value) => implode(',', array_map(self::value(...), $value)),
            is_scalar($value), $value instanceof \Stringable => (string) $value,
            default => throw new \InvalidArgumentException('Cannot use a '.get_debug_type($value).' as a query or path value'),
        };
    }
}
