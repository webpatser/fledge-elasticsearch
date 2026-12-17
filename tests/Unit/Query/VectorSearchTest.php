<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Query\Builder;
use Fledge\Elasticsearch\Tests\Support\StubTransport;
use Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures\Vehicle;
use Illuminate\Support\Facades\DB;

function vectorTable(string $table = 'posts'): Builder
{
    config()->set('database.connections.es_vector', [
        'driver' => 'elasticsearch',
        'hosts' => ['http://localhost:9200'],
        'options' => ['bypass_map_validation' => true],
    ]);

    DB::purge('es_vector');
    $connection = DB::connection('es_vector');
    assert($connection instanceof Connection);

    return $connection->setClient(new Client(new StubTransport))->table($table);
}

/**
 * @return array<string, mixed>
 */
function vectorBody(Builder $query): array
{
    return $query->toDsl()['body'];
}

function vectorJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

it('compiles a top-level knn search', function () {
    $body = vectorBody(vectorTable()->knn('embedding', [0.1, 0.2, 0.3], k: 5, candidates: 50, similarity: 0.7, boost: 0.5));

    expect(vectorJson($body))->toBe(vectorJson([
        'knn' => ['field' => 'embedding', 'query_vector' => [0.1, 0.2, 0.3], 'k' => 5, 'num_candidates' => 50, 'similarity' => 0.7, 'boost' => 0.5],
        'size' => 1000,
    ]));
});

it('compiles the knn filter closure through the where compiler', function () {
    $body = vectorBody(vectorTable()->knn('embedding', [1.0, 0.0], filter: fn (Builder $q) => $q->where('status', 'live')->where('year', '>=', 2020)));

    expect($body['knn'])->toBe([
        'field' => 'embedding',
        'query_vector' => [1.0, 0.0],
        'k' => 10,
        'filter' => ['bool' => ['must' => [
            ['term' => ['status' => ['value' => 'live']]],
            ['range' => ['year' => ['gte' => 2020]]],
        ]]],
    ]);
});

it('compiles several knn calls as a list next to the query', function () {
    $body = vectorBody(vectorTable()->where('status', 'live')->knn('title_vector', [1.0])->knn('body_vector', [2.0], k: 3));

    expect($body['query'])->toBe(['term' => ['status' => ['value' => 'live']]])
        ->and($body['knn'])->toBe([
            ['field' => 'title_vector', 'query_vector' => [1.0], 'k' => 10],
            ['field' => 'body_vector', 'query_vector' => [2.0], 'k' => 3],
        ]);
});

it('builds the query vector from text with an inference endpoint', function () {
    $body = vectorBody(vectorTable()->knn('embedding', k: 5, inferenceId: 'e5', text: 'cheap flights'));

    expect($body['knn'])->toBe([
        'field' => 'embedding',
        'query_vector_builder' => ['text_embedding' => ['model_id' => 'e5', 'model_text' => 'cheap flights']],
        'k' => 5,
    ]);
});

it('rejects a knn without a vector source or with both', function (Closure $call) {
    $call(vectorTable());
})->with([
    'neither' => [fn (Builder $q) => $q->knn('embedding')],
    'both' => [fn (Builder $q) => $q->knn('embedding', [1.0], inferenceId: 'e5', text: 'x')],
    'k below 1' => [fn (Builder $q) => $q->knn('embedding', [1.0], k: 0)],
])->throws(InvalidArgumentException::class);

it('compiles semantic as a where in the bool tree', function () {
    $body = vectorBody(vectorTable()->where('status', 'live')->semantic('body', 'cheap flights to Lisbon'));

    expect($body['query'])->toBe(['bool' => ['must' => [
        ['term' => ['status' => ['value' => 'live']]],
        ['semantic' => ['field' => 'body', 'query' => 'cheap flights to Lisbon']],
    ]]]);
});

it('compiles a lone semantic query without a bool', function () {
    expect(vectorBody(vectorTable()->semantic('body', 'lisbon'))['query'])
        ->toBe(['semantic' => ['field' => 'body', 'query' => 'lisbon']]);
});

it('compiles min_score', function () {
    expect(vectorBody(vectorTable()->semantic('body', 'lisbon')->minScore(0.5)))
        ->toMatchArray(['min_score' => 0.5]);
});

it('forwards vector search from the Eloquent builder', function () {
    config()->set('database.connections.elasticsearch', [
        'driver' => 'elasticsearch',
        'hosts' => ['http://localhost:9200'],
        'index_prefix' => 'app_',
        'options' => ['bypass_map_validation' => true],
    ]);
    DB::purge('elasticsearch');
    $connection = DB::connection('elasticsearch');
    assert($connection instanceof Connection);
    $connection->setClient(new Client(new StubTransport));

    $body = Vehicle::query()->knn('embedding', [1.0], k: 3)->semantic('body', 'lisbon')->minScore(0.2)->toDsl()['body'];

    expect($body)->toBe([
        'query' => ['semantic' => ['field' => 'body', 'query' => 'lisbon']],
        'knn' => ['field' => 'embedding', 'query_vector' => [1.0], 'k' => 3],
        'size' => 50,
        'min_score' => 0.2,
    ]);
});
