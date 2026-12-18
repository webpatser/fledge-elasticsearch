<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Testing;

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Transport\Ndjson;
use Fledge\Elasticsearch\Transport\Request;
use Fledge\Elasticsearch\Transport\Transport;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * A fake Transport for tests: every request is recorded (method, path, query
 * params, decoded body) and answered from a queue of responses, or with an
 * empty search result when the queue is empty. Error statuses go through the
 * real Client, so they surface as the same ClientResponseException and
 * ServerResponseException (code, message) as with the HTTP transport.
 *
 * The helper API (push, pushHits, pushDocument, pushMget, pushMissingIndex,
 * respond, hits, rejects, fails, rejectsSort, rejectsComplexQuery, timesOut,
 * requests, last, lastRequest, lastBody) matches overheid.io's FakeElasticsearch.
 *
 * respondUsing() answers from the request instead: a responder that sees the
 * recorded request (plus the decoded NDJSON `lines` of a bulk or msearch)
 * builds the response, for example a `_bulk` answer with one item per sent
 * action. Queued responses still come first; the responder answers only once
 * the queue is empty, until respondUsing(null) removes it.
 *
 * A per-request timeout (Client::withTimeout()) is accepted and not applied;
 * lastTimeout() or sent() (Request::$timeout) shows which one a request carried.
 *
 * @phpstan-type RecordedRequest array{method: string, path: string, index: string, query: array<string, mixed>, body: array<string, mixed>}
 * @phpstan-type ResponderRequest array{method: string, path: string, index: string, query: array<string, mixed>, body: array<string, mixed>, lines: list<mixed>}
 */
final class FakeTransport implements Transport
{
    /** @var list<array{status: int, body: array<array-key, mixed>}> */
    private array $queue = [];

    /** @var list<RecordedRequest> */
    private array $requests = [];

    /** @var list<Request> */
    private array $sent = [];

    /** @var (\Closure(ResponderRequest, Request): (array<array-key, mixed>|Response))|null */
    private ?\Closure $responder = null;

    public readonly Client $client;

    public function __construct()
    {
        $this->client = new Client($this);
    }

    /**
     * A faked client bound in the container (`Client::class`) and used by
     * every elasticsearch connection: those already resolved get it through
     * setClient(), later ones are built with it, so models hit the fake too.
     */
    public static function install(): self
    {
        $fake = new self;

        app()->instance(Client::class, $fake->client);

        if (app()->bound('db')) {
            $db = app('db');

            foreach ($db->getConnections() as $connection) {
                if ($connection instanceof Connection) {
                    $connection->setClient($fake->client);
                }
            }

            $db->extend('elasticsearch', static fn (array $config, string $name): Connection => new Connection(['name' => $name] + $config, $fake->client));
        }

        return $fake;
    }

    /**
     * Alias of {@see install()}, the name the V4 tests use.
     */
    public static function bind(): self
    {
        return self::install();
    }

    /**
     * Alias of {@see respond()}, the name the V4 tests use.
     *
     * @param  array<array-key, mixed>  $body
     */
    public function push(array $body, int $status = 200): self
    {
        return $this->respond($body, $status);
    }

    /**
     * Queue a search response whose hits take their `_id` from the `id` of
     * each source (V4 documents carry their own id).
     *
     * @param  list<array<string, mixed>>  $sources
     */
    public function pushHits(array $sources, ?int $total = null): self
    {
        return $this->hits($sources, $total, fn (array $source): string => (string) ($source['id'] ?? ''));
    }

    /**
     * Queue a GET-document response; null as source for a missing document (404).
     *
     * @param  array<string, mixed>|null  $source
     */
    public function pushDocument(string $index, string $id, ?array $source): self
    {
        if ($source === null) {
            return $this->respond(['_index' => $index, '_id' => $id, 'found' => false], 404);
        }

        return $this->respond(['_index' => $index, '_id' => $id, '_version' => 1, 'found' => true, '_source' => $source]);
    }

    /**
     * Queue an mget response; null as source for a missing document.
     *
     * @param  array<string|int, array<string, mixed>|null>  $documents  id => source
     */
    public function pushMget(string $index, array $documents): self
    {
        $docs = [];

        foreach ($documents as $id => $source) {
            $docs[] = $source === null
                ? ['_index' => $index, '_id' => (string) $id, 'found' => false]
                : ['_index' => $index, '_id' => (string) $id, '_version' => 1, 'found' => true, '_source' => $source];
        }

        return $this->respond(['docs' => $docs]);
    }

    /**
     * Queue the 404 Elasticsearch sends for a missing index or alias.
     */
    public function pushMissingIndex(string $index): self
    {
        return $this->respond([
            'error' => [
                'root_cause' => [['type' => 'index_not_found_exception', 'reason' => "no such index [{$index}]"]],
                'type' => 'index_not_found_exception',
                'reason' => "no such index [{$index}]",
                'index' => $index,
            ],
            'status' => 404,
        ], 404);
    }

    /**
     * Queue a search response with these `_source` documents.
     *
     * @param  list<array<string, mixed>>  $sources
     * @param  (callable(array<string, mixed>): (string|int))|null  $id  `_id` per source (default: its 1-based position)
     */
    public function hits(array $sources, ?int $total = null, ?callable $id = null): self
    {
        $hits = array_map(fn (array $source, int $i): array => [
            '_index' => 'fake',
            '_id' => $id === null ? (string) ($i + 1) : (string) $id($source),
            '_score' => 1.0,
            '_source' => $source,
        ], $sources, array_keys($sources));

        return $this->respond([
            'took' => 1,
            'timed_out' => false,
            'hits' => [
                'total' => ['value' => $total ?? count($sources), 'relation' => 'eq'],
                'max_score' => 1.0,
                'hits' => $hits,
            ],
        ]);
    }

    /**
     * Queue a raw response body.
     *
     * @param  array<array-key, mixed>  $body
     */
    public function respond(array $body, int $status = 200): self
    {
        $this->queue[] = ['status' => $status, 'body' => $body];

        return $this;
    }

    /**
     * Answer requests the queue has no response for with $responder, until
     * called with null. The responder gets the recorded request with its
     * NDJSON body decoded line by line under `lines` (empty for a JSON body),
     * and the Request as the Client sent it; it returns a body array (sent
     * with status 200) or a Response for any other status.
     *
     * @param  (\Closure(ResponderRequest, Request): (array<array-key, mixed>|Response))|null  $responder
     */
    public function respondUsing(?\Closure $responder): self
    {
        $this->responder = $responder;

        return $this;
    }

    /**
     * Queue the error Elasticsearch sends for a query it cannot parse.
     */
    public function rejects(): self
    {
        return $this->fails('search_phase_execution_exception', 'all shards failed');
    }

    /**
     * Queue an Elasticsearch error response with this root cause.
     */
    public function fails(string $type, string $reason, int $status = 400): self
    {
        return $this->respond([
            'error' => [
                'root_cause' => [['type' => $type, 'reason' => $reason]],
                'type' => 'search_phase_execution_exception',
                'reason' => 'all shards failed',
            ],
            'status' => $status,
        ], $status);
    }

    /**
     * Queue the error for a sort on a field the index does not map.
     */
    public function rejectsSort(string $field): self
    {
        return $this->fails('query_shard_exception', "No mapping found for [{$field}] in order to sort on");
    }

    /**
     * Queue the error for a regex or wildcard past `max_determinized_states`.
     */
    public function rejectsComplexQuery(): self
    {
        return $this->fails('too_complex_to_determinize_exception', 'Determinizing automaton would require more than 1000 effort.');
    }

    /**
     * Queue a search that ran past its `timeout`: 200 with partial hits.
     */
    public function timesOut(): self
    {
        return $this->respond([
            'took' => 5001,
            'timed_out' => true,
            'hits' => ['total' => ['value' => 3, 'relation' => 'eq'], 'max_score' => 1.0, 'hits' => []],
        ]);
    }

    public function send(Request $request): Response
    {
        $path = rawurldecode($request->path);
        $raw = $request->bodyString() ?? '';
        $body = json_decode($raw, true);

        $this->sent[] = $request;
        $this->requests[] = $recorded = [
            'method' => $request->method->value,
            'path' => $path,
            'index' => explode('/', trim($path, '/'))[0],
            'query' => $request->query,
            'body' => is_array($body) ? $body : [],
        ];

        $next = array_shift($this->queue);

        if ($next === null && $this->responder !== null) {
            $answer = ($this->responder)($recorded + ['lines' => self::lines($request, $raw)], $request);

            if ($answer instanceof Response) {
                return $answer;
            }

            $next = ['status' => 200, 'body' => $answer];
        }

        $next ??= ['status' => 200, 'body' => [
            'took' => 1,
            'timed_out' => false,
            'hits' => ['total' => ['value' => 0, 'relation' => 'eq'], 'max_score' => null, 'hits' => []],
        ]];

        return new Response(
            $next['status'],
            [
                'content-type' => [Client::JSON],
                'x-elastic-product' => ['Elasticsearch'],
            ],
            json_encode($next['body'], JSON_THROW_ON_ERROR),
            HttpResponse::$statusTexts[$next['status']] ?? '',
        );
    }

    /**
     * The decoded lines of an NDJSON body, or an empty list for any other body.
     *
     * @return list<mixed>
     */
    private static function lines(Request $request, string $raw): array
    {
        if (! $request->body instanceof Ndjson) {
            return [];
        }

        $lines = [];

        foreach (explode("\n", $raw) as $line) {
            if (trim($line) !== '') {
                $lines[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $lines;
    }

    /**
     * @return list<RecordedRequest>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    /**
     * The requests as the Client sent them (raw string body, headers), for assertions the decoded form loses.
     *
     * @return list<Request>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /**
     * @return RecordedRequest
     */
    public function last(): array
    {
        return $this->requests[array_key_last($this->requests) ?? throw new \RuntimeException('No Elasticsearch request was made.')];
    }

    /**
     * Alias of {@see last()}, the name the V4 tests use.
     *
     * @return RecordedRequest
     */
    public function lastRequest(): array
    {
        return $this->last();
    }

    /**
     * The per-request timeout of the last request, or null when it used the configured one.
     */
    public function lastTimeout(): ?float
    {
        return $this->sent[array_key_last($this->sent) ?? throw new \RuntimeException('No Elasticsearch request was made.')]->timeout;
    }

    /**
     * @return array<string, mixed>
     */
    public function lastBody(): array
    {
        return $this->last()['body'];
    }
}
