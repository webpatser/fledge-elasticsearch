<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Tests\Support\StubTransport;
use Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures\Event;
use Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures\MonthlyEvent;
use Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures\Vehicle;
use Fledge\Elasticsearch\Transport\Request;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

function esModels(?StubTransport $transport = null): StubTransport
{
    $transport ??= new StubTransport;

    config()->set('database.connections.elasticsearch', [
        'driver' => 'elasticsearch',
        'hosts' => ['http://localhost:9200'],
        'index_prefix' => 'app_',
        'options' => ['bypass_map_validation' => true],
    ]);

    DB::purge('elasticsearch');
    $connection = DB::connection('elasticsearch');
    assert($connection instanceof Connection);
    $connection->setClient(new Client($transport));

    return $transport;
}

/**
 * @param  array<string, mixed>  $source
 * @param  list<mixed>|null  $sort
 * @return array<string, mixed>
 */
function esHit(string $id, array $source, string $index = 'app_events', ?array $sort = null): array
{
    return ['_index' => $index, '_id' => $id, '_score' => 1.0, '_source' => $source, ...($sort === null ? [] : ['sort' => $sort])];
}

/**
 * @param  list<array<string, mixed>>  $hits
 */
function esHits(array $hits, int $total = 0): Response
{
    return Response::json(['took' => 1, 'hits' => ['total' => ['value' => $total, 'relation' => 'eq'], 'hits' => $hits]]);
}

function esCreated(string $id): Response
{
    return Response::json(['errors' => false, 'items' => [['index' => ['_id' => $id, 'result' => 'created']]]]);
}

/**
 * @return array<array-key, mixed>
 */
function esBody(Request $request): array
{
    $body = (string) $request->bodyString();

    return str_contains(rtrim($body), "\n")
        ? array_map(static fn (string $line): mixed => json_decode($line, true), explode("\n", rtrim($body)))
        : (array) json_decode($body, true);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-17 12:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('creates a model with a generated id, timestamps, casts and events', function (): void {
    $transport = esModels()->push(esCreated('gen-1'));
    $fired = [];

    foreach (['saving', 'creating', 'created', 'saved'] as $event) {
        Event::{$event}(function () use (&$fired, $event): void {
            $fired[] = $event;
        });
    }

    $event = Event::create(['type' => 'click', 'count' => '3', 'at' => '2026-12-01 08:00:00']);
    $bulk = $transport->last();

    expect($event->id)->toBe('gen-1')
        ->and($event->exists)->toBeTrue()
        ->and($event->wasRecentlyCreated)->toBeTrue()
        ->and($event->count)->toBe(3)
        ->and($event->getMeta())->toBe(['_index' => 'app_events'])
        ->and($fired)->toBe(['saving', 'creating', 'created', 'saved'])
        ->and($bulk->path)->toBe('/_bulk')
        ->and($bulk->query)->toBe(['refresh' => 'true'])
        ->and(esBody($bulk))->toBe([
            ['index' => ['_index' => 'app_events']],
            ['type' => 'click', 'count' => '3', 'at' => '2026-12-01T08:00:00+00:00', 'updated_at' => '2026-12-17T12:00:00+00:00', 'created_at' => '2026-12-17T12:00:00+00:00'],
        ]);
});

it('finds a model by id and hydrates casts, accessors and meta', function (): void {
    $transport = esModels()->push(esHits([esHit('e1', ['type' => 'click', 'count' => '7', 'at' => '2026-12-01T08:00:00+00:00'])]));
    $retrieved = 0;
    Event::retrieved(function () use (&$retrieved): void {
        $retrieved++;
    });

    $event = Event::find('e1');

    expect($event)->toBeInstanceOf(Event::class)
        ->and($event?->id)->toBe('e1')
        ->and($event?->count)->toBe(7)
        ->and($event?->at?->toIso8601String())->toBe('2026-12-01T08:00:00+00:00')
        ->and($event?->label)->toBe('CLICK#7')
        ->and($event?->documentMeta)->toBe(['_index' => 'app_events', '_score' => 1.0])
        ->and($event?->toArray())->not->toHaveKey('_id')->toHaveKey('id', 'e1')
        ->and($retrieved)->toBe(1)
        ->and($transport->last()->path)->toBe('/app_events/_search')
        ->and(esBody($transport->last()))->toMatchArray(['query' => ['term' => ['_id' => ['value' => 'e1']]], 'size' => 1]);
});

it('updates and deletes a retrieved model by _id', function (): void {
    $transport = esModels()->push(
        esHits([esHit('e1', ['type' => 'click', 'count' => 1])]),
        Response::json(['updated' => 1]),
        Response::json(['deleted' => 1]),
    );
    $fired = [];

    foreach (['updating', 'updated', 'deleting', 'deleted'] as $event) {
        Event::{$event}(function () use (&$fired, $event): void {
            $fired[] = $event;
        });
    }

    $event = Event::query()->where('type', 'click')->firstOrFail();
    $event->count = 2;
    $event->save();
    [, $update] = $transport->requests;
    $event->delete();
    $delete = $transport->last();

    expect($fired)->toBe(['updating', 'updated', 'deleting', 'deleted'])
        ->and($update->path)->toBe('/app_events/_update_by_query')
        ->and(esBody($update)['query'])->toBe(['term' => ['_id' => ['value' => 'e1']]])
        ->and(esBody($update)['script']['params'])->toBe(['count' => 2, 'updated_at' => '2026-12-17T12:00:00+00:00'])
        ->and($delete->path)->toBe('/app_events/_delete_by_query')
        ->and(esBody($delete)['query'])->toBe(['term' => ['_id' => ['value' => 'e1']]])
        ->and($event->exists)->toBeFalse();
});

it('applies local scopes and compiles them with toDsl', function (): void {
    esModels();

    $dsl = Event::ofType('click')->where('count', '>', 2)->toDsl();

    expect($dsl['index'])->toBe('app_events')
        ->and($dsl['body']['query'])->toBe(['bool' => ['must' => [
            ['term' => ['type' => ['value' => 'click']]],
            ['range' => ['count' => ['gt' => 2]]],
        ]]]);
});

it('paginates with an exact total and hydrated models', function (): void {
    $transport = esModels()->push(
        esHits([], 31),
        esHits([esHit('a', ['type' => 'x']), esHit('b', ['type' => 'y'])], 31),
    );

    $page = Event::ofType('x')->paginate(2, page: 3);
    [$count, $search] = $transport->requests;

    expect($page)->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($page->total())->toBe(31)
        ->and($page->items())->each->toBeInstanceOf(Event::class)
        ->and(collect($page->items())->pluck('id')->all())->toBe(['a', 'b'])
        ->and(esBody($count))->toMatchArray(['size' => 0, 'track_total_hits' => true])
        ->and(esBody($search))->toMatchArray(['from' => 4, 'size' => 2]);
});

it('chunks by id through a point in time and hydrates each page', function (): void {
    $transport = esModels()->push(
        Response::json(['id' => 'pit-1']),
        esHits([esHit('a', ['type' => 'x'], sort: [1]), esHit('b', ['type' => 'x'], sort: [2])]),
        esHits([esHit('c', ['type' => 'x'], sort: [3])]),
        Response::json(['succeeded' => true]),
    );
    $pages = [];

    $done = Event::ofType('x')->chunkById(2, function (EloquentCollection $events, int $page) use (&$pages): void {
        expect($events)->each->toBeInstanceOf(Event::class);
        $pages[$page] = $events->modelKeys();
    });

    expect($done)->toBeTrue()
        ->and($pages)->toBe([1 => ['a', 'b'], 2 => ['c']])
        ->and($transport->requests[0]->path)->toBe('/app_events/_pit')
        ->and($transport->last()->path)->toBe('/_pit');
});

it('creates or updates with updateOrCreate', function (): void {
    $transport = esModels()->push(
        esHits([]),
        Response::json(['errors' => false, 'items' => [['index' => ['_id' => 'k1']]]]),
        esHits([esHit('k1', ['type' => 'click', 'count' => 1])]),
        Response::json(['updated' => 1]),
    );

    $created = Event::updateOrCreate(['id' => 'k1'], ['type' => 'click', 'count' => 1]);
    $insert = $transport->requests[1];
    $updated = Event::updateOrCreate(['id' => 'k1'], ['count' => 5]);

    expect($created->wasRecentlyCreated)->toBeTrue()
        ->and($created->id)->toBe('k1')
        ->and(esBody($insert)[0])->toBe(['index' => ['_index' => 'app_events', '_id' => 'k1']])
        ->and(esBody($insert)[1])->not->toHaveKey('id')
        ->and($updated->wasRecentlyCreated)->toBeFalse()
        ->and($updated->count)->toBe(5)
        ->and($transport->last()->path)->toBe('/app_events/_update_by_query');
});

it('bulk inserts without refresh', function (): void {
    $transport = esModels();

    $ok = Event::withoutRefresh()->insert([['id' => 'a', 'type' => 'x'], ['id' => 'b', 'type' => 'y']]);

    expect($ok)->toBeTrue()
        ->and($transport->last()->query)->toBe(['refresh' => 'false'])
        ->and(esBody($transport->last()))->toHaveCount(4);
});

it('destroys models by id', function (): void {
    $transport = esModels()->push(esHits([esHit('a', []), esHit('b', [])]));

    $deleted = Event::destroy(['a', 'b']);

    expect($deleted)->toBe(2)
        ->and(esBody($transport->requests[0])['query'])->toBe(['terms' => ['_id' => ['a', 'b']]])
        ->and(collect($transport->requests)->pluck('path')->slice(1)->values()->all())->toBe(['/app_events/_delete_by_query', '/app_events/_delete_by_query']);
});

it('forwards proceedOnConflicts() to the delete by query', function (): void {
    $transport = esModels()->push(Response::json(['deleted' => 3, 'version_conflicts' => 1]));

    $deleted = Event::where('type', 'x')->proceedOnConflicts()->delete();

    expect($deleted)->toBe(3)
        ->and($transport->last()->path)->toBe('/app_events/_delete_by_query')
        ->and($transport->last()->query)->toBe(['conflicts' => 'proceed', 'refresh' => 'true']);
});

it('hydrates rawSearch hits and passes rawDsl through', function (): void {
    $transport = esModels()->push(
        esHits([esHit('a', ['type' => 'x', 'count' => '4'])]),
        Response::json(['aggregations' => ['n' => ['value' => 3]]]),
    );

    $events = Event::rawSearch(['query' => ['match_all' => (object) []], 'size' => 5]);
    $raw = Event::query()->rawDsl(['index' => 'app_events', 'body' => ['size' => 0]]);

    expect($events)->toBeInstanceOf(EloquentCollection::class)
        ->and($events->first()?->count)->toBe(4)
        ->and($transport->requests[0]->path)->toBe('/app_events/_search')
        ->and($raw)->toBe(['aggregations' => ['n' => ['value' => 3]]]);
});

it('makes and creates models through a factory', function (): void {
    $transport = esModels()->push(esCreated('f1'));

    $made = Event::factory()->make();
    $created = Event::factory()->create(['type' => 'buy']);

    expect($made->exists)->toBeFalse()
        ->and($created->id)->toBe('f1')
        ->and($created->type)->toBe('buy')
        ->and($transport->requests)->toHaveCount(1);
});

it('uses an _id key name and the model default limit', function (): void {
    $transport = esModels()->push(
        esHits([esHit('AB12CD', ['merk' => 'VW'], 'app_openrdw_v3')]),
        esHits([esHit('AB12CD', ['merk' => 'VW'], 'app_openrdw_v3')]),
    );

    $vehicle = Vehicle::find('AB12CD');
    Vehicle::query()->where('merk', 'VW')->get();

    expect($vehicle?->getKey())->toBe('AB12CD')
        ->and(esBody($transport->requests[0])['query'])->toBe(['term' => ['_id' => ['value' => 'AB12CD']]])
        ->and(esBody($transport->requests[1])['size'])->toBe(50);
});

it('applies the model default limit to pluck, base queries and toDsl, but not to an explicit limit', function (): void {
    $transport = esModels()->push(
        esHits([esHit('AB12CD', ['merk' => 'VW'], 'app_openrdw_v3')]),
        esHits([esHit('AB12CD', ['merk' => 'VW'], 'app_openrdw_v3')]),
        esHits([]),
    );

    $merken = Vehicle::query()->where('merk', 'VW')->pluck('merk');
    Vehicle::query()->toBase()->get();
    Vehicle::query()->limit(5)->get();

    expect($merken->all())->toBe(['VW'])
        ->and(esBody($transport->requests[0])['size'])->toBe(50)
        ->and(esBody($transport->requests[1])['size'])->toBe(50)
        ->and(esBody($transport->requests[2])['size'])->toBe(5)
        ->and(Vehicle::query()->toDsl()['body']['size'])->toBe(50)
        ->and(Event::query()->toDsl()['body']['size'])->toBe(1000);
});

it('reads every suffix and writes new documents to the current month', function (): void {
    $transport = esModels()->push(Response::json(['errors' => false, 'items' => [['index' => ['_id' => 'n1']]]]));

    $dsl = MonthlyEvent::query()->where('type', 'x')->toDsl();
    $event = MonthlyEvent::create(['type' => 'x']);
    MonthlyEvent::withoutRefresh()->insert([['type' => 'y']]);

    expect($dsl['index'])->toBe('app_monthly_events*')
        ->and(esBody($transport->requests[0])[0])->toBe(['index' => ['_index' => 'app_monthly_events_2026_12']])
        ->and($event->getRecordSuffix())->toBe('_2026_12')
        ->and(esBody($transport->requests[1])[0])->toBe(['index' => ['_index' => 'app_monthly_events_2026_12']]);
});

it('writes a pinned suffix and updates a retrieved document in its own index', function (): void {
    $transport = esModels()->push(
        Response::json(['errors' => false, 'items' => [['index' => ['_id' => 'p1']]]]),
        esHits([esHit('old', ['type' => 'x'], 'app_monthly_events_2026_01')]),
        Response::json(['updated' => 1]),
        Response::json(['deleted' => 1]),
    );

    (new MonthlyEvent)->fill(['type' => 'x'])->setSuffix('_2025_05')->save();
    $old = MonthlyEvent::query()->firstOrFail();
    $old->type = 'z';
    $old->save();
    $old->delete();

    [$insert, $search, $update, $delete] = $transport->requests;

    expect(esBody($insert)[0])->toBe(['index' => ['_index' => 'app_monthly_events_2025_05']])
        ->and($search->path)->toBe('/app_monthly_events%2A/_search')
        ->and($old->getRecordSuffix())->toBe('_2026_01')
        ->and($update->path)->toBe('/app_monthly_events_2026_01/_update_by_query')
        ->and($delete->path)->toBe('/app_monthly_events_2026_01/_delete_by_query');
});

it('treats a pinned wildcard suffix as read-only', function (): void {
    $transport = esModels()->push(Response::json(['errors' => false, 'items' => [['index' => ['_id' => 'w1']]]]));

    $event = (new MonthlyEvent)->setSuffix('*');
    $event->fill(['type' => 'x'])->save();

    expect($event->newQuery()->toDsl()['index'])->toBe('app_monthly_events*')
        ->and(esBody($transport->last())[0])->toBe(['index' => ['_index' => 'app_monthly_events_2026_12']]);
});
