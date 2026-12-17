<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client\Namespaces;

use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\Endpoint;
use Fledge\Elasticsearch\Client\EsqlAsyncQuery;
use Fledge\Elasticsearch\Client\EsqlResult;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Esql\Builder;

use function Fledge\Async\async;

/**
 * The ES|QL endpoints (`/_query`, `/_query/async`); every endpoint has an `*Async()` twin.
 *
 * Named params (`['status' => 'live']`) are sent in ES|QL's named form, one
 * object per param (`[{"status": "live"}]`), and bind to `?status` in the
 * query; a list is sent as is for positional `?` params. Values are never
 * interpolated into the query string.
 */
final readonly class Esql extends Namespaced
{
    /**
     * Options sent in the body of a synchronous query.
     */
    private const array BODY_OPTIONS = [
        'columnar', 'locale', 'filter', 'profile', 'include_ccs_metadata', 'include_execution_metadata',
        'time_zone', 'settings', 'tables',
    ];

    /**
     * Options sent in the body of an async submit.
     */
    private const array ASYNC_BODY_OPTIONS = [
        ...self::BODY_OPTIONS, 'wait_for_completion_timeout', 'keep_alive', 'keep_on_completion',
    ];

    /**
     * Options sent in the query string.
     */
    private const array QUERY_OPTIONS = ['format', 'delimiter', 'drop_null_columns', 'allow_partial_results'];

    /**
     * Start a fluent ES|QL query on these indices, without a model.
     *
     * @param  string|list<string>  $index
     */
    public function from(string|array $index): Builder
    {
        return (new Builder($this->client))->from($index);
    }

    /**
     * Run an ES|QL query (`POST /_query`).
     *
     * @param  array<array-key, mixed>  $params  named (`['status' => 'live']`) or positional values
     * @param  array<string, mixed>  $options  columnar, locale, filter, profile, include_ccs_metadata, time_zone; format, delimiter, drop_null_columns
     *
     * @throws \InvalidArgumentException for a non-JSON `format`
     */
    public function query(string $query, array $params = [], array $options = []): EsqlResult
    {
        self::assertJsonFormat($options);

        $response = $this->client->request(
            HttpMethod::Post,
            Endpoint::path('_query'),
            Endpoint::query($options, self::QUERY_OPTIONS),
            $this->body($query, $params, $options, self::BODY_OPTIONS),
            readOnly: true,
        );

        return new EsqlResult($response, columnar: (bool) ($options['columnar'] ?? false));
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @param  array<string, mixed>  $options
     * @return Future<EsqlResult>
     */
    public function queryAsync(string $query, array $params = [], array $options = []): Future
    {
        return async($this->query(...), $query, $params, $options);
    }

    /**
     * Submit an async ES|QL query (`POST /_query/async`); poll it with the returned handle's `wait()`.
     *
     * @param  array<array-key, mixed>  $params
     * @param  array<string, mixed>  $options  as query(), plus wait_for_completion_timeout, keep_alive, keep_on_completion
     *
     * @throws \InvalidArgumentException for a non-JSON `format`
     */
    public function submit(string $query, array $params = [], array $options = []): EsqlAsyncQuery
    {
        self::assertJsonFormat($options);

        $columnar = (bool) ($options['columnar'] ?? false);

        $response = $this->client->request(
            HttpMethod::Post,
            Endpoint::path('_query', 'async'),
            Endpoint::query($options, self::QUERY_OPTIONS),
            $this->body($query, $params, $options, self::ASYNC_BODY_OPTIONS),
        );

        return new EsqlAsyncQuery($this->client, new EsqlResult($response, $columnar), $columnar);
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @param  array<string, mixed>  $options
     * @return Future<EsqlAsyncQuery>
     */
    public function submitAsync(string $query, array $params = [], array $options = []): Future
    {
        return async($this->submit(...), $query, $params, $options);
    }

    /**
     * Get the status or result of an async query (`GET /_query/async/{id}`).
     *
     * @param  array<string, mixed>  $options  wait_for_completion_timeout, keep_alive, drop_null_columns, format, delimiter
     */
    public function getAsyncQuery(string $id, array $options = []): Response
    {
        return $this->client->request(
            HttpMethod::Get,
            Endpoint::path('_query', 'async', $id),
            Endpoint::query($options, [
                'wait_for_completion_timeout', 'keep_alive', 'drop_null_columns', 'format', 'delimiter',
            ]),
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return Future<Response>
     */
    public function getAsyncQueryAsync(string $id, array $options = []): Future
    {
        return async($this->getAsyncQuery(...), $id, $options);
    }

    /**
     * Stop a running async query and return what it found so far (`POST /_query/async/{id}/stop`).
     *
     * @param  array<string, mixed>  $options  drop_null_columns
     */
    public function stopAsyncQuery(string $id, array $options = []): Response
    {
        return $this->client->request(
            HttpMethod::Post,
            Endpoint::path('_query', 'async', $id, 'stop'),
            Endpoint::query($options, ['drop_null_columns']),
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return Future<Response>
     */
    public function stopAsyncQueryAsync(string $id, array $options = []): Future
    {
        return async($this->stopAsyncQuery(...), $id, $options);
    }

    /**
     * Delete an async query and its stored result (`DELETE /_query/async/{id}`).
     */
    public function deleteAsyncQuery(string $id): Response
    {
        return $this->client->request(
            HttpMethod::Delete,
            Endpoint::path('_query', 'async', $id),
        );
    }

    /**
     * @return Future<Response>
     */
    public function deleteAsyncQueryAsync(string $id): Future
    {
        return async($this->deleteAsyncQuery(...), $id);
    }

    /**
     * EsqlResult reads JSON only, so csv, tsv, txt and the binary formats are refused.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws \InvalidArgumentException
     */
    private static function assertJsonFormat(array $options): void
    {
        $format = $options['format'] ?? null;

        if ($format !== null && strtolower((string) $format) !== 'json') {
            throw new \InvalidArgumentException(sprintf('The ES|QL format [%s] is not supported, only json can be read as rows. Use request() for other formats.', $format));
        }
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @param  array<string, mixed>  $options
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function body(string $query, array $params, array $options, array $keys): array
    {
        $body = ['query' => $query];

        if ($params !== []) {
            $body['params'] = self::params($params);
        }

        foreach ($keys as $key) {
            if (isset($options[$key])) {
                $body[$key] = $options[$key];
            }
        }

        return $body;
    }

    /**
     * Named params become one object each (`[{"status": "live"}]`); a list passes through.
     *
     * @param  array<array-key, mixed>  $params
     * @return list<mixed>
     */
    private static function params(array $params): array
    {
        if (array_is_list($params)) {
            return $params;
        }

        return array_map(
            static fn (mixed $value, int|string $name): mixed => is_string($name) ? [$name => $value] : $value,
            $params,
            array_keys($params),
        );
    }
}
