<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\EsqlResult;
use Fledge\Elasticsearch\Client\Response;

$columns = [['name' => 'title', 'type' => 'keyword'], ['name' => 'views', 'type' => 'long']];

it('maps columns to types', function () use ($columns): void {
    $result = new EsqlResult(Response::json(['columns' => $columns, 'values' => []]));

    expect($result->columns())->toBe(['title' => 'keyword', 'views' => 'long']);
});

it('maps row-oriented values to associative rows', function () use ($columns): void {
    $result = new EsqlResult(Response::json(['columns' => $columns, 'values' => [['a', 1], ['b', null]]]));

    expect($result->rows()->all())->toBe([['title' => 'a', 'views' => 1], ['title' => 'b', 'views' => null]])
        ->and($result->first())->toBe(['title' => 'a', 'views' => 1])
        ->and($result->pluck('title')->all())->toBe(['a', 'b'])
        ->and($result)->toHaveCount(2);
});

it('maps columnar values to associative rows', function () use ($columns): void {
    $result = new EsqlResult(Response::json(['columns' => $columns, 'values' => [['a', 'b', 'c'], [1, 2, 3]]]), columnar: true);

    expect($result->rows()->all())->toBe([
        ['title' => 'a', 'views' => 1],
        ['title' => 'b', 'views' => 2],
        ['title' => 'c', 'views' => 3],
    ]);
});

it('iterates its rows', function () use ($columns): void {
    $result = new EsqlResult(Response::json(['columns' => $columns, 'values' => [['a', 1], ['b', 2]]]));

    expect(iterator_to_array($result))->toBe([['title' => 'a', 'views' => 1], ['title' => 'b', 'views' => 2]]);
});

it('is empty without values and has no first row', function (): void {
    $result = new EsqlResult(Response::json(['id' => 'q1', 'is_running' => true]));

    expect($result->rows()->isEmpty())->toBeTrue()
        ->and($result->first())->toBeNull()
        ->and($result->columns())->toBe([])
        ->and($result->isRunning())->toBeTrue()
        ->and($result->id())->toBe('q1')
        ->and($result->response())->toBeInstanceOf(Response::class);
});

it('reports not running and no id for a finished unstored query', function () use ($columns): void {
    $result = new EsqlResult(Response::json(['columns' => $columns, 'values' => [], 'is_running' => false]));

    expect($result->isRunning())->toBeFalse()->and($result->id())->toBeNull();
});
