<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\ClientResponseException;
use Fledge\Elasticsearch\Client\Exceptions\ServerResponseException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Testing\FakeTransport;
use Fledge\Elasticsearch\Tests\Support\StubTransport;
use Fledge\Elasticsearch\Transport\Request;

beforeEach(function (): void {
    $this->fake = new FakeTransport;
    $this->client = $this->fake->client;
});

it('answers an empty search result when the queue is empty', function (): void {
    $response = $this->client->search(['index' => 'news']);

    expect($response['hits']['hits'])->toBe([])
        ->and($response['hits']['total']['value'])->toBe(0)
        ->and($response['timed_out'])->toBeFalse();
});

it('records method, path, index, query and body per request', function (): void {
    $this->client->search([
        'index' => 'news',
        'size' => 5,
        'body' => ['query' => ['match_all' => new stdClass]],
    ]);
    $this->client->request(HttpMethod::Get, '/news/_doc/a%20b');

    $requests = $this->fake->requests();

    expect($requests)->toHaveCount(2)
        ->and($requests[0])->toBe([
            'method' => 'POST',
            'path' => '/news/_search',
            'index' => 'news',
            'query' => ['size' => '5'],
            'body' => ['query' => ['match_all' => []]],
        ])
        ->and($requests[1]['method'])->toBe('GET')
        ->and($requests[1]['path'])->toBe('/news/_doc/a b')
        ->and($requests[1]['body'])->toBe([])
        ->and($this->fake->sent())->toHaveCount(2)
        ->and($this->fake->sent()[0]->method)->toBe(HttpMethod::Post);
});

it('exposes last, lastRequest and lastBody', function (): void {
    $this->client->search(['index' => 'a', 'body' => ['size' => 1]]);
    $this->client->search(['index' => 'b', 'body' => ['size' => 2]]);

    expect($this->fake->last()['index'])->toBe('b')
        ->and($this->fake->lastRequest())->toBe($this->fake->last())
        ->and($this->fake->lastBody())->toBe(['size' => 2]);
});

it('throws when asking for the last request before any was made', function (): void {
    $this->fake->last();
})->throws(RuntimeException::class, 'No Elasticsearch request was made.');

it('records a bulk body as an empty decoded body but keeps the raw one', function (): void {
    $this->client->bulk(['index' => 'news', 'body' => [['index' => ['_id' => '1']], ['title' => 'x']]]);

    expect($this->fake->lastBody())->toBe([])
        ->and($this->fake->sent()[0]->bodyString())->toContain('"title":"x"');
});

it('builds bulk answers from the sent lines with respondUsing()', function (): void {
    $this->fake->respond(['queued' => true])->respondUsing(function (array $request, Request $sent): array {
        $actions = array_values(array_filter($request['lines'], fn (array $line): bool => isset($line['index'])));

        return [
            'errors' => false,
            'path' => $request['path'],
            'method' => $sent->method->value,
            'items' => array_map(fn (array $action): array => ['index' => ['_id' => $action['index']['_id'], 'status' => 201]], $actions),
        ];
    });

    $queued = $this->client->search(['index' => 'news']);
    $bulk = $this->client->bulk(['index' => 'news', 'body' => [['index' => ['_id' => 'a']], ['t' => 1], ['index' => ['_id' => 'b']], ['t' => 2]]]);
    $search = $this->client->search(['index' => 'news', 'body' => ['size' => 1]]);

    expect($queued['queued'])->toBeTrue()
        ->and($bulk['items'])->toBe([['index' => ['_id' => 'a', 'status' => 201]], ['index' => ['_id' => 'b', 'status' => 201]]])
        ->and($bulk['method'])->toBe('POST')
        ->and($search['path'])->toBe('/news/_search')
        ->and($search['items'])->toBe([]);
});

it('passes a Response from the responder through and stops after respondUsing(null)', function (): void {
    $this->fake->respondUsing(fn (array $request): Response => new Response(409, [], '{"error":{"type":"version_conflict_engine_exception"},"status":409}', 'Conflict'));

    expect(fn () => $this->client->index(['index' => 'news', 'id' => '1', 'body' => ['t' => 1]]))
        ->toThrow(ClientResponseException::class);

    $this->fake->respondUsing(null);

    expect($this->client->search(['index' => 'news'])['hits']['hits'])->toBe([]);
});

it('answers queued responses in order', function (): void {
    $this->fake->respond(['n' => 1])->push(['n' => 2], 200);

    expect($this->client->search()['n'])->toBe(1)
        ->and($this->client->search()['n'])->toBe(2)
        ->and($this->client->search()['hits']['hits'])->toBe([]);
});

it('queues hits with positional ids', function (): void {
    $this->fake->hits([['a' => 1], ['a' => 2]], 40);

    $hits = $this->client->search()['hits'];

    expect($hits['total'])->toBe(['value' => 40, 'relation' => 'eq'])
        ->and(array_column($hits['hits'], '_id'))->toBe(['1', '2'])
        ->and($hits['hits'][1]['_source'])->toBe(['a' => 2]);
});

it('queues hits with an id callback', function (): void {
    $this->fake->hits([['code' => 'x']], null, fn (array $s): string => 'id-'.$s['code']);

    expect($this->client->search()['hits']['hits'][0]['_id'])->toBe('id-x');
});

it('pushHits takes the id from each source', function (): void {
    $this->fake->pushHits([['id' => 'abc', 'n' => 1], ['n' => 2]]);

    $hits = $this->client->search()['hits'];

    expect(array_column($hits['hits'], '_id'))->toBe(['abc', ''])
        ->and($hits['total']['value'])->toBe(2);
});

it('pushDocument answers a found document and a 404 for null', function (): void {
    $this->fake->pushDocument('news', '1', ['t' => 'x'])->pushDocument('news', '2', null);

    $found = $this->client->request(HttpMethod::Get, '/news/_doc/1');

    expect($found['found'])->toBeTrue()
        ->and($found['_source'])->toBe(['t' => 'x'])
        ->and($found['_version'])->toBe(1);

    try {
        $this->client->request(HttpMethod::Get, '/news/_doc/2');
        $this->fail('Expected ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(404)
            ->and($e->getResponse()['found'])->toBeFalse();
    }
});

it('pushMget answers found and missing documents', function (): void {
    $this->fake->pushMget('news', [1 => ['t' => 'x'], 'b' => null]);

    $docs = $this->client->request(HttpMethod::Post, '/news/_mget', body: ['ids' => ['1', 'b']])['docs'];

    expect($docs[0])->toBe(['_index' => 'news', '_id' => '1', '_version' => 1, 'found' => true, '_source' => ['t' => 'x']])
        ->and($docs[1])->toBe(['_index' => 'news', '_id' => 'b', 'found' => false]);
});

it('pushMissingIndex surfaces as a 404 ClientResponseException', function (): void {
    $this->fake->pushMissingIndex('gone');

    try {
        $this->client->search(['index' => 'gone']);
        $this->fail('Expected ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(404)
            ->and($e->getMessage())->toStartWith('404 Not Found: ')
            ->and($e->getMessage())->toContain('index_not_found_exception', 'no such index [gone]');
    }
});

it('rejects raises a 400 with the search_phase_execution_exception body', function (): void {
    $this->fake->rejects();

    try {
        $this->client->search();
        $this->fail('Expected ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(400)
            ->and($e->getMessage())->toStartWith('400 Bad Request: ')
            ->and($e->getResponse()['error']['root_cause'][0])->toBe(['type' => 'search_phase_execution_exception', 'reason' => 'all shards failed']);
    }
});

it('fails honours type, reason and status', function (): void {
    $this->fake->fails('custom_exception', 'nope', 503)->fails('other', 'denied', 403);

    try {
        $this->client->search();
        $this->fail('Expected ServerResponseException');
    } catch (ServerResponseException $e) {
        expect($e->getCode())->toBe(503)
            ->and($e->getMessage())->toStartWith('503 Service Unavailable: ')
            ->and($e->getResponse()['error']['root_cause'][0]['type'])->toBe('custom_exception');
    }

    expect(fn () => $this->client->search())->toThrow(ClientResponseException::class, '403 Forbidden');
});

it('rejectsSort names the unmapped field', function (): void {
    $this->fake->rejectsSort('foo');

    try {
        $this->client->search();
        $this->fail('Expected ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getResponse()['error']['root_cause'][0])->toBe([
            'type' => 'query_shard_exception',
            'reason' => 'No mapping found for [foo] in order to sort on',
        ]);
    }
});

it('rejectsComplexQuery raises the determinize error', function (): void {
    $this->fake->rejectsComplexQuery();

    try {
        $this->client->search();
        $this->fail('Expected ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(400)
            ->and($e->getResponse()['error']['root_cause'][0]['type'])->toBe('too_complex_to_determinize_exception');
    }
});

it('timesOut answers 200 with timed_out and partial hits', function (): void {
    $this->fake->timesOut();

    $response = $this->client->search();

    expect($response->getStatusCode())->toBe(200)
        ->and($response['timed_out'])->toBeTrue()
        ->and($response['took'])->toBe(5001)
        ->and($response['hits']['total']['value'])->toBe(3);
});

it('raises a 5xx respond as ServerResponseException', function (): void {
    $this->fake->respond(['error' => 'boom', 'status' => 500], 500);

    expect(fn () => $this->client->search())->toThrow(ServerResponseException::class, '500 Internal Server Error');
});

it('Client::fake returns a client wired to a fresh FakeTransport', function (): void {
    $client = Client::fake();

    $client->faked()->hits([['a' => 1]]);
    $client->search(['index' => 'x']);

    expect($client->transport)->toBeInstanceOf(FakeTransport::class)
        ->and($client->faked()->last()['path'])->toBe('/x/_search')
        ->and(Client::fake()->faked())->not->toBe($client->faked());
});

it('faked() refuses a client on another transport', function (): void {
    (new Client(new StubTransport))->faked();
})->throws(LogicException::class);

it('install binds the faked client in the container', function (): void {
    $fake = FakeTransport::install();

    expect(app(Client::class))->toBe($fake->client);

    $fake = FakeTransport::bind();

    expect(app(Client::class))->toBe($fake->client);
});

it('uses the full HTTP reason phrase table', function (): void {
    $this->fake->fails('illegal_argument_exception', 'bad', 422);

    expect(fn () => $this->client->search())->toThrow(ClientResponseException::class, '422 '.Symfony\Component\HttpFoundation\Response::$statusTexts[422].': ');
});

it('install swaps the client of resolved and future elasticsearch connections', function (): void {
    config()->set('database.connections.elasticsearch', ['driver' => 'elasticsearch', 'hosts' => ['http://localhost:9200']]);
    config()->set('database.connections.es_other', ['driver' => 'elasticsearch', 'hosts' => ['http://localhost:9200']]);
    $resolved = Illuminate\Support\Facades\DB::connection('elasticsearch');

    $fake = FakeTransport::install();

    expect($resolved->getClient())->toBe($fake->client)
        ->and(Illuminate\Support\Facades\DB::connection('es_other')->getClient())->toBe($fake->client)
        ->and(app(Client::class))->toBe($fake->client);
});

it('records the per-request timeout without sending it as a query param', function (): void {
    $this->client->withTimeout(3)->search(['index' => 'news', 'timeout' => '2s']);
    $this->client->withTimeout(120)->bulkAsync(['index' => 'news', 'body' => [['index' => []], ['a' => 1]]])->await();
    $this->client->withTimeout(60)->msearch(['body' => [['index' => 'news'], ['size' => 1]]]);
    $this->client->withTimeout(90)->indices()->refresh(['index' => 'news']);

    expect($this->fake->lastTimeout())->toBe(90.0);

    $this->client->search(['index' => 'news']);

    $sent = $this->fake->sent();

    expect(array_map(fn (Request $request): ?float => $request->timeout, $sent))->toBe([3.0, 120.0, 60.0, 90.0, null])
        ->and($sent[0]->query)->toBe(['timeout' => '2s'])
        ->and($sent[1]->query)->toBe([])
        ->and($this->fake->lastTimeout())->toBeNull()
        ->and($this->client->timeout)->toBeNull();
});

it('rejects a negative or non-finite per-request timeout', function (float $seconds): void {
    $this->client->withTimeout($seconds);
})->with([-1.0, NAN, INF])->throws(InvalidArgumentException::class);
