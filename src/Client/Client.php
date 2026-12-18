<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Closure;
use Fledge\Async\Future;
use Fledge\Elasticsearch\Client\Concerns\HasEndpoints;
use Fledge\Elasticsearch\Client\Exceptions\ClientResponseException;
use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;
use Fledge\Elasticsearch\Client\Exceptions\ResponseException;
use Fledge\Elasticsearch\Client\Exceptions\ServerResponseException;
use Fledge\Elasticsearch\Testing\FakeTransport;
use Fledge\Elasticsearch\Transport\HttpTransport;
use Fledge\Elasticsearch\Transport\Ndjson;
use Fledge\Elasticsearch\Transport\Request;
use Fledge\Elasticsearch\Transport\Transport;
use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;

use function Fledge\Async\async;
use function Fledge\Async\Future\await;

/**
 * A thin, fiber-aware Elasticsearch client with the elasticsearch-php call
 * shape: `$client->search(['index' => ..., 'body' => ...])` returns a
 * Response, a 4xx throws ClientResponseException and a 5xx
 * ServerResponseException (code = status, message = "<status> <reason>:
 * <body>"). HEAD requests never throw; read them with asBool().
 *
 * Every endpoint has an `*Async()` twin returning a Future<Response>; start
 * several and await them, or hand closures to concurrently().
 *
 * withTimeout() gives a client for the same transport (and connection pool)
 * whose requests use their own timeout instead of the configured one:
 * `$client->withTimeout(3)->searchAsync(...)`, `$client->withTimeout(120)->bulk(...)`.
 */
final class Client
{
    use HasEndpoints;

    public const string JSON = 'application/vnd.elasticsearch+json; compatible-with=9';

    public const string NDJSON = 'application/vnd.elasticsearch+x-ndjson; compatible-with=9';

    /**
     * The JSON flags of elasticsearch-php's serializer, so bodies stay byte-identical.
     */
    public const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @param  float|null  $timeout  Seconds per request for this client (0 for no limit); null uses the transport's.
     */
    public function __construct(
        public readonly Transport $transport,
        public readonly ?float $timeout = null,
    ) {
        if ($timeout !== null && (! is_finite($timeout) || $timeout < 0)) {
            throw new \InvalidArgumentException('A request timeout must be a finite number of seconds, 0 or more');
        }
    }

    /**
     * This client with its own per-request timeout, on the same transport and
     * connection pool: every request it sends (sync, *Async(), namespaces,
     * msearch, bulk, the bulk window) is cut off and its socket closed after
     * $seconds, whether that is shorter or longer than the configured timeout.
     * 0 means no limit, null restores the configured timeout. The timeout is
     * a client option and is never sent to Elasticsearch; to bound the work
     * on the server too, pass the endpoint's own `timeout` param as well.
     */
    public function withTimeout(?float $seconds): self
    {
        return new self($this->transport, $seconds);
    }

    /**
     * A client from a pdphilip-shaped connection config (`hosts`, `auth_type`,
     * `username`, `password`, `api_key`, `api_id`, `cloud_id`, `ssl_cert`,
     * `ssl.*`, `options.*`); see ClientBuilder::fromConfig().
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        return ClientBuilder::fromConfig($config)->build();
    }

    /**
     * A client on a fresh FakeTransport, for tests; reach the fake through
     * faked() or `$client->transport`.
     */
    public static function fake(): self
    {
        return new FakeTransport()->client;
    }

    /**
     * The FakeTransport behind a client made by fake().
     *
     * @throws \LogicException when the client does not use a FakeTransport
     */
    public function faked(): FakeTransport
    {
        return $this->transport instanceof FakeTransport
            ? $this->transport
            : throw new \LogicException('This client does not use a FakeTransport.');
    }

    public static function builder(): ClientBuilder
    {
        return new ClientBuilder;
    }

    /**
     * Send any request. Query values are converted like endpoint params
     * (booleans, lists, enums); an array or object body (stdClass,
     * JsonSerializable) is JSON encoded as elasticsearch-php does, an Ndjson body
     * is streamed as NDJSON, a string is sent as is. With $sink the response
     * body is streamed into that file instead of memory. $readOnly marks a
     * POST or PUT that only reads, so the transport may resend it after a
     * network failure; null derives it from the path (Request::READ_ONLY_ENDPOINTS).
     *
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>|object|string|null  $body  An Ndjson, or JSON as array, object or string.
     *
     * @throws ClientResponseException on a 4xx status (not for HEAD)
     * @throws ServerResponseException on a 5xx status (not for HEAD)
     */
    public function request(HttpMethod $method, string $path, array $query = [], array|object|string|null $body = null, ?string $sink = null, ?bool $readOnly = null): Response
    {
        $headers = ['Accept' => self::JSON];

        if ($body instanceof Ndjson) {
            $headers['Content-Type'] = self::NDJSON;
        } elseif ((is_array($body) && $body !== []) || is_object($body)) {
            $body = json_encode($body, self::JSON_FLAGS);
            $headers['Content-Type'] = self::JSON;
        } elseif (is_string($body) && $body !== '') {
            $headers['Content-Type'] = self::JSON;
        } else {
            $body = null;
        }

        $response = $this->transport->send(new Request(
            $method,
            str_starts_with($path, '/') ? $path : '/'.$path,
            array_map(Endpoint::value(...), array_filter($query, static fn (mixed $value): bool => $value !== null)),
            $body,
            $headers,
            $sink,
            $readOnly,
            $this->timeout,
        ));

        if ($method !== HttpMethod::Head && $response->statusCode >= 400) {
            throw ResponseException::fromResponse($response);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>|object|string|null  $body  An Ndjson, or JSON as array, object or string.
     * @return Future<Response>
     */
    public function requestAsync(HttpMethod $method, string $path, array $query = [], array|object|string|null $body = null, ?string $sink = null, ?bool $readOnly = null): Future
    {
        return async($this->request(...), $method, $path, $query, $body, $sink, $readOnly);
    }

    /**
     * Run a search (`GET|POST /{index}/_search`).
     *
     * This is the pattern every typed endpoint follows:
     *  1. Endpoint::required($params, ...) for required params (MissingParameterException);
     *  2. Endpoint::path(...) for the URL, optional parts as `$params['x'] ?? null`;
     *  3. Endpoint::query($params, [...]) with the endpoint's query keys from elasticsearch-php v9;
     *  4. `$params['body']` passed through as the body (wrap NDJSON endpoints in Ndjson::from());
     *     read-only endpoints add `readOnly: true` so the transport may retry them after a send;
     *  5. an `*Async()` twin: `return async($this->search(...), $params);`.
     * Namespaced endpoints (indices(), tasks(), ...) do the same through $client->request().
     *
     * @param  array<string, mixed>  $params  `index`, `body`, and query params such as `_source_includes`, `timeout`, `scroll`.
     */
    public function search(array $params = []): Response
    {
        $body = $params['body'] ?? null;

        return $this->request(
            HttpMethod::forBody($body),
            Endpoint::path($params['index'] ?? null, '_search'),
            Endpoint::query($params, [
                'analyzer', 'analyze_wildcard', 'ccs_minimize_roundtrips', 'default_operator', 'df', 'explain',
                'stored_fields', 'docvalue_fields', 'from', 'force_synthetic_source', 'ignore_unavailable',
                'ignore_throttled', 'allow_no_indices', 'expand_wildcards', 'lenient', 'preference', 'q', 'routing',
                'scroll', 'search_type', 'size', 'sort', '_source', '_source_excludes', '_source_includes',
                '_source_exclude_vectors', 'terminate_after', 'stats', 'suggest_field', 'suggest_mode', 'suggest_size',
                'suggest_text', 'timeout', 'track_scores', 'track_total_hits', 'allow_partial_search_results',
                'typed_keys', 'version', 'seq_no_primary_term', 'request_cache', 'batched_reduce_size',
                'max_concurrent_shard_requests', 'pre_filter_shard_size', 'rest_total_hits_as_int',
                'include_named_queries_score',
            ]),
            $body,
            readOnly: true,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function searchAsync(array $params = []): Future
    {
        return async($this->search(...), $params);
    }

    /**
     * Send a bulk body (`POST /{index}/_bulk`) as streamed NDJSON. The body is
     * a list of action and source lines (arrays, or encoded strings), an
     * encoded NDJSON string, or an Ndjson (for example Ndjson::fromFile()).
     *
     * @param  array<string, mixed>  $params  `body` (required), `index`, and query params such as `refresh`, `pipeline`, `timeout`.
     *
     * @throws MissingParameterException without a body
     */
    public function bulk(array $params): Response
    {
        Endpoint::required($params, 'body');

        return $this->request(
            HttpMethod::Post,
            Endpoint::path($params['index'] ?? null, '_bulk'),
            Endpoint::query($params, [
                'wait_for_active_shards', 'refresh', 'routing', 'timeout', '_source', '_source_excludes',
                '_source_includes', 'pipeline', 'require_alias', 'require_data_stream', 'list_executed_pipelines',
                'include_source_on_error',
            ]),
            Ndjson::from($params['body']),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Future<Response>
     */
    public function bulkAsync(array $params): Future
    {
        return async($this->bulk(...), $params);
    }

    /**
     * Run closures concurrently, each in its own fiber, and return their
     * results in argument order (keys preserved). A closure may return a
     * Future (e.g. `fn () => $client->searchAsync(...)`), which is awaited.
     * The first failure is rethrown.
     *
     * @template T
     *
     * @param  callable(): (T|Future<T>)  ...$calls
     * @return array<array-key, T>
     */
    public static function concurrently(callable ...$calls): array
    {
        $futures = array_map(
            static fn (callable $call): Future => async(static function () use ($call): mixed {
                $result = $call();

                return $result instanceof Future ? $result->await() : $result;
            }),
            $calls,
        );

        $settled = await($futures);
        $ordered = [];

        foreach (array_keys($futures) as $key) {
            $ordered[$key] = $settled[$key];
        }

        return $ordered;
    }

    /**
     * A bulk sender keeping up to $inFlight `_bulk` requests in flight per
     * node, on this client's connection pool. Size the transport's
     * connectionsPerHost at least as large, or requests queue for sockets.
     *
     * @param  (Closure(Response, int): void)|null  $onResponse  Called per completed bulk with its send sequence;
     *                                                           responses are then not kept for flush().
     * @param  LoggerInterface|null  $logger  Logs failures of a window dropped without flush(); defaults to
     *                                        the Laravel logger when a container is running.
     */
    public function bulkWindow(int $inFlight = 4, ?Closure $onResponse = null, ?LoggerInterface $logger = null): BulkWindow
    {
        $nodes = $this->transport instanceof HttpTransport ? max(1, $this->transport->pool->count()) : 1;

        return new BulkWindow($this, $inFlight * $nodes, $onResponse, $logger ?? self::appLogger());
    }

    private static function appLogger(): ?LoggerInterface
    {
        if (! class_exists(Container::class) || ! Container::getInstance()->bound('log')) {
            return null;
        }

        return Container::getInstance()->make('log');
    }
}
