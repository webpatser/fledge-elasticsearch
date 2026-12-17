<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Query\Builder;
use Fledge\Elasticsearch\Query\Retrievers;
use Fledge\Elasticsearch\Tests\Support\StubTransport;
use Illuminate\Support\Facades\DB;

function hybridTable(string $table = 'posts'): Builder
{
    config()->set('database.connections.es_hybrid', [
        'driver' => 'elasticsearch',
        'hosts' => ['http://localhost:9200'],
        'options' => ['bypass_map_validation' => true],
    ]);

    DB::purge('es_hybrid');
    $connection = DB::connection('es_hybrid');
    assert($connection instanceof Connection);

    return $connection->setClient(new Client(new StubTransport))->table($table);
}

function hybridJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

function hybridBody(Builder $query): string
{
    return hybridJson($query->toDsl()['body']);
}

$wildcard = ['wildcard' => ['title' => ['value' => '*lisbon*']]];
$knn = ['field' => 'embedding', 'query_vector' => [0.5, 0.5], 'k' => 10];

it('fuses standard and knn retrievers with rrf by default', function () use ($wildcard, $knn) {
    $query = hybridTable()->hybrid(fn (Retrievers $r) => $r
        ->standard(fn (Builder $q) => $q->where('title', 'like', 'lisbon'))
        ->knn('embedding', [0.5, 0.5], k: 10)
    );

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['rrf' => ['retrievers' => [
            ['standard' => ['query' => $wildcard]],
            ['knn' => $knn],
        ], 'rank_window_size' => 1000]],
        'size' => 1000,
    ]));
});

it('defaults rank_window_size to from + size, at least 10', function (int $offset, int $limit, int $window) {
    $body = hybridTable()->offset($offset)->limit($limit)
        ->hybrid(fn (Retrievers $r) => $r->standard(fn (Builder $q) => $q->where('a', 1))->knn('embedding', [1.0]))
        ->rerank('body', 'lisbon', inferenceId: 'r')
        ->toDsl()['body'];

    $reranker = $body['retriever']['text_similarity_reranker'];

    expect($reranker['rank_window_size'])->toBe($window)
        ->and($reranker['retriever']['rrf']['rank_window_size'])->toBe($window);
})->with([
    'large size' => [100, 500, 600],
    'small size' => [0, 3, 10],
]);

it('keeps an explicit rank_window_size', function () {
    $body = hybridTable()->limit(500)
        ->hybrid(fn (Retrievers $r) => $r->standard(fn (Builder $q) => $q->where('a', 1))->knn('embedding', [1.0])->linear(rankWindowSize: 700))
        ->rerank('body', 'lisbon', inferenceId: 'r', rankWindowSize: 800)
        ->toDsl()['body'];

    $reranker = $body['retriever']['text_similarity_reranker'];

    expect($reranker['rank_window_size'])->toBe(800)
        ->and($reranker['retriever']['linear']['rank_window_size'])->toBe(700);
});

it('passes rrf options', function () use ($wildcard, $knn) {
    $query = hybridTable()->hybrid(fn (Retrievers $r) => $r
        ->standard(fn (Builder $q) => $q->where('title', 'like', 'lisbon'))
        ->knn('embedding', [0.5, 0.5], candidates: 100)
        ->rrf(rankWindowSize: 50, rankConstant: 20)
    );

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['rrf' => [
            'retrievers' => [['standard' => ['query' => $wildcard]], ['knn' => [...$knn, 'num_candidates' => 100]]],
            'rank_window_size' => 50,
            'rank_constant' => 20,
        ]],
        'size' => 1000,
    ]));
});

it('fuses with linear weights and a normalizer', function () use ($wildcard, $knn) {
    $query = hybridTable()->hybrid(fn (Retrievers $r) => $r
        ->standard(fn (Builder $q) => $q->where('title', 'like', 'lisbon'))
        ->knn('embedding', [0.5, 0.5])
        ->linear([2, 0.5], rankWindowSize: 30)
    );

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['linear' => [
            'retrievers' => [
                ['retriever' => ['standard' => ['query' => $wildcard]], 'weight' => 2.0, 'normalizer' => 'minmax'],
                ['retriever' => ['knn' => $knn], 'weight' => 0.5, 'normalizer' => 'minmax'],
            ],
            'rank_window_size' => 30,
        ]],
        'size' => 1000,
    ]));
});

it('defaults linear weights to 1.0 and leaves out a null normalizer', function () use ($wildcard, $knn) {
    $query = hybridTable()->hybrid(fn (Retrievers $r) => $r
        ->standard(fn (Builder $q) => $q->where('title', 'like', 'lisbon'))
        ->knn('embedding', [0.5, 0.5])
        ->linear(normalizer: null)
    );

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['linear' => ['retrievers' => [
            ['retriever' => ['standard' => ['query' => $wildcard]], 'weight' => 1.0],
            ['retriever' => ['knn' => $knn], 'weight' => 1.0],
        ], 'rank_window_size' => 1000]],
        'size' => 1000,
    ]));
});

it('rejects an unknown normalizer', function () {
    hybridTable()->hybrid(fn (Retrievers $r) => $r->linear(normalizer: 'zscore'));
})->throws(InvalidArgumentException::class);

it('compiles a single retriever without fusion directly', function () use ($knn) {
    $query = hybridTable()->hybrid(fn (Retrievers $r) => $r->knn('embedding', [0.5, 0.5]));

    expect(hybridBody($query))->toBe(hybridJson(['retriever' => ['knn' => $knn], 'size' => 1000]));
});

it('moves the outer wheres into the fusion filter', function () use ($wildcard, $knn) {
    $query = hybridTable()->where('status', 'live')->hybrid(fn (Retrievers $r) => $r
        ->standard(fn (Builder $q) => $q->where('title', 'like', 'lisbon'))
        ->knn('embedding', [0.5, 0.5])
    );

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['rrf' => [
            'retrievers' => [['standard' => ['query' => $wildcard]], ['knn' => $knn]],
            'rank_window_size' => 1000,
            'filter' => ['term' => ['status' => ['value' => 'live']]],
        ]],
        'size' => 1000,
    ]));
});

it('adds the outer wheres to a single knn retriever filter', function () use ($knn) {
    $query = hybridTable()->where('status', 'live')->hybrid(fn (Retrievers $r) => $r
        ->knn('embedding', [0.5, 0.5], filter: fn (Builder $q) => $q->where('lang', 'pt'))
    );

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['knn' => [...$knn, 'filter' => [
            ['term' => ['lang' => ['value' => 'pt']]],
            ['term' => ['status' => ['value' => 'live']]],
        ]]],
        'size' => 1000,
    ]));
});

it('reranks a hybrid search', function () use ($wildcard, $knn) {
    $query = hybridTable()->hybrid(fn (Retrievers $r) => $r
        ->standard(fn (Builder $q) => $q->where('title', 'like', 'lisbon'))
        ->knn('embedding', [0.5, 0.5], k: 10)
    )->rerank('body', 'cheap flights', inferenceId: 'my-reranker', rankWindowSize: 20, minScore: 0.3);

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['text_similarity_reranker' => [
            'retriever' => ['rrf' => ['retrievers' => [['standard' => ['query' => $wildcard]], ['knn' => $knn]], 'rank_window_size' => 1000]],
            'field' => 'body',
            'inference_id' => 'my-reranker',
            'inference_text' => 'cheap flights',
            'rank_window_size' => 20,
            'min_score' => 0.3,
        ]],
        'size' => 1000,
    ]));
});

it('reranks the wheres as a standard retriever with sort, from and size kept', function () {
    $query = hybridTable()->where('status', 'live')->orderByDesc('published_at')->offset(10)->limit(5)
        ->rerank('body', 'lisbon', inferenceId: 'my-reranker');

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['text_similarity_reranker' => [
            'retriever' => ['standard' => [
                'query' => ['term' => ['status' => ['value' => 'live']]],
                'sort' => [['published_at' => ['order' => 'desc']]],
            ]],
            'field' => 'body',
            'inference_id' => 'my-reranker',
            'inference_text' => 'lisbon',
            'rank_window_size' => 15,
        ]],
        'from' => 10,
        'size' => 5,
    ]));
});

it('reranks a match_all standard retriever without wheres', function () {
    $query = hybridTable()->rerank('body', 'lisbon', inferenceId: 'r');

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['text_similarity_reranker' => [
            'retriever' => ['standard' => ['query' => ['match_all' => new stdClass]]],
            'field' => 'body',
            'inference_id' => 'r',
            'inference_text' => 'lisbon',
            'rank_window_size' => 1000,
        ]],
        'size' => 1000,
    ]));
});

it('fuses the wheres and a knn() search before reranking', function () use ($knn) {
    $query = hybridTable()->semantic('body', 'lisbon')->knn('embedding', [0.5, 0.5])
        ->rerank('body', 'lisbon', inferenceId: 'r');

    expect(hybridBody($query))->toBe(hybridJson([
        'retriever' => ['text_similarity_reranker' => [
            'retriever' => ['rrf' => ['retrievers' => [
                ['standard' => ['query' => ['semantic' => ['field' => 'body', 'query' => 'lisbon']]]],
                ['knn' => $knn],
            ], 'rank_window_size' => 1000]],
            'field' => 'body',
            'inference_id' => 'r',
            'inference_text' => 'lisbon',
            'rank_window_size' => 1000,
        ]],
        'size' => 1000,
    ]));
});

it('keeps min_score and extra body params next to a retriever', function () {
    $body = hybridTable()->withTrackTotalHits()->minScore(1.5)
        ->hybrid(fn (Retrievers $r) => $r->knn('embedding', [1.0]))
        ->toDsl()['body'];

    expect($body)->toHaveKeys(['retriever', 'size', 'min_score', 'track_total_hits'])
        ->not->toHaveKeys(['query', 'knn', 'sort']);
});

it('refuses to sort a hybrid fusion', function () {
    (void) hybridTable()->orderBy('published_at')->hybrid(fn (Retrievers $r) => $r
        ->standard(fn (Builder $q) => $q->where('title', 'lisbon'))
        ->knn('embedding', [1.0])
    )->toDsl();
})->throws(InvalidArgumentException::class);
