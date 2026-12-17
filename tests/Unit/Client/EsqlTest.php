<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\EsqlAsyncQuery;
use Fledge\Elasticsearch\Client\EsqlResult;
use Fledge\Elasticsearch\Client\Exceptions\WaitTimeoutException;
use Fledge\Elasticsearch\Client\Response;

$columns = [['name' => 'title', 'type' => 'keyword'], ['name' => 'views', 'type' => 'long']];

beforeEach(function (): void {
    $this->client = Client::fake();
    $this->fake = $this->client->faked();
});

it('posts the query to _query and returns an EsqlResult', function () use ($columns): void {
    $this->fake->push(['columns' => $columns, 'values' => [['a', 1]]]);

    $result = $this->client->esql()->query('FROM posts | LIMIT 1');

    expect($result)->toBeInstanceOf(EsqlResult::class)
        ->and($this->fake->last()['method'])->toBe('POST')
        ->and($this->fake->last()['path'])->toBe('/_query')
        ->and($this->fake->lastBody())->toBe(['query' => 'FROM posts | LIMIT 1'])
        ->and($result->first())->toBe(['title' => 'a', 'views' => 1]);
});

it('sends named params as one object per param', function (): void {
    $this->client->esql()->query('FROM posts | WHERE status == ?status AND views > ?min', ['status' => 'live', 'min' => 5]);

    expect($this->fake->lastBody()['params'])->toBe([['status' => 'live'], ['min' => 5]]);
});

it('passes positional params through', function (): void {
    $this->client->esql()->query('FROM posts | WHERE status == ?', ['live']);

    expect($this->fake->lastBody()['params'])->toBe(['live']);
});

it('splits options between body and query string and drops unknown ones', function (): void {
    $this->client->esql()->query('FROM posts', options: [
        'columnar' => true,
        'locale' => 'nl-NL',
        'filter' => ['term' => ['status' => 'live']],
        'profile' => true,
        'include_ccs_metadata' => true,
        'time_zone' => 'Europe/Amsterdam',
        'format' => 'json',
        'delimiter' => ';',
        'drop_null_columns' => true,
        'bogus' => 'x',
    ]);

    expect($this->fake->lastBody())->toBe([
        'query' => 'FROM posts',
        'columnar' => true,
        'locale' => 'nl-NL',
        'filter' => ['term' => ['status' => 'live']],
        'profile' => true,
        'include_ccs_metadata' => true,
        'time_zone' => 'Europe/Amsterdam',
    ])->and($this->fake->last()['query'])->toBe(['format' => 'json', 'delimiter' => ';', 'drop_null_columns' => 'true']);
});

it('passes the newer body options and allow_partial_results', function (): void {
    $this->client->esql()->query('FROM posts', options: [
        'include_execution_metadata' => true,
        'settings' => ['unmapped_fields' => 'nullify'],
        'tables' => ['t' => ['id' => ['integer' => [1]]]],
        'allow_partial_results' => false,
    ]);

    expect($this->fake->lastBody())->toBe([
        'query' => 'FROM posts',
        'include_execution_metadata' => true,
        'settings' => ['unmapped_fields' => 'nullify'],
        'tables' => ['t' => ['id' => ['integer' => [1]]]],
    ])->and($this->fake->last()['query'])->toBe(['allow_partial_results' => 'false']);
});

it('rejects non-JSON formats', function (string $format): void {
    expect(fn () => $this->client->esql()->query('FROM posts', options: ['format' => $format]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->client->esql()->submit('FROM posts', options: ['format' => $format]))
        ->toThrow(InvalidArgumentException::class)
        ->and($this->fake->requests())->toBe([]);
})->with(['csv', 'tsv', 'txt', 'cbor']);

it('accepts the json format', function (): void {
    $this->client->esql()->query('FROM posts', options: ['format' => 'json']);

    expect($this->fake->last()['query'])->toBe(['format' => 'json']);
});

it('maps a columnar response when columnar is requested', function () use ($columns): void {
    $this->fake->push(['columns' => $columns, 'values' => [['a', 'b'], [1, 2]]]);

    $result = $this->client->esql()->query('FROM posts', options: ['columnar' => true]);

    expect($result->rows()->all())->toBe([['title' => 'a', 'views' => 1], ['title' => 'b', 'views' => 2]]);
});

it('starts a fluent builder from the namespace', function () use ($columns): void {
    $this->fake->push(['columns' => $columns, 'values' => [['a', 1]]]);

    $builder = $this->client->esql()->from('posts')->where('status', 'live');
    $rows = $builder->get();

    expect($builder->toEsql())->toStartWith('FROM posts')
        ->and($this->fake->last()['path'])->toBe('/_query')
        ->and($this->fake->lastBody()['query'])->toBe($builder->toEsql())
        ->and($rows->first())->toBe(['title' => 'a', 'views' => 1]);
});

it('has a working Async twin', function () use ($columns): void {
    $this->fake->push(['columns' => $columns, 'values' => [['a', 1]]]);

    $result = $this->client->esql()->queryAsync('FROM posts')->await();

    expect($result)->toBeInstanceOf(EsqlResult::class)->and($result->count())->toBe(1);
});

it('submits an async query to _query/async with its options', function (): void {
    $this->fake->push(['id' => 'q1', 'is_running' => true]);

    $query = $this->client->esql()->submit('FROM posts', ['a' => 1], [
        'wait_for_completion_timeout' => '2s',
        'keep_alive' => '5d',
        'keep_on_completion' => true,
    ]);

    expect($query)->toBeInstanceOf(EsqlAsyncQuery::class)
        ->and($query->id)->toBe('q1')
        ->and($query->isRunning)->toBeTrue()
        ->and($this->fake->last()['path'])->toBe('/_query/async')
        ->and($this->fake->lastBody())->toBe([
            'query' => 'FROM posts',
            'params' => [['a' => 1]],
            'wait_for_completion_timeout' => '2s',
            'keep_alive' => '5d',
            'keep_on_completion' => true,
        ]);
});

it('returns at once from wait() when the submit already finished', function () use ($columns): void {
    $this->fake->push(['columns' => $columns, 'values' => [['a', 1]], 'is_running' => false]);

    $result = $this->client->esql()->submit('FROM posts')->wait();

    expect($result->first())->toBe(['title' => 'a', 'views' => 1])
        ->and($this->fake->requests())->toHaveCount(1);
});

it('polls with wait() until the query is done', function () use ($columns): void {
    $this->fake->push(['id' => 'q1', 'is_running' => true]);
    $this->fake->push(['id' => 'q1', 'is_running' => true]);
    $this->fake->push(['id' => 'q1', 'is_running' => false, 'columns' => $columns, 'values' => [['a', 1]]]);

    $query = $this->client->esql()->submit('FROM posts');
    $result = $query->wait(pollInterval: 0.001);

    $requests = $this->fake->requests();

    expect($requests)->toHaveCount(3)
        ->and($requests[1]['method'])->toBe('GET')
        ->and($requests[1]['path'])->toBe('/_query/async/q1')
        ->and($result->isRunning())->toBeFalse()
        ->and($query->isRunning)->toBeFalse()
        ->and($result->pluck('title')->all())->toBe(['a']);
});

it('polls with respondUsing, running first and done after', function () use ($columns): void {
    $polls = 0;

    $this->fake->respondUsing(function (array $request) use (&$polls, $columns): array {
        if ($request['method'] === 'POST') {
            return ['id' => 'q2', 'is_running' => true];
        }

        return ++$polls < 2
            ? ['id' => 'q2', 'is_running' => true]
            : ['id' => 'q2', 'is_running' => false, 'columns' => $columns, 'values' => [['x', 9]]];
    });

    $result = $this->client->esql()->submit('FROM posts')->wait(0.001);

    expect($polls)->toBe(2)->and($result->first())->toBe(['title' => 'x', 'views' => 9]);
});

it('throws from wait() when the timeout passes', function (): void {
    $this->fake->respondUsing(fn (): array => ['id' => 'q3', 'is_running' => true]);

    $this->client->esql()->submit('FROM posts')->wait(pollInterval: 0.001, timeout: 0.02);
})->throws(WaitTimeoutException::class, 'did not finish');

it('stops a running query and returns the partial result', function () use ($columns): void {
    $this->fake->push(['id' => 'q1', 'is_running' => true]);
    $this->fake->push(['is_running' => false, 'columns' => $columns, 'values' => [['a', 1]]]);

    $query = $this->client->esql()->submit('FROM posts');
    $result = $query->stop();

    expect($this->fake->last()['method'])->toBe('POST')
        ->and($this->fake->last()['path'])->toBe('/_query/async/q1/stop')
        ->and($result->count())->toBe(1)
        ->and($query->isRunning)->toBeFalse();
});

it('deletes an async query', function (): void {
    $this->fake->push(['id' => 'q1', 'is_running' => true]);
    $this->fake->push(['acknowledged' => true]);

    $response = $this->client->esql()->submit('FROM posts')->delete();

    expect($response)->toBeInstanceOf(Response::class)
        ->and($this->fake->last()['method'])->toBe('DELETE')
        ->and($this->fake->last()['path'])->toBe('/_query/async/q1');
});

it('reads an async query with get()', function (): void {
    $this->fake->push(['id' => 'q1', 'is_running' => true]);
    $this->fake->push(['id' => 'q1', 'is_running' => true]);

    $query = $this->client->esql()->submit('FROM posts');

    expect($query->get()->isRunning())->toBeTrue()
        ->and($this->fake->last()['path'])->toBe('/_query/async/q1');
});

it('reaches the async endpoints directly on the namespace', function (): void {
    $this->client->esql()->getAsyncQuery('q9', ['wait_for_completion_timeout' => '1s', 'keep_alive' => '1d']);
    expect($this->fake->last()['method'])->toBe('GET')
        ->and($this->fake->last()['path'])->toBe('/_query/async/q9')
        ->and($this->fake->last()['query'])->toBe(['wait_for_completion_timeout' => '1s', 'keep_alive' => '1d']);

    $this->client->esql()->stopAsyncQuery('q9');
    expect($this->fake->last()['path'])->toBe('/_query/async/q9/stop');

    $this->client->esql()->deleteAsyncQuery('q9');
    expect($this->fake->last()['method'])->toBe('DELETE');

    $this->client->esql()->getAsyncQueryAsync('q9')->await();
    $this->client->esql()->stopAsyncQueryAsync('q9')->await();
    $this->client->esql()->deleteAsyncQueryAsync('q9')->await();
    expect($this->fake->requests())->toHaveCount(6);
});

it('refuses get, stop and delete for a query that finished unstored', function (): void {
    $this->fake->push(['is_running' => false, 'columns' => [], 'values' => []]);

    $this->client->esql()->submit('FROM posts')->delete();
})->throws(LogicException::class);
