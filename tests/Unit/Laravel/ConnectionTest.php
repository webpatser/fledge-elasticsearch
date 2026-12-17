<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Laravel\Exceptions\BulkInsertQueryException;
use Fledge\Elasticsearch\Query\Builder;
use Fledge\Elasticsearch\Tests\Support\StubTransport;
use Fledge\Elasticsearch\Transport\HttpTransport;
use Fledge\Elasticsearch\Transport\Ndjson;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    config()->set('database.connections.elasticsearch', [
        'driver' => 'elasticsearch',
        'auth_type' => 'http',
        'hosts' => ['http://localhost:9200'],
        'index_prefix' => 'test_',
        'timeout' => 20.0,
        'options' => ['default_limit' => 250, 'allow_id_sort' => true],
    ]);
});

function stubbedConnection(StubTransport $transport): Connection
{
    $connection = DB::connection('elasticsearch');
    assert($connection instanceof Connection);

    return $connection->setClient(new Client($transport));
}

it('resolves the elasticsearch driver through DB::connection', function (): void {
    $connection = DB::connection('elasticsearch');

    expect($connection)->toBeInstanceOf(Connection::class)
        ->and($connection->getName())->toBe('elasticsearch')
        ->and($connection->getDriverName())->toBe('elasticsearch')
        ->and($connection->getDriverTitle())->toBe('Elasticsearch')
        ->and($connection->getClient()->transport)->toBeInstanceOf(HttpTransport::class)
        ->and($connection->getClient()->transport->timeout)->toBe(20.0)
        ->and($connection->getDefaultLimit())->toBe(250)
        ->and($connection->allowIdSort)->toBeTrue();
});

it('resolves any connection name using the driver', function (): void {
    config()->set('database.connections.elasticsearch_setup', [
        'driver' => 'elasticsearch',
        'hosts' => ['http://localhost:9200'],
        'timeout' => 600.0,
    ]);

    $connection = DB::connection('elasticsearch_setup');

    expect($connection)->toBeInstanceOf(Connection::class)
        ->and($connection->getName())->toBe('elasticsearch_setup')
        ->and($connection->getClient()->transport->timeout)->toBe(600.0)
        ->and($connection->getDefaultLimit())->toBe(Connection::DEFAULT_LIMIT);
});

it('reads a top-level default_limit', function (): void {
    expect((new Connection(['name' => 'es', 'hosts' => ['http://es:9200'], 'default_limit' => 50]))->getDefaultLimit())->toBe(50);
});

it('handles the index prefix', function (): void {
    $connection = DB::connection('elasticsearch');

    expect($connection->getIndexPrefix())->toBe('test_')
        ->and($connection->getTablePrefix())->toBe('test_');

    $connection->setIndexPrefix('other_');

    expect($connection->getIndexPrefix())->toBe('other_')
        ->and($connection->getTablePrefix())->toBe('other_');

    $connection->setIndexPrefix(null);

    expect($connection->getIndexPrefix())->toBe('');
});

it('treats a false or missing index_prefix as no prefix', function (mixed $prefix): void {
    expect((new Connection(['name' => 'es', 'hosts' => ['http://es:9200'], 'index_prefix' => $prefix]))->getIndexPrefix())->toBe('');
})->with([false, null, '']);

it('returns the Elasticsearch query builder from query() and table()', function (): void {
    $connection = DB::connection('elasticsearch');

    expect($connection->query())->toBeInstanceOf(Builder::class)
        ->and($connection->table('events'))->toBeInstanceOf(Builder::class)
        ->and($connection->table('events')->from)->toBe('events');
});

it('sends a bulk insert and returns the response', function (): void {
    $transport = (new StubTransport)->push(Response::json(['took' => 1, 'errors' => false, 'items' => [['index' => ['_id' => '1', 'result' => 'created']]]]));
    $connection = stubbedConnection($transport);

    $response = $connection->insert([
        'refresh' => false,
        'body' => [
            ['index' => ['_index' => 'test_events', '_id' => '1', 'op_type' => 'create']],
            ['name' => 'a'],
        ],
    ]);

    $request = $transport->last();

    expect($response)->toBeInstanceOf(Response::class)
        ->and($response->asArray()['items'][0]['index']['result'])->toBe('created')
        ->and($request->method)->toBe(HttpMethod::Post)
        ->and($request->path)->toBe('/_bulk')
        ->and($request->query)->toBe(['refresh' => 'false'])
        ->and($request->body)->toBeInstanceOf(Ndjson::class)
        ->and($request->bodyString())->toBe('{"index":{"_index":"test_events","_id":"1","op_type":"create"}}'."\n".'{"name":"a"}'."\n");
});

it('throws on bulk item errors unless asked to continue', function (): void {
    $failed = Response::json(['errors' => true, 'items' => [
        ['create' => ['_id' => '1', 'result' => 'created']],
        ['create' => ['_id' => '2', 'error' => ['type' => 'version_conflict_engine_exception', 'reason' => 'exists']]],
    ]]);

    $transport = (new StubTransport)->push($failed, $failed);
    $connection = stubbedConnection($transport);
    $params = ['index' => 'test_events', 'body' => [['create' => ['_id' => '2']], ['name' => 'b']]];

    expect(fn () => $connection->insert($params))->toThrow(function (BulkInsertQueryException $e): void {
        expect($e->getCode())->toBe(409)
            ->and($e->getMessage())->toContain('Showing 1 of 2')
            ->and($e->getMessage())->toContain('2: [version_conflict_engine_exception] exists')
            ->and($e->getResponse()->asArray()['errors'])->toBeTrue();
    });

    // fulmo's StoresEdgeFeatureEvents: insert($compiled, [], true) reads the create items itself.
    $response = $connection->insert($params, [], true);

    expect($response->asArray()['items'][1]['create']['error']['type'])->toBe('version_conflict_engine_exception')
        ->and($transport->last()->path)->toBe('/test_events/_bulk');
});

it('fires QueryExecuted and logs the bulk request', function (): void {
    Event::fake([QueryExecuted::class]);

    $connection = stubbedConnection(new StubTransport);
    $connection->enableQueryLog();

    $connection->insert(['index' => 'test_events', 'body' => [['index' => []], ['a' => 1]]]);

    expect($connection->getQueryLog()[0]['query'])->toBe('POST /test_events/_bulk [2 lines]');

    Event::assertDispatched(QueryExecuted::class, fn (QueryExecuted $event): bool => $event->connectionName === 'elasticsearch'
        && $event->sql === 'POST /test_events/_bulk [2 lines]');
});

it('wraps a failed request in a QueryException without retrying it', function (): void {
    config()->set('database.connections.elasticsearch.options.auto_create_index', false);
    $transport = (new StubTransport)->push(Response::json(['error' => ['type' => 'index_not_found_exception']], 404));
    $connection = stubbedConnection($transport);

    expect(fn () => $connection->insert(['index' => 'missing', 'body' => [['index' => []], ['a' => 1]]]))
        ->toThrow(QueryException::class, '404');

    expect($transport->requests)->toHaveCount(1);
});

it('sends nothing while pretending', function (): void {
    $transport = new StubTransport;
    $connection = stubbedConnection($transport);

    $connection->pretend(fn (Connection $connection) => $connection->insert(['body' => [['index' => []], ['a' => 1]]]));

    expect($transport->requests)->toBe([]);
});

it('reads the server version from the cluster info', function (): void {
    $connection = stubbedConnection((new StubTransport)->push(Response::json(['version' => ['number' => '9.5.0']])));

    expect($connection->getServerVersion())->toBe('9.5.0');
});

it('has no PDO handle', function (): void {
    expect(fn () => DB::connection('elasticsearch')->getPdo())->toThrow(LogicException::class);
});

function missingIndex(string $index): Response
{
    return Response::json(['error' => ['root_cause' => [['type' => 'index_not_found_exception']], 'type' => 'index_not_found_exception', 'reason' => "no such index [{$index}]", 'index' => $index], 'status' => 404], 404);
}

it('creates a missing index and reruns the query, as pdphilip auto_create_index', function (): void {
    $transport = (new StubTransport)->push(missingIndex('test_missing'), Response::json(['acknowledged' => true]));
    $connection = stubbedConnection($transport);

    $rows = $connection->table('missing')->get();

    expect($rows->all())->toBe([])
        ->and(array_map(fn ($r) => $r->method->value.' '.$r->path, $transport->requests))
        ->toBe(['POST /test_missing/_search', 'PUT /test_missing', 'POST /test_missing/_search'])
        ->and($transport->requests[1]->bodyString())->toBeNull();
});

it('does not create a missing index with auto_create_index off, or for other 404s', function (): void {
    config()->set('database.connections.elasticsearch.options.auto_create_index', false);
    $transport = (new StubTransport)->push(missingIndex('test_missing'));
    $connection = stubbedConnection($transport);

    expect(fn () => $connection->table('missing')->get())->toThrow(QueryException::class, 'index_not_found_exception');

    DB::purge('elasticsearch');
    config()->set('database.connections.elasticsearch.options.auto_create_index', true);
    $transport = (new StubTransport)->push(Response::json(['error' => ['type' => 'resource_not_found_exception']], 404));
    $connection = stubbedConnection($transport);

    expect(fn () => $connection->table('missing')->get())->toThrow(QueryException::class, 'resource_not_found_exception')
        ->and($transport->requests)->toHaveCount(1);
});

it('creates a missing model index with the model mapping definition', function (): void {
    $transport = (new StubTransport)->push(missingIndex('test_products'), Response::json(['acknowledged' => true]));
    stubbedConnection($transport);

    Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures\MappedProduct::query()->get();

    expect($transport->requests[1]->method->value.' '.$transport->requests[1]->path)->toBe('PUT /test_products')
        ->and(json_decode((string) $transport->requests[1]->bodyString(), true)['mappings']['properties']['sku'])->toBe(['type' => 'keyword']);
});
