<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;
use Fledge\Elasticsearch\Client\PendingTask;
use Fledge\Elasticsearch\Client\Response;

beforeEach(function (): void {
    $this->client = Client::fake();
    $this->fake = $this->client->faked();
});

it('reindexes with the elasticsearch-php call shape', function (): void {
    $this->fake->push(['took' => 5, 'total' => 3]);

    $response = $this->client->reindex([
        'body' => ['source' => ['index' => 'a'], 'dest' => ['index' => 'b']],
        'refresh' => true,
        'slices' => 'auto',
        'wait_for_completion' => false,
        'bogus' => 'x',
    ]);

    expect($response)->toBeInstanceOf(Response::class)
        ->and($this->fake->last()['method'])->toBe('POST')
        ->and($this->fake->last()['path'])->toBe('/_reindex')
        ->and($this->fake->last()['query'])->toBe(['refresh' => 'true', 'wait_for_completion' => 'false', 'slices' => 'auto'])
        ->and($this->fake->lastBody())->toBe(['source' => ['index' => 'a'], 'dest' => ['index' => 'b']]);
});

it('requires a body', function (): void {
    $this->client->reindex([]);
})->throws(MissingParameterException::class, 'body');

it('has a working reindexAsync twin', function (): void {
    $response = $this->client->reindexAsync(['body' => ['source' => ['index' => 'a'], 'dest' => ['index' => 'b']]])->await();

    expect($response)->toBeInstanceOf(Response::class)
        ->and($this->fake->last()['path'])->toBe('/_reindex');
});

it('starts a background task with reindexTask', function (): void {
    $this->fake->push(['task' => 'node:1']);

    $task = $this->client->reindexTask('a', 'b', ['conflicts' => 'proceed'], ['refresh' => true]);

    expect($task)->toBeInstanceOf(PendingTask::class)
        ->and($this->fake->last()['path'])->toBe('/_reindex')
        ->and($this->fake->last()['query'])->toBe(['wait_for_completion' => 'false', 'refresh' => 'true'])
        ->and($this->fake->lastBody())->toBe([
            'conflicts' => 'proceed',
            'source' => ['index' => 'a'],
            'dest' => ['index' => 'b'],
        ]);
});

it('has a working reindexTaskAsync twin', function (): void {
    $this->fake->push(['task' => 'node:1']);

    expect($this->client->reindexTaskAsync('a', 'b')->await())->toBeInstanceOf(PendingTask::class);
});
