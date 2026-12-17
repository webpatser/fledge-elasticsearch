<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Laravel;

use Closure;
use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Endpoint;
use Fledge\Elasticsearch\Client\Exceptions\ClientResponseException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Laravel\Exceptions\BulkInsertQueryException;
use Fledge\Elasticsearch\Query\Builder;
use Fledge\Elasticsearch\Query\Compiler;
use Fledge\Elasticsearch\Query\Processor;
use Fledge\Elasticsearch\Schema\Blueprint;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection as BaseConnection;
use Illuminate\Database\QueryException;

use function Illuminate\Support\enum_value;

/**
 * The `elasticsearch` database driver: a Laravel connection that carries a
 * Client instead of a PDO handle.
 *
 * Config (see ConnectionFactory for the client keys): `index_prefix` is the
 * table prefix, `default_limit` (or `options.default_limit`, default 1000) the
 * size of a query without a limit, `options.allow_id_sort` whether `_id` may
 * be sorted on.
 *
 * Every request made through the connection (insert() today, the query
 * builder later) goes through run(), so it fires QueryExecuted, lands in the
 * query log, and a client error is rethrown as a QueryException with the
 * client exception as its previous. Retries on network failures are the
 * transport's job, so the connection never reconnects and retries itself.
 */
final class Connection extends BaseConnection
{
    public const int DEFAULT_LIMIT = 1000;

    /**
     * Size of a query that sets no limit.
     */
    public protected(set) int $defaultLimit = self::DEFAULT_LIMIT;

    /**
     * Whether the query builder may sort on `_id`.
     */
    public protected(set) bool $allowIdSort = false;

    /**
     * `track_total_hits` for every search (`options.track_total_hits`), or null to leave it out.
     */
    public protected(set) bool|int|null $trackTotalHits = null;

    /**
     * Use fields as given instead of resolving text fields to a keyword
     * subfield from the index mapping (`options.bypass_map_validation`).
     */
    public protected(set) bool $bypassMapValidation = false;

    /**
     * Flattened field mappings (field => type) per index, fetched once per process.
     *
     * @var array<string, array<string, string>>
     */
    protected array $fieldMappings = [];

    /**
     * Create a missing index and rerun the request (`options.auto_create_index`, default on), as pdphilip.
     */
    public protected(set) bool $autoCreateIndex = true;

    /**
     * Mapping definitions per full index name, used when auto_create_index creates an index.
     *
     * @var array<string, Closure(Blueprint): void>
     */
    protected array $indexMappingDefinitions = [];

    protected Client $client;

    /**
     * @param  array<string, mixed>  $config  A `config/database.php` connection block, with `name`.
     * @param  Client|null  $client  Use this client instead of building one from $config.
     *
     * @throws \InvalidArgumentException for an invalid auth_type, or a missing cloud_id or hosts
     */
    public function __construct(array $config, ?Client $client = null)
    {
        $prefix = $config['index_prefix'] ?? '';

        parent::__construct(
            static fn (): never => throw new \LogicException('An Elasticsearch connection has no PDO handle; use getClient().'),
            '',
            is_string($prefix) ? $prefix : '',
            $config,
        );

        $this->client = $client ?? ConnectionFactory::client($config);

        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        $limit = $config['default_limit'] ?? $options['default_limit'] ?? null;

        if (is_numeric($limit) && (int) $limit > 0) {
            $this->defaultLimit = (int) $limit;
        }

        $this->allowIdSort = (bool) ($options['allow_id_sort'] ?? false);

        $this->bypassMapValidation = (bool) ($options['bypass_map_validation'] ?? false);

        $this->autoCreateIndex = (bool) ($options['auto_create_index'] ?? true);

        $track = $options['track_total_hits'] ?? null;
        $this->trackTotalHits = is_bool($track) || is_int($track) ? $track : null;
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    public function setClient(Client $client): static
    {
        $this->client = $client;

        return $this;
    }

    public function getIndexPrefix(): string
    {
        return $this->getTablePrefix();
    }

    public function setIndexPrefix(?string $prefix): static
    {
        return $this->setTablePrefix($prefix ?? '');
    }

    /**
     * The index manager behind the `Schema` facade.
     *
     * @return \Fledge\Elasticsearch\Schema\Builder
     */
    public function getSchemaBuilder() // @phpstan-ignore method.childReturnType (an index builder, not a SQL one)
    {
        return new \Fledge\Elasticsearch\Schema\Builder($this);
    }

    public function getDefaultLimit(): int
    {
        return $this->defaultLimit;
    }

    public function getDriverName(): string
    {
        return 'elasticsearch';
    }

    public function getDriverTitle(): string
    {
        return 'Elasticsearch';
    }

    /**
     * The cluster's version number, from `GET /`.
     */
    public function getServerVersion(): string
    {
        $version = $this->client->request(HttpMethod::Get, '/')->asArray()['version'] ?? null;

        return is_array($version) && is_string($version['number'] ?? null) ? $version['number'] : '';
    }

    /**
     * A new query builder. Extension point for the Eloquent layer, which
     * supplies the grammar and processor through getDefaultQueryGrammar() and
     * getDefaultPostProcessor().
     */
    public function query(): Builder
    {
        return new Builder($this, $this->getQueryGrammar(), $this->getPostProcessor());
    }

    /**
     * @param  Closure|\Illuminate\Database\Query\Builder|Expression|\UnitEnum|string  $table
     * @param  string|null  $as
     */
    public function table($table, $as = null): Builder
    {
        return $this->query()->from(enum_value($table), $as);
    }

    /**
     * Send compiled bulk params (`body` with action and source lines, plus
     * `index`, `refresh`, `pipeline` and other `_bulk` query params) to
     * `POST /{index}/_bulk` and return the response.
     *
     * With item errors (`errors: true`) it throws BulkInsertQueryException,
     * unless $continueWithErrors is set: then the caller reads the per-item
     * results (fulmo does this for `op_type: create` version conflicts).
     *
     * @param  array<string, mixed>  $query  Params for Client::bulk().
     * @param  array<array-key, mixed>  $bindings  Unused; Elasticsearch has no bindings.
     *
     * @throws BulkInsertQueryException when items failed and $continueWithErrors is false
     * @throws QueryException when the request failed
     */
    public function insert($query, $bindings = [], bool $continueWithErrors = false): Response // @phpstan-ignore method.childParameterType, method.childParameterType, method.childReturnType, method.childReturnType (bulk params in, Response out, as pdphilip)
    {
        $response = $this->execute(
            sprintf('POST %s%s', Endpoint::path($query['index'] ?? null, '_bulk'), self::lineCount($query['body'] ?? null)),
            function () use ($query): Response {
                if ($this->pretending()) {
                    return Response::json(['took' => 0, 'errors' => false, 'items' => []]);
                }

                $response = $this->client->bulk($query);

                $this->recordsHaveBeenModified();

                return $response;
            },
            self::indexOf($query),
        );

        if (! $continueWithErrors && ($response->asArray()['errors'] ?? false) === true) {
            throw new BulkInsertQueryException($response);
        }

        return $response;
    }

    /**
     * The field types of $index (`GET /{index}/_mapping/field/*`, first index
     * of the response), flattened with multi-fields as `field.sub` and sorted
     * by name, as pdphilip's getFieldsMapping(). Cached per index; null while
     * pretending.
     *
     * @return array<string, string>|null
     *
     * @throws QueryException
     */
    public function fieldMapping(string $index): ?array
    {
        if (isset($this->fieldMappings[$index])) {
            return $this->fieldMappings[$index];
        }

        if ($this->pretending()) {
            return null;
        }

        $response = $this->execute(
            'GET '.Endpoint::path($index, '_mapping', 'field', '*'),
            fn (): array => $this->client->indices()->getFieldMapping(['index' => $index, 'fields' => '*'])->asArray(),
        );

        return $this->fieldMappings[$index] = self::flattenFieldMapping($response);
    }

    /**
     * Drop cached field mappings (all, or one index), after a mapping change.
     */
    public function forgetFieldMappings(?string $index = null): static
    {
        if ($index === null) {
            $this->fieldMappings = [];
        } else {
            unset($this->fieldMappings[$index]);
        }

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $response
     * @return array<string, string>
     */
    private static function flattenFieldMapping(array $response): array
    {
        $first = reset($response);
        $fields = [];

        foreach (is_array($first) && is_array($first['mappings'] ?? null) ? $first['mappings'] : [] as $key => $item) {
            foreach (is_array($item) && is_array($item['mapping'] ?? null) ? $item['mapping'] : [] as $details) {
                if (! is_array($details)) {
                    continue;
                }

                if (is_string($details['type'] ?? null)) {
                    $fields[(string) $key] = $details['type'];
                }

                foreach (is_array($details['fields'] ?? null) ? $details['fields'] : [] as $sub => $subDetails) {
                    if (is_array($subDetails) && is_string($subDetails['type'] ?? null)) {
                        $fields[$key.'.'.$sub] = $subDetails['type'];
                    }
                }
            }
        }

        ksort($fields);

        return $fields;
    }

    /**
     * Run search params (Client::search()) and return the response.
     *
     * @param  array<string, mixed>  $query  Search params, as Compiler::searchParams() builds them.
     * @param  array<array-key, mixed>  $bindings  Unused.
     * @param  bool  $useReadPdo  Unused.
     * @param  array<array-key, mixed>  $fetchUsing  Unused.
     *
     * @throws QueryException
     */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Response // @phpstan-ignore method.childParameterType, method.childParameterType, method.childReturnType, method.childReturnType (search params in, Response out, as pdphilip)
    {
        return $this->execute(
            self::describe('_search', $query),
            fn (): Response => $this->pretending()
                ? Response::json(['took' => 0, 'timed_out' => false, 'hits' => ['total' => ['value' => 0, 'relation' => 'eq'], 'hits' => []]])
                : $this->client->search($query),
            self::indexOf($query),
        );
    }

    /**
     * Run count params (Client::count()) and return the count.
     *
     * @param  array<string, mixed>  $query
     *
     * @throws QueryException
     */
    public function count(array $query): int
    {
        return $this->execute(
            self::describe('_count', $query),
            fn (): int => $this->pretending() ? 0 : (int) ($this->client->count($query)->asArray()['count'] ?? 0),
        );
    }

    /**
     * Run `_update_by_query` params and return the response.
     *
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>  $bindings  Unused.
     *
     * @throws QueryException
     */
    public function update($query, $bindings = []): Response // @phpstan-ignore method.childParameterType, method.childParameterType, method.childReturnType, method.childReturnType (by-query params in, Response out)
    {
        return $this->write('_update_by_query', $query, fn (): Response => $this->client->updateByQuery($query), ['updated' => 0]);
    }

    /**
     * Run `_delete_by_query` params and return the response.
     *
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>  $bindings  Unused.
     *
     * @throws QueryException
     */
    public function delete($query, $bindings = []): Response // @phpstan-ignore method.childParameterType, method.childParameterType, method.childReturnType, method.childReturnType (by-query params in, Response out)
    {
        return $this->write('_delete_by_query', $query, fn (): Response => $this->client->deleteByQuery($query), ['deleted' => 0]);
    }

    /**
     * Open a point in time (`index`, `keep_alive`) and return its id.
     *
     * @param  array<string, mixed>  $query
     *
     * @throws QueryException
     */
    public function openPit(array $query): string
    {
        return $this->execute(
            self::describe('_pit', $query),
            function () use ($query): string {
                $id = $this->pretending() ? '' : ($this->client->openPointInTime($query)->asArray()['id'] ?? '');

                return is_string($id) ? $id : '';
            },
        );
    }

    /**
     * Close a point in time (`body.id`).
     *
     * @param  array<string, mixed>  $query
     *
     * @throws QueryException
     */
    public function closePit(array $query): bool
    {
        return $this->execute(
            'DELETE /_pit',
            fn (): bool => $this->pretending() || ($this->client->closePointInTime($query)->asArray()['succeeded'] ?? false) === true,
        );
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  Closure(): Response  $send
     * @param  array<string, mixed>  $pretend
     */
    private function write(string $endpoint, array $query, Closure $send, array $pretend): Response
    {
        return $this->execute(self::describe($endpoint, $query), function () use ($send, $pretend): Response {
            if ($this->pretending()) {
                return Response::json($pretend);
            }

            $response = $send();

            $this->recordsHaveBeenModified();

            return $response;
        }, self::indexOf($query));
    }

    /**
     * The query log line for a request: `POST /{index}/{endpoint} {body}`.
     *
     * @param  array<string, mixed>  $query
     */
    private static function describe(string $endpoint, array $query): string
    {
        $index = $query['index'] ?? null;
        $line = 'POST '.Endpoint::path(is_string($index) ? $index : null, $endpoint);

        return isset($query['body']) ? $line.' '.json_encode($query['body'], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE) : $line;
    }

    #[\Override]
    protected function getDefaultQueryGrammar(): Compiler
    {
        return new Compiler($this);
    }

    #[\Override]
    protected function getDefaultPostProcessor(): Processor
    {
        return new Processor;
    }

    /**
     * Run a client call through the connection: QueryExecuted, the query log,
     * and failures as QueryException. $description stands in for the SQL.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws QueryException
     */
    protected function execute(string $description, Closure $callback, ?string $index = null): mixed
    {
        return $this->run($description, [], function () use ($callback, $index): mixed {
            try {
                return $callback();
            } catch (ClientResponseException $e) {
                if ($index !== null && $this->shouldAutoCreateIndex($e, $index)) {
                    return $callback();
                }

                throw $e;
            }
        });
    }

    /**
     * Register a mapping definition for auto_create_index: a query on this
     * missing index creates it with this mapping instead of an empty one.
     *
     * @param  Closure(Blueprint): void  $definition
     */
    public function registerMappingDefinition(string $index, Closure $definition): void
    {
        $this->indexMappingDefinitions[$index] = $definition;
    }

    /**
     * pdphilip's auto_create_index: on a 404 `index_not_found_exception`
     * for a request with an index, create that index (with its registered
     * mapping definition, else empty) and report whether to rerun.
     */
    private function shouldAutoCreateIndex(ClientResponseException $e, string $index): bool
    {
        if (! $this->autoCreateIndex || $e->getCode() !== 404) {
            return false;
        }

        $error = $e->getResponse()->asArray()['error'] ?? null;

        if (! is_array($error) || ($error['type'] ?? '') !== 'index_not_found_exception') {
            return false;
        }

        try {
            $definition = $this->indexMappingDefinitions[$index] ?? null;

            if ($definition !== null) {
                $this->getSchemaBuilder()->create($index, $definition);
            } else {
                $this->client->indices()->create(['index' => $index, 'body' => []]);
            }

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @param  array<array-key, mixed>  $query
     */
    private static function indexOf(array $query): ?string
    {
        $index = $query['index'] ?? null;

        return is_string($index) && $index !== '' ? $index : null;
    }

    /**
     * Elasticsearch has no session to lose: the transport retries network
     * failures on other nodes, so a failed request is never re-run here.
     */
    #[\Override]
    protected function causedByLostConnection(\Throwable $e)
    {
        return false;
    }

    /**
     * The HTTP pool keeps its keep-alive sockets; there is nothing to close.
     */
    #[\Override]
    public function disconnect()
    {
        //
    }

    private static function lineCount(mixed $body): string
    {
        return is_array($body) ? ' ['.count($body).' lines]' : '';
    }
}
