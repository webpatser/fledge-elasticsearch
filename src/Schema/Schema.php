<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Schema;

use Fledge\Elasticsearch\Laravel\Connection;

/**
 * Facade-style entry to the schema Builder of the `elasticsearch` connection.
 * `Schema::on('other')` picks another connection.
 *
 * @method static Builder overridePrefix(string $value)
 * @method static bool hasTable(string $table)
 * @method static bool indexExists(string $index)
 * @method static void create(string $table, ?\Closure $callback = null)
 * @method static void createIfNotExists(string $table, ?\Closure $callback = null)
 * @method static void table(string $table, \Closure $callback)
 * @method static void modify(string $table, \Closure $callback)
 * @method static void drop(string $table)
 * @method static void dropIfExists(string $table)
 * @method static void delete(string $index)
 * @method static void deleteIfExists(string $index)
 * @method static array<string, mixed> compileMapping(\Closure $callback)
 */
final class Schema
{
    public const string DEFAULT_CONNECTION = 'elasticsearch';

    public static function on(string $name): Builder
    {
        return self::connection($name);
    }

    /**
     * @throws \LogicException when the connection is not an elasticsearch one
     */
    public static function connection(?string $name = null): Builder
    {
        $connection = app('db')->connection($name ?? self::DEFAULT_CONNECTION);

        if (! $connection instanceof Connection) {
            throw new \LogicException(sprintf('Connection [%s] is not an elasticsearch connection.', $name ?? self::DEFAULT_CONNECTION));
        }

        return $connection->getSchemaBuilder();
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        return self::connection()->$method(...$arguments);
    }
}
