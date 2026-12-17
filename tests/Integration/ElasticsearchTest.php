<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\ClientResponseException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Refresh;
use Fledge\Elasticsearch\Query\Retrievers;
use Illuminate\Support\Facades\DB;

// Against a real Elasticsearch 9.5 at ES_HOST (default http://127.0.0.1:9200).

beforeEach(function (): void {
    $this->client = Client::fromConfig(['hosts' => [getenv('ES_HOST') ?: 'http://127.0.0.1:9200']]);

    // Once per run: the rrf and linear retrievers need a trial license.
    static $trialStarted = false;

    if (! $trialStarted) {
        $trialStarted = true;

        try {
            $this->client->request(HttpMethod::Post, '/_license/start_trial', ['acknowledge' => 'true']);
        } catch (Throwable) {
            // Already started or already used: the license is what it is.
        }
    }

    $this->index = 'fledge-es-test-'.bin2hex(random_bytes(4));
});

afterEach(function (): void {
    $this->client->request(HttpMethod::Delete, '/'.$this->index, ['ignore_unavailable' => true]);
});

it('bulk indexes and searches with query params', function (): void {
    $bulk = $this->client->bulk([
        'index' => $this->index,
        'refresh' => Refresh::True,
        'body' => [
            ['index' => ['_id' => '1']], ['title' => 'Fledge one', 'n' => 1],
            ['index' => ['_id' => '2']], ['title' => 'Fledge two', 'n' => 2],
        ],
    ]);

    expect($bulk['errors'])->toBeFalse();

    $result = $this->client->search([
        'index' => $this->index,
        '_source_includes' => ['title'],
        'timeout' => '5s',
        'body' => ['query' => ['match' => ['title' => 'two']], 'track_total_hits' => true],
    ]);

    expect($result['hits']['total']['value'])->toBe(1)
        ->and($result['hits']['hits'][0]['_source'])->toBe(['title' => 'Fledge two'])
        ->and($result['timed_out'])->toBeFalse();
})->group('integration');

it('maps a missing index to ClientResponseException with the ES error JSON', function (): void {
    try {
        $this->client->search(['index' => $this->index.'-missing']);
        $this->fail('Expected a ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(404)
            ->and($e->getMessage())->toStartWith('404 Not Found: {')
            ->and($e->isMissingIndex())->toBeTrue();
    }
})->group('integration');

it('reads HEAD requests as booleans without throwing', function (): void {
    expect($this->client->request(HttpMethod::Head, '/'.$this->index)->asBool())->toBeFalse();

    $this->client->request(HttpMethod::Put, '/'.$this->index);

    expect($this->client->request(HttpMethod::Head, '/'.$this->index)->asBool())->toBeTrue();
})->group('integration');

it('runs searches concurrently and scrolls', function (): void {
    $this->client->bulk([
        'index' => $this->index,
        'refresh' => true,
        'body' => array_merge(...array_map(fn (int $i): array => [['index' => (object) []], ['n' => $i]], range(1, 30))),
    ]);

    [$all, $first] = Client::concurrently(
        fn () => $this->client->searchAsync(['index' => $this->index, 'body' => ['size' => 0, 'track_total_hits' => true]]),
        fn () => $this->client->search(['index' => $this->index, 'scroll' => '1m', 'body' => ['size' => 10, 'sort' => ['_doc']]]),
    );

    expect($all['hits']['total']['value'])->toBe(30)
        ->and($first['hits']['hits'])->toHaveCount(10)
        ->and($first['_scroll_id'])->toBeString();
})->group('integration');

it('does CRUD with the typed endpoints', function (): void {
    $this->client->index(['index' => $this->index, 'id' => '1', 'body' => ['n' => 1], 'refresh' => true]);
    $this->client->create(['index' => $this->index, 'id' => '2', 'body' => ['n' => 2]]);
    $this->client->update(['index' => $this->index, 'id' => '1', 'body' => ['doc' => ['n' => 10]], 'refresh' => true]);

    expect($this->client->get(['index' => $this->index, 'id' => '1'])['_source']['n'])->toBe(10)
        ->and($this->client->exists(['index' => $this->index, 'id' => '2'])->asBool())->toBeTrue()
        ->and($this->client->mget(['index' => $this->index, 'body' => ['ids' => ['1', '2']]])['docs'])->toHaveCount(2)
        ->and($this->client->count(['index' => $this->index])['count'])->toBe(2);

    $this->client->delete(['index' => $this->index, 'id' => '2', 'refresh' => true]);
    $this->client->updateByQuery(['index' => $this->index, 'refresh' => true, 'conflicts' => 'proceed', 'body' => ['script' => ['source' => 'ctx._source.n = 1']]]);

    expect($this->client->get(['index' => $this->index, 'id' => '1'])['_source']['n'])->toBe(1);

    $deleted = $this->client->deleteByQuery(['index' => $this->index, 'refresh' => true, 'body' => ['query' => ['match_all' => (object) []]]]);

    expect($deleted['deleted'])->toBe(1);
})->group('integration');

it('runs msearch and field caps', function (): void {
    $this->client->index(['index' => $this->index, 'id' => '1', 'body' => ['n' => 1], 'refresh' => true]);

    $multi = $this->client->msearch(['body' => [
        ['index' => $this->index], ['query' => ['match_all' => (object) []]],
        ['index' => $this->index], ['query' => ['term' => ['n' => 99]]],
    ]]);

    expect($multi['responses'])->toHaveCount(2)
        ->and($multi['responses'][0]['hits']['hits'])->toHaveCount(1)
        ->and($multi['responses'][1]['hits']['hits'])->toHaveCount(0)
        ->and($this->client->fieldCaps(['index' => $this->index, 'fields' => 'n'])['fields'])->toHaveKey('n');
})->group('integration');

it('pages with scroll and a point in time', function (): void {
    $this->client->bulk([
        'index' => $this->index,
        'refresh' => true,
        'body' => array_merge(...array_map(fn (int $i): array => [['index' => (object) []], ['n' => $i]], range(1, 5))),
    ]);

    $first = $this->client->search(['index' => $this->index, 'scroll' => '1m', 'body' => ['size' => 2, 'sort' => ['_doc']]]);
    $next = $this->client->scroll(['body' => ['scroll_id' => $first['_scroll_id'], 'scroll' => '1m']]);

    expect($next['hits']['hits'])->toHaveCount(2);

    $this->client->clearScroll(['body' => ['scroll_id' => $first['_scroll_id']]]);

    $pit = $this->client->openPointInTime(['index' => $this->index, 'keep_alive' => '1m'])['id'];
    $page = $this->client->search(['body' => ['size' => 3, 'pit' => ['id' => $pit, 'keep_alive' => '1m'], 'sort' => ['_shard_doc']]]);

    expect($page['hits']['hits'])->toHaveCount(3)
        ->and($this->client->closePointInTime(['body' => ['id' => $pit]])['succeeded'])->toBeTrue();
})->group('integration');

it('manages indices, aliases and index templates', function (): void {
    $this->client->indices()->create(['index' => $this->index, 'body' => ['mappings' => ['properties' => ['n' => ['type' => 'integer']]]]]);
    $this->client->indices()->putMapping(['index' => $this->index, 'body' => ['properties' => ['t' => ['type' => 'keyword']]]]);
    $this->client->indices()->putSettings(['index' => $this->index, 'body' => ['index' => ['refresh_interval' => '2s']]]);
    $this->client->indices()->updateAliases(['body' => ['actions' => [['add' => ['index' => $this->index, 'alias' => $this->index.'-al']]]]]);

    expect($this->client->indices()->exists(['index' => $this->index])->asBool())->toBeTrue()
        ->and($this->client->indices()->getMapping(['index' => $this->index])[$this->index]['mappings']['properties'])->toHaveKeys(['n', 't'])
        ->and($this->client->indices()->getFieldMapping(['index' => $this->index, 'fields' => 'n'])[$this->index]['mappings'])->toHaveKey('n')
        ->and($this->client->indices()->getSettings(['index' => $this->index])[$this->index]['settings']['index']['refresh_interval'])->toBe('2s')
        ->and($this->client->indices()->getAlias(['name' => $this->index.'-al'])[$this->index]['aliases'])->toHaveKey($this->index.'-al')
        ->and($this->client->cluster()->health(['index' => $this->index, 'timeout' => '5s'])['status'])->toBeString();

    $this->client->indices()->refresh(['index' => $this->index]);
    $this->client->indices()->forcemerge(['index' => $this->index]);

    $template = $this->index.'-tpl';
    $this->client->indices()->putIndexTemplate(['name' => $template, 'body' => ['index_patterns' => [$template.'-*'], 'template' => ['settings' => ['number_of_shards' => 1]]]]);

    expect($this->client->indices()->existsIndexTemplate(['name' => $template])->asBool())->toBeTrue()
        ->and($this->client->indices()->getIndexTemplate(['name' => $template])['index_templates'])->toHaveCount(1);

    $this->client->indices()->deleteIndexTemplate(['name' => $template]);

    expect($this->client->indices()->existsIndexTemplate(['name' => $template])->asBool())->toBeFalse();

    try {
        $this->client->indices()->getAlias(['name' => 'no-such-alias-'.$this->index]);
        $this->fail('expected a ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(404);
    }
})->group('integration');

it('closes and reopens an index', function (): void {
    $this->client->indices()->create(['index' => $this->index, 'body' => ['settings' => ['number_of_replicas' => 0]]]);

    expect($this->client->indices()->close(['index' => $this->index, 'wait_for_active_shards' => 1])['acknowledged'])->toBeTrue()
        ->and($this->client->indices()->getSettings(['index' => $this->index, 'name' => 'index.verified_before_close'])[$this->index]['settings']['index']['verified_before_close'])->toBe('true')
        ->and($this->client->indices()->open(['index' => $this->index, 'wait_for_active_shards' => 1])['acknowledged'])->toBeTrue()
        ->and($this->client->count(['index' => $this->index])['count'])->toBe(0);
})->group('integration');

it('manages ILM policies, data streams and rollover', function (): void {
    $policy = $this->index.'-policy';
    $template = $this->index.'-tpl';
    $stream = $this->index.'-ds';

    try {
        $this->client->ilm()->putLifecycle(['policy' => $policy, 'body' => ['policy' => ['phases' => [
            'hot' => ['actions' => ['rollover' => ['max_primary_shard_size' => '1gb']]],
            'delete' => ['min_age' => '30d', 'actions' => ['delete' => (object) []]],
        ]]]]);
        $this->client->indices()->putIndexTemplate(['name' => $template, 'body' => [
            'index_patterns' => [$stream.'*'],
            'data_stream' => (object) [],
            'priority' => 500,
            'template' => ['settings' => ['number_of_replicas' => 0, 'index.lifecycle.name' => $policy]],
        ]]);

        expect($this->client->ilm()->getLifecycle(['policy' => $policy])[$policy]['policy']['phases'])->toHaveKeys(['hot', 'delete'])
            ->and($this->client->ilm()->getLifecycle()->asArray())->toHaveKey($policy)
            ->and($this->client->indices()->createDataStream(['name' => $stream])['acknowledged'])->toBeTrue();

        $this->client->index(['index' => $stream, 'op_type' => 'create', 'refresh' => true, 'body' => ['@timestamp' => '2026-12-17T12:00:00Z', 'n' => 1]]);
        $streams = $this->client->indices()->getDataStream(['name' => $stream])['data_streams'];
        $rollover = $this->client->indices()->rollover(['alias' => $stream]);
        $explain = $this->client->ilm()->explainLifecycle(['index' => $stream])['indices'];

        expect($streams)->toHaveCount(1)
            ->and($streams[0]['name'])->toBe($stream)
            ->and($streams[0]['generation'])->toBe(1)
            ->and($rollover['rolled_over'])->toBeTrue()
            ->and($rollover['new_index'])->toEndWith('-000002')
            ->and($this->client->indices()->getDataStream(['name' => $stream])['data_streams'][0]['generation'])->toBe(2)
            ->and($explain)->toHaveCount(2)
            ->and(array_column($explain, 'policy'))->toBe([$policy, $policy])
            ->and($this->client->indices()->deleteDataStream(['name' => $stream])['acknowledged'])->toBeTrue()
            ->and($this->client->indices()->getDataStream(['name' => $stream.'*'])['data_streams'])->toBe([])
            ->and($this->client->indices()->deleteIndexTemplate(['name' => $template])['acknowledged'])->toBeTrue()
            ->and($this->client->ilm()->deleteLifecycle(['policy' => $policy])['acknowledged'])->toBeTrue();
    } finally {
        foreach (['/_data_stream/'.$stream, '/_index_template/'.$template, '/_ilm/policy/'.$policy] as $path) {
            try {
                $this->client->request(HttpMethod::Delete, $path);
            } catch (ClientResponseException) {
                // Already gone.
            }
        }
    }

    expect(fn () => $this->client->ilm()->getLifecycle(['policy' => $policy]))
        ->toThrow(ClientResponseException::class);
})->group('integration');

it('manages ingest pipelines and enrich policies', function (): void {
    $pipeline = $this->index.'-pipe';
    $this->client->ingest()->putPipeline(['id' => $pipeline, 'body' => ['processors' => [['set' => ['field' => 'seen', 'value' => true]]]]]);
    $this->client->index(['index' => $this->index, 'id' => '1', 'pipeline' => $pipeline, 'refresh' => true, 'body' => ['n' => 1]]);

    expect($this->client->ingest()->getPipeline(['id' => $pipeline])->asArray())->toHaveKey($pipeline)
        ->and($this->client->get(['index' => $this->index, 'id' => '1'])['_source']['seen'])->toBeTrue();

    $this->client->ingest()->deletePipeline(['id' => $pipeline]);

    $policy = $this->index.'-policy';
    $this->client->enrich()->putPolicy(['name' => $policy, 'body' => ['match' => ['indices' => $this->index, 'match_field' => 'n', 'enrich_fields' => ['seen']]]]);

    expect($this->client->enrich()->getPolicy(['name' => $policy])['policies'])->toHaveCount(1)
        ->and($this->client->enrich()->executePolicy(['name' => $policy])['status']['phase'])->toBe('COMPLETE');

    $this->client->enrich()->deletePolicy(['name' => $policy]);
})->group('integration');

it('runs an ES|QL builder query with stats', function (): void {
    $this->client->bulk([
        'index' => $this->index,
        'refresh' => true,
        'body' => [
            ['index' => (object) []], ['category' => 'surf', 'price' => 10],
            ['index' => (object) []], ['category' => 'surf', 'price' => 20],
            ['index' => (object) []], ['category' => 'skate', 'price' => 5],
        ],
    ]);

    $rows = $this->client->esql()->from($this->index)
        ->where('price', '>=', 5)
        ->stats('count = COUNT(*), total = SUM(price)', by: 'category.keyword')
        ->sortDesc('count')
        ->limit(10)
        ->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->first()['count'])->toBe(2)
        ->and($rows->first()['category.keyword'])->toBe('surf')
        ->and((float) $rows->first()['total'])->toBe(30.0);

    $query = $this->client->esql()->query(
        'FROM '.$this->index.' | WHERE category.keyword == ?category | STATS count = COUNT(*)',
        ['category' => 'skate'],
    );

    expect($query->first()['count'])->toBe(1);
})->group('integration');

it('reindexes in the background and waits for the task', function (): void {
    $destination = $this->index.'-copy';

    try {
        $this->client->bulk([
            'index' => $this->index,
            'refresh' => true,
            'body' => array_merge(...array_map(fn (int $i): array => [['index' => (object) []], ['n' => $i]], range(1, 20))),
        ]);

        $task = $this->client->reindexTask(from: $this->index, to: $destination, params: ['refresh' => true]);
        $done = $task->wait(pollInterval: 0.2, timeout: 60);

        expect($task->id)->toBeString()
            ->and($done['completed'])->toBeTrue()
            ->and($done['response']['created'])->toBe(20)
            ->and($this->client->count(['index' => $destination])['count'])->toBe(20);
    } finally {
        $this->client->request(HttpMethod::Delete, '/'.$destination, ['ignore_unavailable' => true]);
    }
})->group('integration');

it('searches dense vectors with knn and hybrid retrievers', function (): void {
    $this->client->indices()->create(['index' => $this->index, 'body' => ['mappings' => ['properties' => [
        'title' => ['type' => 'text'],
        'embedding' => ['type' => 'dense_vector', 'dims' => 3, 'index' => true, 'similarity' => 'cosine'],
    ]]]]);
    $this->client->bulk([
        'index' => $this->index,
        'refresh' => true,
        'body' => [
            ['index' => ['_id' => '1']], ['title' => 'lisbon flights', 'embedding' => [1.0, 0.0, 0.0]],
            ['index' => ['_id' => '2']], ['title' => 'porto hotels', 'embedding' => [0.0, 1.0, 0.0]],
            ['index' => ['_id' => '3']], ['title' => 'madrid trains', 'embedding' => [0.0, 0.0, 1.0]],
        ],
    ]);

    config()->set('database.connections.es_integration', [
        'driver' => 'elasticsearch',
        'hosts' => [getenv('ES_HOST') ?: 'http://127.0.0.1:9200'],
        'options' => ['bypass_map_validation' => true],
    ]);
    DB::purge('es_integration');
    $table = fn () => DB::connection('es_integration')->setClient($this->client)->table($this->index);

    $nearest = $table()->knn('embedding', [0.9, 0.1, 0.0], k: 1, candidates: 3)->get();

    expect($nearest)->toHaveCount(1)
        ->and($nearest->first()['title'])->toBe('lisbon flights');

    try {
        $hybrid = $table()
            ->hybrid(fn (Retrievers $r) => $r
                ->standard(fn ($q) => $q->where('title', 'porto'))
                ->knn('embedding', [0.9, 0.1, 0.0], k: 3)
            )
            ->get();
    } catch (Throwable $e) {
        // RRF needs an Enterprise or trial license (Basic answers 403 "license non-compliant").
        if (str_contains($e->getMessage(), 'license') || $e->getCode() === 403) {
            $this->markTestSkipped('The rrf retriever is not available: '.$e->getMessage());
        }

        throw $e;
    }

    expect($hybrid->pluck('title')->all())->toContain('lisbon flights', 'porto hotels');
})->group('integration');

it('searches a semantic_text field when an inference endpoint is available', function (): void {
    $inferenceId = $this->index.'-e5';

    try {
        $this->client->inference()->put(
            $inferenceId,
            task: 'text_embedding',
            service: 'elasticsearch',
            settings: ['model_id' => '.multilingual-e5-small', 'num_allocations' => 1, 'num_threads' => 1],
            params: ['timeout' => '120s'],
        );
        $vectors = $this->client->inference()->embed($inferenceId, ['lisbon', 'porto']);
    } catch (Throwable $e) {
        $this->markTestSkipped('No usable inference endpoint: '.$e->getMessage());
    }

    try {
        expect($vectors)->toHaveCount(2)
            ->and($vectors->first())->not->toBeEmpty();

        $this->client->indices()->create(['index' => $this->index, 'body' => ['mappings' => ['properties' => [
            'body' => ['type' => 'semantic_text', 'inference_id' => $inferenceId],
        ]]]]);
        $this->client->bulk([
            'index' => $this->index,
            'refresh' => true,
            'body' => [
                ['index' => ['_id' => '1']], ['body' => 'cheap flights to Lisbon'],
                ['index' => ['_id' => '2']], ['body' => 'a recipe for sourdough bread'],
            ],
        ]);

        $hits = $this->client->search(['index' => $this->index, 'body' => ['query' => ['semantic' => ['field' => 'body', 'query' => 'airfare to Portugal']]]]);

        expect($hits['hits']['hits'][0]['_id'])->toBe('1');
    } finally {
        $this->client->request(HttpMethod::Delete, '/'.$this->index, ['ignore_unavailable' => true]);
        $this->client->inference()->delete($inferenceId, force: true);
    }
})->group('integration');

it('lists and cancels tasks', function (): void {
    $this->client->index(['index' => $this->index, 'id' => '1', 'body' => ['n' => 1], 'refresh' => true]);

    $task = $this->client->deleteByQuery([
        'index' => $this->index,
        'wait_for_completion' => false,
        'body' => ['query' => ['match_all' => (object) []]],
    ])['task'];

    expect($this->client->tasks()->list(['detailed' => true])->asArray())->toHaveKey('nodes');

    try {
        $this->client->tasks()->get(['task_id' => $task]);
        $this->client->tasks()->cancel(['task_id' => $task]);
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBeIn([400, 404]); // the task already finished
    }
})->group('integration');
