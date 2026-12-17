<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\ClientResponseException;
use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Tests\Support\StubTransport;

beforeEach(function (): void {
    $this->transport = new StubTransport;
    $this->client = new Client($this->transport);
});

dataset('endpoints', [
    'msearch' => [fn (Client $c) => $c->msearch(['index' => 'a', 'body' => [['index' => 'a'], ['query' => ['match_all' => (object) []]]], 'max_concurrent_searches' => 3]), HttpMethod::Post, '/a/_msearch', ['max_concurrent_searches' => '3'], "{\"index\":\"a\"}\n{\"query\":{\"match_all\":{}}}\n"],
    'count' => [fn (Client $c) => $c->count(['index' => ['a', 'b'], 'body' => ['query' => ['match_all' => (object) []]], 'terminate_after' => 5]), HttpMethod::Post, '/a%2Cb/_count', ['terminate_after' => '5'], '{"query":{"match_all":{}}}'],
    'count without body' => [fn (Client $c) => $c->count([]), HttpMethod::Get, '/_count', [], null],
    'get' => [fn (Client $c) => $c->get(['index' => 'a', 'id' => '1', '_source_includes' => ['x', 'y'], 'realtime' => false]), HttpMethod::Get, '/a/_doc/1', ['realtime' => 'false', '_source_includes' => 'x,y'], null],
    'mget' => [fn (Client $c) => $c->mget(['index' => 'a', 'body' => ['ids' => ['1', '2']], 'refresh' => true]), HttpMethod::Post, '/a/_mget', ['refresh' => 'true'], '{"ids":["1","2"]}'],
    'index with id' => [fn (Client $c) => $c->index(['index' => 'a', 'id' => '1', 'body' => ['t' => 1], 'refresh' => 'wait_for', 'op_type' => 'create']), HttpMethod::Put, '/a/_doc/1', ['op_type' => 'create', 'refresh' => 'wait_for'], '{"t":1}'],
    'index without id' => [fn (Client $c) => $c->index(['index' => 'a', 'body' => ['t' => 1], 'pipeline' => 'p']), HttpMethod::Post, '/a/_doc', ['pipeline' => 'p'], '{"t":1}'],
    'create' => [fn (Client $c) => $c->create(['index' => 'a', 'id' => '1', 'body' => ['t' => 1]]), HttpMethod::Put, '/a/_create/1', [], '{"t":1}'],
    'update' => [fn (Client $c) => $c->update(['index' => 'a', 'id' => '1', 'body' => ['doc' => ['t' => 2]], 'retry_on_conflict' => 3]), HttpMethod::Post, '/a/_update/1', ['retry_on_conflict' => '3'], '{"doc":{"t":2}}'],
    'delete' => [fn (Client $c) => $c->delete(['index' => 'a', 'id' => '1', 'routing' => 'r']), HttpMethod::Delete, '/a/_doc/1', ['routing' => 'r'], null],
    'deleteByQuery' => [fn (Client $c) => $c->deleteByQuery(['index' => 'a', 'body' => ['query' => ['term' => ['x' => 1]]], 'conflicts' => 'proceed', 'wait_for_completion' => false]), HttpMethod::Post, '/a/_delete_by_query', ['conflicts' => 'proceed', 'wait_for_completion' => 'false'], '{"query":{"term":{"x":1}}}'],
    'updateByQuery' => [fn (Client $c) => $c->updateByQuery(['index' => 'a', 'body' => ['script' => ['source' => 'x']], 'slices' => 'auto']), HttpMethod::Post, '/a/_update_by_query', ['slices' => 'auto'], '{"script":{"source":"x"}}'],
    'scroll' => [fn (Client $c) => $c->scroll(['body' => ['scroll_id' => 'abc', 'scroll' => '1m']]), HttpMethod::Post, '/_search/scroll', [], '{"scroll_id":"abc","scroll":"1m"}'],
    'scroll with id' => [fn (Client $c) => $c->scroll(['scroll_id' => 'abc', 'scroll' => '1m']), HttpMethod::Get, '/_search/scroll/abc', ['scroll' => '1m'], null],
    'clearScroll' => [fn (Client $c) => $c->clearScroll(['body' => ['scroll_id' => ['abc']]]), HttpMethod::Delete, '/_search/scroll', [], '{"scroll_id":["abc"]}'],
    'openPointInTime' => [fn (Client $c) => $c->openPointInTime(['index' => 'a', 'keep_alive' => '1m']), HttpMethod::Post, '/a/_pit', ['keep_alive' => '1m'], null],
    'closePointInTime' => [fn (Client $c) => $c->closePointInTime(['body' => ['id' => 'pit']]), HttpMethod::Delete, '/_pit', [], '{"id":"pit"}'],
    'fieldCaps' => [fn (Client $c) => $c->fieldCaps(['index' => 'a', 'fields' => ['x', 'y']]), HttpMethod::Get, '/a/_field_caps', ['fields' => 'x,y'], null],
    'exists' => [fn (Client $c) => $c->exists(['index' => 'a', 'id' => '1']), HttpMethod::Head, '/a/_doc/1', [], null],
    'indices create' => [fn (Client $c) => $c->indices()->create(['index' => 'a', 'body' => ['settings' => ['number_of_shards' => 1]], 'timeout' => '5s']), HttpMethod::Put, '/a', ['timeout' => '5s'], '{"settings":{"number_of_shards":1}}'],
    'indices delete' => [fn (Client $c) => $c->indices()->delete(['index' => ['a', 'b'], 'ignore_unavailable' => true]), HttpMethod::Delete, '/a%2Cb', ['ignore_unavailable' => 'true'], null],
    'indices exists' => [fn (Client $c) => $c->indices()->exists(['index' => 'a']), HttpMethod::Head, '/a', [], null],
    'indices get' => [fn (Client $c) => $c->indices()->get(['index' => 'a', 'flat_settings' => true]), HttpMethod::Get, '/a', ['flat_settings' => 'true'], null],
    'indices refresh' => [fn (Client $c) => $c->indices()->refresh(['index' => 'a']), HttpMethod::Post, '/a/_refresh', [], null],
    'indices putMapping' => [fn (Client $c) => $c->indices()->putMapping(['index' => 'a', 'body' => ['properties' => ['x' => ['type' => 'keyword']]]]), HttpMethod::Put, '/a/_mapping', [], '{"properties":{"x":{"type":"keyword"}}}'],
    'indices getMapping' => [fn (Client $c) => $c->indices()->getMapping(['index' => 'a']), HttpMethod::Get, '/a/_mapping', [], null],
    'indices getFieldMapping' => [fn (Client $c) => $c->indices()->getFieldMapping(['index' => 'a', 'fields' => ['x', 'y'], 'include_defaults' => true]), HttpMethod::Get, '/a/_mapping/field/x%2Cy', ['include_defaults' => 'true'], null],
    'indices putSettings' => [fn (Client $c) => $c->indices()->putSettings(['index' => 'a', 'body' => ['index' => ['refresh_interval' => '5s']]]), HttpMethod::Put, '/a/_settings', [], '{"index":{"refresh_interval":"5s"}}'],
    'indices getSettings' => [fn (Client $c) => $c->indices()->getSettings(['index' => 'a', 'name' => 'index.number_of_shards']), HttpMethod::Get, '/a/_settings/index.number_of_shards', [], null],
    'indices getAlias' => [fn (Client $c) => $c->indices()->getAlias(['name' => 'al']), HttpMethod::Get, '/_alias/al', [], null],
    'indices updateAliases' => [fn (Client $c) => $c->indices()->updateAliases(['body' => ['actions' => [['add' => ['index' => 'a', 'alias' => 'al']]]]]), HttpMethod::Post, '/_aliases', [], '{"actions":[{"add":{"index":"a","alias":"al"}}]}'],
    'indices forcemerge' => [fn (Client $c) => $c->indices()->forcemerge(['index' => 'a', 'max_num_segments' => 1]), HttpMethod::Post, '/a/_forcemerge', ['max_num_segments' => '1'], null],
    'indices putIndexTemplate' => [fn (Client $c) => $c->indices()->putIndexTemplate(['name' => 't', 'body' => ['index_patterns' => ['x-*']], 'create' => true]), HttpMethod::Put, '/_index_template/t', ['create' => 'true'], '{"index_patterns":["x-*"]}'],
    'indices getIndexTemplate' => [fn (Client $c) => $c->indices()->getIndexTemplate(['name' => 't']), HttpMethod::Get, '/_index_template/t', [], null],
    'indices deleteIndexTemplate' => [fn (Client $c) => $c->indices()->deleteIndexTemplate(['name' => 't']), HttpMethod::Delete, '/_index_template/t', [], null],
    'indices existsIndexTemplate' => [fn (Client $c) => $c->indices()->existsIndexTemplate(['name' => 't']), HttpMethod::Head, '/_index_template/t', [], null],
    'indices createDataStream' => [fn (Client $c) => $c->indices()->createDataStream(['name' => 'logs-app', 'master_timeout' => '30s']), HttpMethod::Put, '/_data_stream/logs-app', ['master_timeout' => '30s'], null],
    'indices getDataStream' => [fn (Client $c) => $c->indices()->getDataStream(['name' => ['logs-a', 'logs-b'], 'verbose' => true]), HttpMethod::Get, '/_data_stream/logs-a%2Clogs-b', ['verbose' => 'true'], null],
    'indices getDataStream all' => [fn (Client $c) => $c->indices()->getDataStream(['expand_wildcards' => 'all']), HttpMethod::Get, '/_data_stream', ['expand_wildcards' => 'all'], null],
    'indices deleteDataStream' => [fn (Client $c) => $c->indices()->deleteDataStream(['name' => 'logs-app', 'expand_wildcards' => 'open']), HttpMethod::Delete, '/_data_stream/logs-app', ['expand_wildcards' => 'open'], null],
    'indices close' => [fn (Client $c) => $c->indices()->close(['index' => ['a', 'b'], 'wait_for_active_shards' => 1]), HttpMethod::Post, '/a%2Cb/_close', ['wait_for_active_shards' => '1'], null],
    'indices open' => [fn (Client $c) => $c->indices()->open(['index' => 'a', 'ignore_unavailable' => true]), HttpMethod::Post, '/a/_open', ['ignore_unavailable' => 'true'], null],
    'indices rollover' => [fn (Client $c) => $c->indices()->rollover(['alias' => 'logs', 'body' => ['conditions' => ['max_docs' => 1]], 'dry_run' => true]), HttpMethod::Post, '/logs/_rollover', ['dry_run' => 'true'], '{"conditions":{"max_docs":1}}'],
    'indices rollover to new index' => [fn (Client $c) => $c->indices()->rollover(['alias' => 'logs', 'new_index' => 'logs-000002', 'lazy' => true]), HttpMethod::Post, '/logs/_rollover/logs-000002', ['lazy' => 'true'], null],
    'ilm putLifecycle' => [fn (Client $c) => $c->ilm()->putLifecycle(['policy' => 'hot', 'body' => ['policy' => ['phases' => []]], 'timeout' => '5s']), HttpMethod::Put, '/_ilm/policy/hot', ['timeout' => '5s'], '{"policy":{"phases":[]}}'],
    'ilm getLifecycle' => [fn (Client $c) => $c->ilm()->getLifecycle(['policy' => 'hot']), HttpMethod::Get, '/_ilm/policy/hot', [], null],
    'ilm getLifecycle all' => [fn (Client $c) => $c->ilm()->getLifecycle(), HttpMethod::Get, '/_ilm/policy', [], null],
    'ilm deleteLifecycle' => [fn (Client $c) => $c->ilm()->deleteLifecycle(['policy' => 'hot', 'master_timeout' => '30s']), HttpMethod::Delete, '/_ilm/policy/hot', ['master_timeout' => '30s'], null],
    'ilm explainLifecycle' => [fn (Client $c) => $c->ilm()->explainLifecycle(['index' => 'logs-*', 'only_managed' => true, 'only_errors' => false]), HttpMethod::Get, '/logs-%2A/_ilm/explain', ['only_managed' => 'true', 'only_errors' => 'false'], null],
    'tasks get' => [fn (Client $c) => $c->tasks()->get(['task_id' => 'n:1', 'wait_for_completion' => true]), HttpMethod::Get, '/_tasks/n%3A1', ['wait_for_completion' => 'true'], null],
    'tasks cancel' => [fn (Client $c) => $c->tasks()->cancel(['task_id' => 'n:1']), HttpMethod::Post, '/_tasks/n%3A1/_cancel', [], null],
    'tasks cancel all' => [fn (Client $c) => $c->tasks()->cancel(['actions' => '*reindex']), HttpMethod::Post, '/_tasks/_cancel', ['actions' => '*reindex'], null],
    'tasks list' => [fn (Client $c) => $c->tasks()->list(['detailed' => true, 'group_by' => 'parents']), HttpMethod::Get, '/_tasks', ['detailed' => 'true', 'group_by' => 'parents'], null],
    'ingest putPipeline' => [fn (Client $c) => $c->ingest()->putPipeline(['id' => 'p', 'body' => ['processors' => []], 'if_version' => 2]), HttpMethod::Put, '/_ingest/pipeline/p', ['if_version' => '2'], '{"processors":[]}'],
    'ingest getPipeline' => [fn (Client $c) => $c->ingest()->getPipeline(['id' => 'p']), HttpMethod::Get, '/_ingest/pipeline/p', [], null],
    'ingest deletePipeline' => [fn (Client $c) => $c->ingest()->deletePipeline(['id' => 'p']), HttpMethod::Delete, '/_ingest/pipeline/p', [], null],
    'enrich putPolicy' => [fn (Client $c) => $c->enrich()->putPolicy(['name' => 'e', 'body' => ['match' => ['indices' => 'a']]]), HttpMethod::Put, '/_enrich/policy/e', [], '{"match":{"indices":"a"}}'],
    'enrich executePolicy' => [fn (Client $c) => $c->enrich()->executePolicy(['name' => 'e', 'wait_for_completion' => false]), HttpMethod::Put, '/_enrich/policy/e/_execute', ['wait_for_completion' => 'false'], null],
    'enrich deletePolicy' => [fn (Client $c) => $c->enrich()->deletePolicy(['name' => 'e']), HttpMethod::Delete, '/_enrich/policy/e', [], null],
    'enrich getPolicy' => [fn (Client $c) => $c->enrich()->getPolicy(['name' => 'e']), HttpMethod::Get, '/_enrich/policy/e', [], null],
    'cluster health' => [fn (Client $c) => $c->cluster()->health(['index' => 'a', 'wait_for_status' => 'green', 'timeout' => '5s']), HttpMethod::Get, '/_cluster/health/a', ['timeout' => '5s', 'wait_for_status' => 'green'], null],
]);

it('sends the right request per endpoint', function (Closure $call, HttpMethod $method, string $path, array $query, ?string $body): void {
    $call($this->client);

    $request = $this->transport->last();

    expect($request->method)->toBe($method)
        ->and($request->path)->toBe($path)
        ->and($request->query)->toBe($query)
        ->and($request->bodyString())->toBe($body);
})->with('endpoints');

it('has a working Async twin', function (): void {
    $response = $this->client->getAsync(['index' => 'a', 'id' => '1'])->await();
    $health = $this->client->cluster()->healthAsync()->await();
    $policy = $this->client->ilm()->getLifecycleAsync(['policy' => 'hot'])->await();
    $rollover = $this->client->indices()->rolloverAsync(['alias' => 'logs'])->await();

    expect($response)->toBeInstanceOf(Response::class)
        ->and($health)->toBeInstanceOf(Response::class)
        ->and($policy)->toBeInstanceOf(Response::class)
        ->and($rollover)->toBeInstanceOf(Response::class)
        ->and($this->transport->requests)->toHaveCount(4)
        ->and($this->transport->last()->path)->toBe('/logs/_rollover');
});

it('reads HEAD endpoints as booleans', function (): void {
    $this->transport->push(new Response(404), new Response(200));

    expect($this->client->exists(['index' => 'a', 'id' => '1'])->asBool())->toBeFalse()
        ->and($this->client->indices()->exists(['index' => 'a'])->asBool())->toBeTrue();
});

dataset('required', [
    'get' => [fn (Client $c) => $c->get(['index' => 'a']), 'id'],
    'mget' => [fn (Client $c) => $c->mget(['index' => 'a']), 'body'],
    'msearch' => [fn (Client $c) => $c->msearch([]), 'body'],
    'index' => [fn (Client $c) => $c->index(['index' => 'a']), 'body'],
    'create' => [fn (Client $c) => $c->create(['index' => 'a', 'body' => ['x' => 1]]), 'id'],
    'update' => [fn (Client $c) => $c->update(['index' => 'a', 'id' => '1']), 'body'],
    'delete' => [fn (Client $c) => $c->delete(['id' => '1']), 'index'],
    'deleteByQuery' => [fn (Client $c) => $c->deleteByQuery(['index' => 'a']), 'body'],
    'updateByQuery' => [fn (Client $c) => $c->updateByQuery([]), 'index'],
    'openPointInTime' => [fn (Client $c) => $c->openPointInTime(['index' => 'a']), 'keep_alive'],
    'exists' => [fn (Client $c) => $c->exists(['index' => 'a']), 'id'],
    'indices create' => [fn (Client $c) => $c->indices()->create([]), 'index'],
    'indices delete' => [fn (Client $c) => $c->indices()->delete([]), 'index'],
    'indices putMapping' => [fn (Client $c) => $c->indices()->putMapping(['index' => 'a']), 'body'],
    'indices getFieldMapping' => [fn (Client $c) => $c->indices()->getFieldMapping([]), 'fields'],
    'indices putSettings' => [fn (Client $c) => $c->indices()->putSettings([]), 'body'],
    'indices updateAliases' => [fn (Client $c) => $c->indices()->updateAliases([]), 'body'],
    'indices putIndexTemplate' => [fn (Client $c) => $c->indices()->putIndexTemplate(['name' => 't']), 'body'],
    'indices deleteIndexTemplate' => [fn (Client $c) => $c->indices()->deleteIndexTemplate([]), 'name'],
    'indices createDataStream' => [fn (Client $c) => $c->indices()->createDataStream([]), 'name'],
    'indices deleteDataStream' => [fn (Client $c) => $c->indices()->deleteDataStream([]), 'name'],
    'indices close' => [fn (Client $c) => $c->indices()->close([]), 'index'],
    'indices open' => [fn (Client $c) => $c->indices()->open([]), 'index'],
    'indices rollover' => [fn (Client $c) => $c->indices()->rollover([]), 'alias'],
    'ilm putLifecycle' => [fn (Client $c) => $c->ilm()->putLifecycle(['policy' => 'hot']), 'body'],
    'ilm deleteLifecycle' => [fn (Client $c) => $c->ilm()->deleteLifecycle([]), 'policy'],
    'ilm explainLifecycle' => [fn (Client $c) => $c->ilm()->explainLifecycle([]), 'index'],
    'tasks get' => [fn (Client $c) => $c->tasks()->get([]), 'task_id'],
    'ingest putPipeline' => [fn (Client $c) => $c->ingest()->putPipeline(['id' => 'p']), 'body'],
    'ingest deletePipeline' => [fn (Client $c) => $c->ingest()->deletePipeline([]), 'id'],
    'enrich putPolicy' => [fn (Client $c) => $c->enrich()->putPolicy(['name' => 'e']), 'body'],
    'enrich executePolicy' => [fn (Client $c) => $c->enrich()->executePolicy([]), 'name'],
    'enrich deletePolicy' => [fn (Client $c) => $c->enrich()->deletePolicy([]), 'name'],
]);

it('requires its mandatory params', function (Closure $call, string $missing): void {
    expect(fn () => $call($this->client))
        ->toThrow(MissingParameterException::class, "The parameter {$missing} is required");

    expect($this->transport->requests)->toBe([]);
})->with('required');

it('keeps the 404 body of getAlias readable', function (): void {
    $this->transport->push(Response::json(['error' => 'alias [nope] missing', 'status' => 404], 404));

    try {
        $this->client->indices()->getAlias(['name' => 'nope']);
        $this->fail('expected a ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(404)
            ->and($e->getMessage())->toContain('alias [nope] missing');
    }
});
