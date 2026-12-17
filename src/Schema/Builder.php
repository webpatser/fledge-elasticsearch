<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Schema;

use Closure;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Laravel\Connection;

/**
 * Index management behind the `Schema` facade. Table names are index names,
 * with the connection's index prefix attached once.
 */
final class Builder
{
    private readonly Grammar $grammar;

    public function __construct(private readonly Connection $connection)
    {
        $this->grammar = new Grammar;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function overridePrefix(string $value): self
    {
        $this->connection->setIndexPrefix($value);

        return $this;
    }

    public function hasTable(string $table): bool
    {
        return $this->connection->getClient()->indices()->exists(['index' => $this->prefixed($table)])->asBool();
    }

    public function indexExists(string $index): bool
    {
        return $this->hasTable($index);
    }

    /**
     * Create the index, and its alias when the blueprint names one.
     */
    public function create(string $table, ?Closure $callback = null): void
    {
        $blueprint = $this->blueprint($table, $callback);
        $this->createIndex($blueprint);

        $alias = $blueprint->getAlias();
        $client = $this->connection->getClient();

        if ($alias !== $blueprint->getIndex() && ! $client->request(HttpMethod::Head, '/_alias/'.rawurlencode($alias))->asBool()) {
            $client->request(HttpMethod::Put, '/'.rawurlencode($blueprint->getIndex()).'/_alias/'.rawurlencode($alias));
        }
    }

    public function createIfNotExists(string $table, ?Closure $callback = null): void
    {
        $blueprint = $this->blueprint($table, $callback);

        if (! $this->hasTable($table)) {
            $this->createIndex($blueprint);
        }
    }

    /**
     * Add fields to an existing index. Settings are applied with the index
     * closed, then it is opened again.
     */
    public function table(string $table, Closure $callback): void
    {
        $blueprint = $this->blueprint($table, $callback);
        $body = $this->grammar->compile($blueprint);
        $index = $blueprint->getAlias();
        $indices = $this->connection->getClient()->indices();

        if (isset($body['mappings'])) {
            $indices->putMapping(['index' => $index, 'body' => ['properties' => $body['mappings']['properties']]]);
        }

        if (isset($body['settings'])) {
            $this->connection->getClient()->request(HttpMethod::Post, '/'.rawurlencode($index).'/_close');
            $indices->putSettings(['index' => $index, 'body' => ['settings' => $body['settings']]]);
            $this->connection->getClient()->request(HttpMethod::Post, '/'.rawurlencode($index).'/_open');
        }
    }

    public function modify(string $table, Closure $callback): void
    {
        $this->table($table, $callback);
    }

    /**
     * Alias of table().
     */
    public function index(string $table, Closure $callback): void
    {
        $this->table($table, $callback);
    }

    private function prefixed(string $table): string
    {
        $prefix = $this->connection->getIndexPrefix();

        return $prefix !== '' && ! str_starts_with($table, $prefix) ? $prefix.$table : $table;
    }

    public function drop(string $table): void
    {
        $this->connection->getClient()->indices()->delete(['index' => $this->prefixed($table)]);
    }

    /**
     * Like pdphilip, a failure to check or drop is swallowed: the intent is
     * "gone afterwards, or nothing to do".
     */
    public function dropIfExists(string $table): void
    {
        try {
            if ($this->hasTable($table)) {
                $this->drop($table);
            }
        } catch (\Exception) {
            //
        }
    }

    public function delete(string $index): void
    {
        $this->drop($index);
    }

    public function deleteIfExists(string $index): void
    {
        $this->dropIfExists($index);
    }

    /**
     * @throws \LogicException always; Elasticsearch has no index types
     */
    public function hasIndex(string $table, mixed $index, mixed $type = null): never
    {
        throw new \LogicException('Elasticsearch does not support index types. Please use the `hasTable` method instead.');
    }

    /**
     * The `PUT /{index}` body a callback compiles to, without sending it.
     *
     * @return array<string, mixed>
     */
    public function compileMapping(Closure $callback): array
    {
        return $this->grammar->compile($this->blueprint('_compile', $callback, prefixed: false));
    }

    private function createIndex(Blueprint $blueprint): void
    {
        $this->connection->getClient()->indices()->create([
            'index' => $blueprint->getIndex(),
            'body' => $this->grammar->compile($blueprint),
        ]);
    }

    private function blueprint(string $table, ?Closure $callback, bool $prefixed = true): Blueprint
    {
        $blueprint = new Blueprint($prefixed ? $this->prefixed($table) : $table);

        if ($callback instanceof Closure) {
            $callback($blueprint);
        }

        return $blueprint;
    }
}
