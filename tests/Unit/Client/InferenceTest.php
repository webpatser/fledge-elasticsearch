<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Namespaces\Inference;
use Fledge\Elasticsearch\Client\Response;
use Illuminate\Support\Collection;

beforeEach(function (): void {
    $this->client = Client::fake();
    $this->fake = $this->client->faked();
    $this->inference = new Inference($this->client);
});

it('puts an endpoint with only the given optional settings', function (): void {
    $this->fake->push(['inference_id' => 'e5']);

    $response = $this->inference->put('e5', task: 'text_embedding', service: 'elasticsearch', settings: ['model_id' => '.multilingual-e5-small', 'num_threads' => 1], params: ['timeout' => '30s']);

    expect($response)->toBeInstanceOf(Response::class)
        ->and($this->fake->last())->toMatchArray(['method' => 'PUT', 'path' => '/_inference/text_embedding/e5', 'query' => ['timeout' => '30s']])
        ->and($this->fake->lastBody())->toBe([
            'service' => 'elasticsearch',
            'service_settings' => ['model_id' => '.multilingual-e5-small', 'num_threads' => 1],
        ]);
});

it('puts task and chunking settings when given', function (): void {
    $this->inference->put('r', task: 'rerank', service: 'cohere', settings: ['api_key' => 'k'], taskSettings: ['top_n' => 3], chunkingSettings: ['strategy' => 'word']);

    expect($this->fake->lastBody())->toBe([
        'service' => 'cohere',
        'service_settings' => ['api_key' => 'k'],
        'task_settings' => ['top_n' => 3],
        'chunking_settings' => ['strategy' => 'word'],
    ]);
});

it('gets endpoints', function (?string $id, ?string $task, string $path): void {
    $this->inference->get($id, $task);

    expect($this->fake->last())->toMatchArray(['method' => 'GET', 'path' => $path]);
})->with([
    'all' => [null, null, '/_inference/_all'],
    'one' => ['e5', null, '/_inference/e5'],
    'task and id' => ['e5', 'text_embedding', '/_inference/text_embedding/e5'],
    'task only' => [null, 'rerank', '/_inference/rerank/_all'],
]);

it('deletes an endpoint with force and dry run flags', function (): void {
    $this->inference->delete('e5', task: 'text_embedding', force: true, dryRun: true);

    expect($this->fake->last())->toMatchArray(['method' => 'DELETE', 'path' => '/_inference/text_embedding/e5', 'query' => ['force' => 'true', 'dry_run' => 'true']]);

    $this->inference->delete('e5');

    expect($this->fake->last())->toMatchArray(['method' => 'DELETE', 'path' => '/_inference/e5', 'query' => []]);
});

it('updates an endpoint', function (): void {
    $this->inference->update('e5', ['service_settings' => ['num_threads' => 2]], task: 'text_embedding');

    expect($this->fake->last())->toMatchArray(['method' => 'PUT', 'path' => '/_inference/text_embedding/e5/_update'])
        ->and($this->fake->lastBody())->toBe(['service_settings' => ['num_threads' => 2]]);

    $this->inference->update('e5', ['service_settings' => []]);

    expect($this->fake->last()['path'])->toBe('/_inference/e5/_update');
});

it('infers generically', function (): void {
    $this->inference->infer('e5', ['a', 'b'], task: 'text_embedding', query: 'q', taskSettings: ['input_type' => 'search'], params: ['timeout' => '10s']);

    expect($this->fake->last())->toMatchArray(['method' => 'POST', 'path' => '/_inference/text_embedding/e5', 'query' => ['timeout' => '10s']])
        ->and($this->fake->lastBody())->toBe(['input' => ['a', 'b'], 'query' => 'q', 'task_settings' => ['input_type' => 'search']]);

    $this->inference->infer('e5', 'one');

    expect($this->fake->last()['path'])->toBe('/_inference/e5')
        ->and($this->fake->lastBody())->toBe(['input' => 'one']);
});

it('embeds into a collection of vectors', function (): void {
    $this->fake->push(['text_embedding' => [['embedding' => [0.1, 0.2]], ['embedding' => [0.3, 0.4]]]]);

    $vectors = $this->inference->embed('e5', ['first text', 'second'], taskSettings: ['input_type' => 'ingest']);

    expect($vectors)->toBeInstanceOf(Collection::class)
        ->and($vectors->all())->toBe([[0.1, 0.2], [0.3, 0.4]])
        ->and($this->fake->last()['path'])->toBe('/_inference/text_embedding/e5')
        ->and($this->fake->lastBody())->toBe(['input' => ['first text', 'second'], 'task_settings' => ['input_type' => 'ingest']]);
});

it('embeds byte and bit endpoints', function (string $key): void {
    $this->fake->push([$key => [['embedding' => [1, -2, 3]], ['embedding' => [4, 5, 6]]]]);

    expect($this->inference->embed('e5', ['a', 'b'])->all())->toBe([[1, -2, 3], [4, 5, 6]]);
})->with(['text_embedding_bytes', 'text_embedding_bits']);

it('throws when an embed response holds no embedding key', function (): void {
    $this->fake->push(['completion' => [['result' => 'x']]]);

    $this->inference->embed('e5', 'a');
})->throws(UnexpectedValueException::class, 'text_embedding_bits');

it('sparse embeds into token weight maps', function (): void {
    $this->fake->push(['sparse_embedding' => [['is_truncated' => false, 'embedding' => ['lisbon' => 1.5, 'flight' => 0.5]]]]);

    $vectors = $this->inference->sparseEmbed('elser', 'cheap flights');

    expect($vectors->all())->toBe([['lisbon' => 1.5, 'flight' => 0.5]])
        ->and($this->fake->last()['path'])->toBe('/_inference/sparse_embedding/elser');
});

it('completes to a string for one input and a collection for many', function (): void {
    $this->fake->push(['completion' => [['result' => 'Hello']]]);

    expect($this->inference->completion('chat', 'Hi', taskSettings: ['temperature' => 0]))->toBe('Hello')
        ->and($this->fake->last()['path'])->toBe('/_inference/completion/chat')
        ->and($this->fake->lastBody())->toBe(['input' => 'Hi', 'task_settings' => ['temperature' => 0]]);

    $this->fake->push(['completion' => [['result' => 'A']]]);

    expect($this->inference->completion('chat', ['Hi']))->toBe('A');

    $this->fake->push(['completion' => [['result' => 'A'], ['result' => 'B']]]);

    $many = $this->inference->completion('chat', ['x', 'y']);

    expect($many)->toBeInstanceOf(Collection::class)->and($many->all())->toBe(['A', 'B']);
});

it('reranks into index score text rows in the order returned', function (): void {
    $this->fake->push(['rerank' => [
        ['index' => 1, 'relevance_score' => 0.9, 'text' => 'b'],
        ['index' => 0, 'relevance_score' => 0.2],
    ]]);

    $rows = $this->inference->rerank('rr', 'query', ['a', 'b'], topN: 2);

    expect($rows->all())->toBe([
        ['index' => 1, 'score' => 0.9, 'text' => 'b'],
        ['index' => 0, 'score' => 0.2, 'text' => null],
    ])
        ->and($this->fake->last()['path'])->toBe('/_inference/rerank/rr')
        ->and($this->fake->lastBody())->toBe(['input' => ['a', 'b'], 'query' => 'query', 'task_settings' => ['top_n' => 2]]);
});

it('has an async twin for every method', function (): void {
    $this->fake->push([])->push([])->push([])->push([])->push([])
        ->push(['text_embedding' => [['embedding' => [1.5]]]])
        ->push(['sparse_embedding' => [['embedding' => ['t' => 1.5]]]])
        ->push(['completion' => [['result' => 'ok']]])
        ->push(['rerank' => [['index' => 0, 'relevance_score' => 0.5]]]);

    expect($this->inference->putAsync('e', 'text_embedding', 'elasticsearch')->await())->toBeInstanceOf(Response::class)
        ->and($this->inference->getAsync()->await())->toBeInstanceOf(Response::class)
        ->and($this->inference->deleteAsync('e')->await())->toBeInstanceOf(Response::class)
        ->and($this->inference->updateAsync('e', [])->await())->toBeInstanceOf(Response::class)
        ->and($this->inference->inferAsync('e', 'x')->await())->toBeInstanceOf(Response::class)
        ->and($this->inference->embedAsync('e', 'x')->await()->all())->toBe([[1.5]])
        ->and($this->inference->sparseEmbedAsync('e', 'x')->await()->all())->toBe([['t' => 1.5]])
        ->and($this->inference->completionAsync('e', 'x')->await())->toBe('ok')
        ->and($this->inference->rerankAsync('e', 'q', ['a'])->await()->all())->toBe([['index' => 0, 'score' => 0.5, 'text' => null]]);
});
