<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\AsyncSearchHandle;
use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;
use Fledge\Elasticsearch\Client\Exceptions\WaitTimeoutException;
use Fledge\Elasticsearch\Client\Namespaces\AsyncSearch;

beforeEach(function (): void {
    $this->client = Client::fake();
    $this->fake = $this->client->faked();
    $this->search = new AsyncSearch($this->client);
});

it('submits to the index path with the body and query params', function (): void {
    $this->fake->push(['id' => 'abc', 'is_running' => true, 'response' => []]);

    $handle = $this->search->submit('posts', ['query' => ['match_all' => (object) []]], [
        'wait_for_completion_timeout' => '1s',
        'keep_on_completion' => true,
        'unknown' => 'dropped',
    ]);

    expect($handle)->toBeInstanceOf(AsyncSearchHandle::class)
        ->and($handle->id)->toBe('abc')
        ->and($handle->isRunning())->toBeTrue()
        ->and($this->fake->last()['method'])->toBe('POST')
        ->and($this->fake->last()['path'])->toBe('/posts/_async_search')
        ->and($this->fake->last()['query'])->toBe(['wait_for_completion_timeout' => '1s', 'keep_on_completion' => 'true'])
        ->and($this->fake->lastBody())->toHaveKey('query');
});

it('submits to all indices without an index and joins a list', function (): void {
    $this->fake->push(['id' => 'a', 'is_running' => false])->push(['id' => 'b', 'is_running' => false]);

    $this->search->submit(null);
    expect($this->fake->last()['path'])->toBe('/_async_search');

    $this->search->submit(['a', 'b']);
    expect($this->fake->last()['path'])->toBe('/a,b/_async_search');
});

it('gets, reports the status of and deletes a search', function (): void {
    $this->fake->push(['is_running' => false])->push(['is_running' => false, 'completion_status' => 200])->push(['acknowledged' => true]);

    $this->search->get('abc', ['keep_alive' => '2d']);
    expect($this->fake->last()['method'])->toBe('GET')
        ->and($this->fake->last()['path'])->toBe('/_async_search/abc')
        ->and($this->fake->last()['query'])->toBe(['keep_alive' => '2d']);

    $this->search->status('abc');
    expect($this->fake->last()['path'])->toBe('/_async_search/status/abc');

    $this->search->delete('abc');
    expect($this->fake->last()['method'])->toBe('DELETE')
        ->and($this->fake->last()['path'])->toBe('/_async_search/abc');
});

it('requires an id', function (): void {
    $this->search->get('');
})->throws(MissingParameterException::class);

it('returns at once when the submit already finished', function (): void {
    $this->fake->push(['is_running' => false, 'response' => ['hits' => ['hits' => []]]]);

    $handle = $this->search->submit('posts');
    $response = $handle->wait(0.001);

    expect($handle->id)->toBeNull()
        ->and($response['is_running'])->toBeFalse()
        ->and($this->fake->requests())->toHaveCount(1);
});

it('polls until the search is no longer running', function (): void {
    $this->fake->push(['id' => 'abc', 'is_running' => true])
        ->push(['id' => 'abc', 'is_running' => true])
        ->push(['id' => 'abc', 'is_running' => false, 'response' => ['took' => 3]]);

    $handle = $this->search->submit('posts');
    $response = $handle->wait(0.001);

    expect($response['response']['took'])->toBe(3)
        ->and($handle->isRunning())->toBeFalse()
        ->and($handle->response())->toBe($response)
        ->and($this->fake->requests())->toHaveCount(3)
        ->and($this->fake->last()['method'])->toBe('GET')
        ->and($this->fake->last()['path'])->toBe('/_async_search/abc');
});

it('throws when the search is still running after the timeout', function (): void {
    $this->fake->push(['id' => 'abc', 'is_running' => true])
        ->respondUsing(fn (): array => ['id' => 'abc', 'is_running' => true]);

    $this->search->submit('posts')->wait(0.005, 0.03);
})->throws(WaitTimeoutException::class, 'abc');

it('cancels by deleting the search', function (): void {
    $this->fake->push(['id' => 'abc', 'is_running' => true])->push(['acknowledged' => true]);

    $handle = $this->search->submit('posts');
    $handle->cancel();

    expect($this->fake->last()['method'])->toBe('DELETE')
        ->and($this->fake->last()['path'])->toBe('/_async_search/abc')
        ->and($handle->isRunning())->toBeFalse();
});

it('has Future twins', function (): void {
    $this->fake->push(['id' => 'abc', 'is_running' => false]);

    $handle = $this->search->submitAsync('posts')->await();

    expect($handle)->toBeInstanceOf(AsyncSearchHandle::class);
});
