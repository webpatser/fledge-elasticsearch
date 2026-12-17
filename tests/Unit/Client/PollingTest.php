<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\TaskFailedException;
use Fledge\Elasticsearch\Client\Exceptions\WaitTimeoutException;
use Fledge\Elasticsearch\Client\Namespaces\AsyncSearch;
use Fledge\Elasticsearch\Client\PendingTask;
use Fledge\Elasticsearch\Client\Poller;

beforeEach(function (): void {
    $this->client = Client::fake();
    $this->fake = $this->client->faked();
});

it('rejects a zero or negative poll interval', function (float $interval): void {
    Poller::until(fn (): bool => false, fn (): null => null, $interval, null, 'x');
})->with([0.0, -1.0])->throws(InvalidArgumentException::class);

it('rejects a zero poll interval on every wait()', function (): void {
    $this->fake->push(['id' => 'a', 'is_running' => true]);
    $handle = new AsyncSearch($this->client)->submit('posts');

    expect(fn () => $handle->wait(0.0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new PendingTask($this->client, 'n:1')->wait(0.0))->toThrow(InvalidArgumentException::class);
});

it('throws WaitTimeoutException on a deadline in every poller', function (): void {
    $this->fake->push(['id' => 'a', 'is_running' => true])
        ->respondUsing(fn (): array => ['is_running' => true, 'completed' => false]);

    expect(fn () => new AsyncSearch($this->client)->submit('posts')->wait(0.005, 0.02))->toThrow(WaitTimeoutException::class)
        ->and(fn () => new PendingTask($this->client, 'n:1')->wait(0.005, 0.02))->toThrow(WaitTimeoutException::class);
});

it('long-polls an async search with wait_for_completion_timeout', function (): void {
    $this->fake->push(['id' => 'a', 'is_running' => true])->push(['id' => 'a', 'is_running' => false]);

    new AsyncSearch($this->client)->submit('posts')->wait(0.25);

    expect($this->fake->last()['query'])->toBe(['wait_for_completion_timeout' => '250ms']);
});

it('throws when the task was cancelled', function (): void {
    $this->fake->push(['completed' => true, 'response' => ['canceled' => 'by user request']]);

    new PendingTask($this->client, 'n:1')->wait(0.001);
})->throws(TaskFailedException::class, 'cancelled');

it('does not send a submit as read only', function (): void {
    $this->fake->push(['id' => 'a', 'is_running' => false]);

    new AsyncSearch($this->client)->submit('posts');

    expect($this->fake->sent()[0]->readOnly)->toBeFalse();
});
