<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\TaskFailedException;
use Fledge\Elasticsearch\Client\Exceptions\WaitTimeoutException;
use Fledge\Elasticsearch\Client\PendingTask;
use Fledge\Elasticsearch\Client\Reindex;

beforeEach(function (): void {
    $this->client = Client::fake();
    $this->fake = $this->client->faked();
    $this->reindex = new Reindex($this->client);
});

it('starts a reindex without waiting for completion', function (): void {
    $this->fake->push(['task' => 'node1:42']);

    $task = $this->reindex->start('posts_v1', 'posts_v2', [
        'query' => ['term' => ['status' => 'live']],
        'conflicts' => 'proceed',
        'source' => ['remote' => ['host' => 'http://old:9200']],
    ], ['slices' => 'auto', 'requests_per_second' => 100, 'bogus' => 'dropped']);

    expect($task)->toBeInstanceOf(PendingTask::class)
        ->and($task->id)->toBe('node1:42')
        ->and($this->fake->last()['method'])->toBe('POST')
        ->and($this->fake->last()['path'])->toBe('/_reindex')
        ->and($this->fake->last()['query'])->toBe(['wait_for_completion' => 'false', 'requests_per_second' => '100', 'slices' => 'auto'])
        ->and($this->fake->lastBody())->toBe([
            'query' => ['term' => ['status' => 'live']],
            'conflicts' => 'proceed',
            'source' => ['remote' => ['host' => 'http://old:9200'], 'index' => 'posts_v1'],
            'dest' => ['index' => 'posts_v2'],
        ]);
});

it('does not let params turn wait_for_completion back on', function (): void {
    $this->fake->push(['task' => 'n:1']);

    $this->reindex->start('a', 'b', params: ['wait_for_completion' => true]);

    expect($this->fake->last()['query'])->toBe(['wait_for_completion' => 'false']);
});

it('throws without a task id in the answer', function (): void {
    $this->fake->push(['took' => 5]);

    $this->reindex->start('a', 'b');
})->throws(TaskFailedException::class);

it('has a Future twin', function (): void {
    $this->fake->push(['task' => 'n:1']);

    expect($this->reindex->startAsync('a', 'b')->await()->id)->toBe('n:1');
});

it('polls the task until it completed', function (): void {
    $this->fake->push(['task' => 'node1:42'])
        ->push(['completed' => false, 'task' => ['id' => 42]])
        ->push(['completed' => false, 'task' => ['id' => 42]])
        ->push(['completed' => true, 'response' => ['total' => 10, 'created' => 10, 'failures' => []]]);

    $response = $this->reindex->start('a', 'b')->wait(0.001);

    expect($response['response']['created'])->toBe(10)
        ->and($this->fake->requests())->toHaveCount(4)
        ->and($this->fake->last()['method'])->toBe('GET')
        ->and($this->fake->last()['path'])->toBe('/_tasks/node1:42');
});

it('throws when the task completed with failures', function (): void {
    $this->fake->push(['task' => 'n:1'])
        ->push(['completed' => true, 'response' => ['failures' => [['cause' => ['type' => 'mapper_parsing_exception']]]]]);

    $this->reindex->start('a', 'b')->wait(0.001);
})->throws(TaskFailedException::class, 'mapper_parsing_exception');

it('throws when the task completed with an error', function (): void {
    $this->fake->push(['task' => 'n:1'])
        ->push(['completed' => true, 'error' => ['type' => 'search_phase_execution_exception', 'reason' => 'boom']]);

    $this->reindex->start('a', 'b')->wait(0.001);
})->throws(TaskFailedException::class, 'boom');

it('throws when the task is still running after the timeout', function (): void {
    $this->fake->push(['task' => 'n:1'])
        ->respondUsing(fn (): array => ['completed' => false]);

    $this->reindex->start('a', 'b')->wait(0.005, 0.03);
})->throws(WaitTimeoutException::class, 'n:1');

it('reports the status and cancels the task', function (): void {
    $this->fake->push(['task' => 'n:1'])->push(['completed' => false])->push(['nodes' => []]);

    $task = $this->reindex->start('a', 'b');

    expect($task->status()['completed'])->toBeFalse()
        ->and($this->fake->last()['path'])->toBe('/_tasks/n:1');

    $task->cancel();

    expect($this->fake->last()['method'])->toBe('POST')
        ->and($this->fake->last()['path'])->toBe('/_tasks/n:1/_cancel');
});
