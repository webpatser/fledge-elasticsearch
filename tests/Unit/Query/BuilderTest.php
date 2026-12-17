<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Query\Builder;
use Fledge\Elasticsearch\Tests\Support\StubTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/*
 * Fixture tests: builder chains from fulmo, kentekens.eu and openkvk.nl, with
 * the DSL pdphilip/elasticsearch 5.7.1 compiles for them (read from its
 * Grammar/CompilesWheres, CompilesOrders and DSL/QueryCompiler). Compared as
 * JSON, so key order, types and `{}` count.
 */

/**
 * @param  array<string, mixed>  $options
 */
function esQueryConnection(StubTransport $transport, array $options = []): Connection
{
    config()->set('database.connections.es_query', [
        'driver' => 'elasticsearch',
        'hosts' => ['http://localhost:9200'],
        'index_prefix' => 'fulmo_',
        'options' => $options + ['bypass_map_validation' => true],
    ]);

    DB::purge('es_query');
    $connection = DB::connection('es_query');
    assert($connection instanceof Connection);

    return $connection->setClient(new Client($transport));
}

function esTable(string $table = 'analytics_events', ?StubTransport $transport = null): Builder
{
    return esQueryConnection($transport ?? new StubTransport)->table($table);
}

function esJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

/**
 * @param  list<array<string, mixed>>  $hits
 */
function esSearchResponse(array $hits, int $total = 0): Response
{
    return Response::json(['took' => 1, 'hits' => ['total' => ['value' => $total, 'relation' => 'eq'], 'hits' => $hits]]);
}

const ES_FROM = 1_700_000_000_000;
const ES_TO = 1_700_086_400_000;

// fulmo AnalyticsEvent scopes: forDomain, notBots, consented
function fulmoBase(Builder $query): Builder
{
    return $query->where('domain', 'example.nl')->where('is_bot', false)->where('tier', '>=', 1);
}

$term = fn (string $field, mixed $value): array => ['term' => [$field => ['value' => $value]]];
$range = fn (string $field, array $range): array => ['range' => [$field => $range]];
$base = fn (): array => [
    $term('domain', 'example.nl'),
    $term('is_bot', false),
    $range('tier', ['gte' => 1]),
];

dataset('fixtures', [
    'EventExplorerService: scopes, whereBetween, orderByDesc' => [
        fn (): Builder => fulmoBase(esTable())->whereBetween('timestamp', [ES_FROM, ES_TO])->orderByDesc('timestamp'),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['must' => [...$base(), $range('timestamp', ['gte' => ES_FROM, 'lte' => ES_TO])]]],
            'sort' => [['timestamp' => ['order' => 'desc']]],
            'size' => 1000,
        ]],
    ],
    'EventExplorerService: received_at <= or null' => [
        fn (): Builder => esTable()->where('domain', 'example.nl')->where(function (Builder $received): void {
            $received->where('received_at', '<=', '2026-12-01T00:00:00.000Z')->orWhereNull('received_at');
        }),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['must' => [
                $term('domain', 'example.nl'),
                ['bool' => ['should' => [
                    ['bool' => ['must' => [$range('received_at', ['lte' => '2026-12-01T00:00:00.000Z'])]]],
                    ['bool' => ['must_not' => [['exists' => ['field' => 'received_at']]]]],
                ]]],
            ]]],
            'size' => 1000,
        ]],
    ],
    'DataExportService: type and path like' => [
        fn (): Builder => esTable()->where('type', 'click')->where('path', 'like', '%/blog%'),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['must' => [$term('type', 'click'), ['wildcard' => ['path' => ['value' => '*/blog*']]]]]],
            'size' => 1000,
        ]],
    ],
    'AnalyticsFilter: web platform' => [
        fn (): Builder => esTable()->where(function (Builder $nested): void {
            $nested->where('platform', 'web')->orWhereNull('platform');
        }),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['should' => [
                ['bool' => ['must' => [$term('platform', 'web')]]],
                ['bool' => ['must_not' => [['exists' => ['field' => 'platform']]]]],
            ]]],
            'size' => 1000,
        ]],
    ],
    'AnalyticsFilter: paths or prefix' => [
        fn (): Builder => esTable()->where('platform', 'ios')->where(function (Builder $nested): void {
            $nested->whereIn('path', ['/a', '/b'])->orWherePrefix('path', '/blog');
        }),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['must' => [
                $term('platform', 'ios'),
                ['bool' => ['should' => [
                    ['bool' => ['must' => [['terms' => ['path' => ['/a', '/b']]]]]],
                    ['bool' => ['must' => [['prefix' => ['path' => ['value' => '/blog']]]]]],
                ]]],
            ]]],
            'size' => 1000,
        ]],
    ],
    'AnalyticsFilter: wherePrefix alone' => [
        fn (): Builder => esTable()->wherePrefix('path', '/docs'),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => ['query' => ['prefix' => ['path' => ['value' => '/docs']]], 'size' => 1000]],
    ],
    'AnalyticsEvent::scopeCountedPageViews' => [
        fn (): Builder => esTable()->where(function (Builder $clause): void {
            $clause->where(function (Builder $consented): void {
                $consented->where('tier', '>=', 1)->where('type', 'page_view');
            })->orWhere(function (Builder $cookieless): void {
                $cookieless->where('tier', 0)->where('type', 'load');
            });
        }),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['should' => [
                ['bool' => ['must' => [['bool' => ['must' => [$range('tier', ['gte' => 1]), $term('type', 'page_view')]]]]]],
                ['bool' => ['must' => [['bool' => ['must' => [$term('tier', 0), $term('type', 'load')]]]]]],
            ]]],
            'size' => 1000,
        ]],
    ],
    'SessionReplayQueryService: list with range and like' => [
        fn (): Builder => esTable('session_replays')->where('site', 'example.nl')->orderBy('started_at', 'desc')
            ->where('started_at', '>=', '2026-12-01T00:00:00+00:00')->where('path', 'like', '%checkout%'),
        fn (): array => ['index' => 'fulmo_session_replays', 'body' => [
            'query' => ['bool' => ['must' => [
                $term('site', 'example.nl'),
                $range('started_at', ['gte' => '2026-12-01T00:00:00+00:00']),
                ['wildcard' => ['path' => ['value' => '*checkout*']]],
            ]]],
            'sort' => [['started_at' => ['order' => 'desc']]],
            'size' => 1000,
        ]],
    ],
    'SessionReplay::scopeCompleted' => [
        fn (): Builder => esTable('session_replays')->where(fn (Builder $query): Builder => $query
            ->where('status', 'completed')
            ->orWhere(fn (Builder $query): Builder => $query->where('status', 'recording')->where('ended_at', '<=', 'cutoff'))),
        fn (): array => ['index' => 'fulmo_session_replays', 'body' => [
            'query' => ['bool' => ['should' => [
                ['bool' => ['must' => [$term('status', 'completed')]]],
                ['bool' => ['must' => [['bool' => ['must' => [$term('status', 'recording'), $range('ended_at', ['lte' => 'cutoff'])]]]]]],
            ]]],
            'size' => 1000,
        ]],
    ],
    'SessionReplay::scopeInProgress' => [
        fn (): Builder => esTable('session_replays')->where('status', 'recording')
            ->where(fn (Builder $query): Builder => $query->where('ended_at', '>', 'cutoff')->orWhereNull('ended_at')),
        fn (): array => ['index' => 'fulmo_session_replays', 'body' => [
            'query' => ['bool' => ['must' => [
                $term('status', 'recording'),
                ['bool' => ['should' => [
                    ['bool' => ['must' => [$range('ended_at', ['gt' => 'cutoff'])]]],
                    ['bool' => ['must_not' => [['exists' => ['field' => 'ended_at']]]]],
                ]]],
            ]]],
            'size' => 1000,
        ]],
    ],
    'SessionReplay viewport scopes: between, >=, <' => [
        fn (): Builder => esTable('session_replays')->whereBetween('viewport_width', [768, 1023])->where('duration_ms', '>=', 5000)->where('viewport_width', '<', 768),
        fn (): array => ['index' => 'fulmo_session_replays', 'body' => [
            'query' => ['bool' => ['must' => [
                $range('viewport_width', ['gte' => 768, 'lte' => 1023]),
                $range('duration_ms', ['gte' => 5000]),
                $range('viewport_width', ['lt' => 768]),
            ]]],
            'size' => 1000,
        ]],
    ],
    'AnalyticsService: latest events with limit' => [
        fn (): Builder => fulmoBase(esTable())->orderByDesc('timestamp')->limit(50),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['must' => $base()]],
            'sort' => [['timestamp' => ['order' => 'desc']]],
            'size' => 50,
        ]],
    ],
    'kentekens Vehicle::typeApproval: three terms, orderByDesc' => [
        fn (): Builder => esTable('type_approvals')->where('typegoedkeuringsnummer', 'e4*2007/46*0001')
            ->where('codevarianttgk', 'A')->where('codeuitvoeringtgk', 'B1')->orderByDesc('revision')->limit(1),
        fn (): array => ['index' => 'fulmo_type_approvals', 'body' => [
            'query' => ['bool' => ['must' => [$term('typegoedkeuringsnummer', 'e4*2007/46*0001'), $term('codevarianttgk', 'A'), $term('codeuitvoeringtgk', 'B1')]]],
            'sort' => [['revision' => ['order' => 'desc']]],
            'size' => 1,
        ]],
    ],
    'kentekens Recall: != is must_not term' => [
        fn (): Builder => esTable('recalls')->where('code_status', '!=', 'O'),
        fn (): array => ['index' => 'fulmo_recalls', 'body' => ['query' => ['bool' => ['must_not' => [$term('code_status', 'O')]]], 'size' => 1000]],
    ],
    'openkvk sitemaps: actief, orderBy asc, skip/take' => [
        fn (): Builder => esTable('openkvk')->where('actief', true)->orderBy('created_at', 'asc')->skip(2000)->take(1000),
        fn (): array => ['index' => 'fulmo_openkvk', 'body' => [
            'query' => $term('actief', true),
            'sort' => [['created_at' => ['order' => 'asc']]],
            'from' => 2000,
            'size' => 1000,
        ]],
    ],
    'orderBy with options, id as _id' => [
        fn (): Builder => esTable('vehicles')->where('id', 'AB123C')->orderBy('datum_eerste_toelating', 'desc', ['missing' => '_last', 'foo' => 1]),
        fn (): array => ['index' => 'fulmo_vehicles', 'body' => [
            'query' => $term('_id', 'AB123C'),
            'sort' => [['datum_eerste_toelating' => ['missing' => '_last', 'order' => 'desc']]],
            'size' => 1000,
        ]],
    ],
    'whereNotIn, whereNotNull, not like, <>' => [
        fn (): Builder => esTable()->whereNotIn('type', ['a', 'b'])->whereNotNull('referrer')->where('path', 'not like', '/admin%')->where('country', '<>', 'NL'),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => [
                'must_not' => [['terms' => ['type' => ['a', 'b']]], ['wildcard' => ['path' => ['value' => '/admin*']]], $term('country', 'NL')],
                'must' => [['exists' => ['field' => 'referrer']]],
            ]],
            'size' => 1000,
        ]],
    ],
    'orWhere at top level and table-qualified columns' => [
        fn (): Builder => esTable()->where('analytics_events.type', 'a')->orWhere('type', 'b')->where('tier', 1),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['should' => [
                ['bool' => ['must' => [$term('type', 'a')]]],
                ['bool' => ['must' => [$term('type', 'b'), $term('tier', 1)]]],
            ]]],
            'size' => 1000,
        ]],
    ],
    'whereRaw clause and dates as ISO 8601' => [
        fn (): Builder => esTable()->whereRaw(['match' => ['title' => 'fiets']])->where('at', '>', new DateTimeImmutable('2026-12-01 10:00:00+01:00')),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => [
            'query' => ['bool' => ['must' => [['match' => ['title' => 'fiets']], $range('at', ['gt' => '2026-12-01T10:00:00+01:00'])]]],
            'size' => 1000,
        ]],
    ],
    'no wheres: no query key' => [
        fn (): Builder => esTable(),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => ['size' => 1000]],
    ],
    'select columns as _source' => [
        fn (): Builder => esTable()->select(['path', 'analytics_events.type']),
        fn (): array => ['index' => 'fulmo_analytics_events', 'body' => ['size' => 1000], '_source' => ['path', 'type']],
    ],
    'field map and suffix' => [
        fn (): Builder => esTable()->withFieldMap(['title' => 'title.keyword'])->withSuffix('_2026_12')->where('title', 'x')->orderBy('title'),
        fn (): array => ['index' => 'fulmo_analytics_events_2026_12', 'body' => [
            'query' => $term('title.keyword', 'x'),
            'sort' => [['title.keyword' => ['order' => 'asc']]],
            'size' => 1000,
        ]],
    ],
]);

it('compiles pdphilip-equal DSL', function (Closure $chain, Closure $expected): void {
    expect(esJson($chain()->toDsl()))->toBe(esJson($expected()));
})->with('fixtures');

it('sends the compiled search and maps hits to rows', function (): void {
    $transport = (new StubTransport)->push(esSearchResponse([
        ['_index' => 'fulmo_analytics_events', '_id' => 'a1', '_score' => 1.5, '_source' => ['path' => '/'], 'sort' => [7]],
        ['_index' => 'fulmo_analytics_events', '_id' => 'a2', '_score' => null, '_source' => ['id' => 'own', 'path' => '/x']],
    ]));

    $rows = esTable(transport: $transport)->where('type', 'click')->get();

    expect($transport->last()->path)->toBe('/fulmo_analytics_events/_search')
        ->and(json_decode((string) $transport->last()->bodyString(), true))->toBe(['query' => ['term' => ['type' => ['value' => 'click']]], 'size' => 1000])
        ->and($rows->all())->toBe([
            ['path' => '/', '_id' => 'a1', 'id' => 'a1', '_meta' => ['_index' => 'fulmo_analytics_events', '_score' => 1.5, 'sort' => [7]]],
            ['id' => 'own', 'path' => '/x', '_id' => 'a2', '_meta' => ['_index' => 'fulmo_analytics_events', '_score' => null]],
        ]);
});

it('runs first, find, pluck with the right size and _source', function (): void {
    $transport = new StubTransport;
    $transport->push(
        esSearchResponse([['_index' => 'i', '_id' => 's1', '_source' => ['session_id' => 's1']]]),
        esSearchResponse([['_index' => 'i', '_id' => 'AB123C', '_source' => ['merk' => 'VW']]]),
        esSearchResponse([['_index' => 'i', '_id' => '1', '_source' => ['risico_gebied' => 'brand']], ['_index' => 'i', '_id' => '2', '_source' => ['risico_gebied' => 'rem']]]),
    );

    $first = esTable('session_replays', $transport)->where('site', 'example.nl')->where('session_id', 's1')->first();
    $firstBody = json_decode((string) $transport->last()->bodyString(), true);
    $found = esTable('vehicles', $transport)->find('AB123C');
    $findBody = json_decode((string) $transport->last()->bodyString(), true);
    $plucked = esTable('recalls', $transport)->where('kenteken', 'AB123C')->pluck('risico_gebied');

    expect($first['session_id'] ?? null)->toBe('s1')
        ->and($firstBody['size'])->toBe(1)
        ->and($found['merk'] ?? null)->toBe('VW')
        ->and($findBody)->toBe(['query' => ['term' => ['_id' => ['value' => 'AB123C']]], 'size' => 1])
        ->and($plucked->all())->toBe(['brand', 'rem'])
        ->and($transport->last()->query)->toHaveKey('_source');
});

it('counts through _count with match_all when there are no wheres', function (): void {
    $transport = (new StubTransport)->push(Response::json(['count' => 42]), Response::json(['count' => 3]));

    $all = esTable('openkvk', $transport)->count();
    $allRequest = $transport->last();
    $filtered = esTable('consent_logs', $transport)->where('consented_at', '<', '2025-12-17')->count();

    expect($all)->toBe(42)
        ->and($allRequest->path)->toBe('/fulmo_openkvk/_count')
        ->and($allRequest->bodyString())->toBe('{"query":{"match_all":{}}}')
        ->and($filtered)->toBe(3)
        ->and(json_decode((string) $transport->last()->bodyString(), true))->toBe(['query' => ['range' => ['consented_at' => ['lt' => '2025-12-17']]]]);
});

it('answers exists from hits.total with size 0', function (): void {
    $transport = (new StubTransport)->push(esSearchResponse([], 2), esSearchResponse([], 0));

    expect(esTable(transport: $transport)->where('type', 'a')->orderBy('x')->exists())->toBeTrue()
        ->and(json_decode((string) $transport->last()->bodyString(), true))->toBe(['query' => ['term' => ['type' => ['value' => 'a']]], 'size' => 0, 'track_total_hits' => true])
        ->and(esTable(transport: $transport)->doesntExist())->toBeTrue();
});

it('paginates with an exact total from hits.total', function (): void {
    $transport = (new StubTransport)->push(
        esSearchResponse([], 12345),
        esSearchResponse([['_index' => 'i', '_id' => 'x', '_source' => ['a' => 1]]], 12345),
    );

    $page = esTable(transport: $transport)->where('type', 'a')->orderByDesc('timestamp')->paginate(25, ['*'], 'page', 3);

    [$countRequest, $pageRequest] = $transport->requests;

    expect($page->total())->toBe(12345)
        ->and($page->items())->toHaveCount(1)
        ->and(json_decode((string) $countRequest->bodyString(), true))->toBe(['query' => ['term' => ['type' => ['value' => 'a']]], 'size' => 0, 'track_total_hits' => true])
        ->and(json_decode((string) $pageRequest->bodyString(), true))->toBe([
            'query' => ['term' => ['type' => ['value' => 'a']]],
            'sort' => [['timestamp' => ['order' => 'desc']]],
            'from' => 50,
            'size' => 25,
        ]);
});

it('adds track_total_hits from the connection options to every search', function (): void {
    $transport = new StubTransport;
    $query = esQueryConnection($transport, ['track_total_hits' => true])->table('vehicles')->where('merk', 'VW');

    expect(esJson($query->toDsl()))->toBe(esJson(['index' => 'fulmo_vehicles', 'body' => [
        'query' => ['term' => ['merk' => ['value' => 'VW']]],
        'size' => 1000,
        'track_total_hits' => true,
    ]]));
});

it('chunks by id through a point in time with search_after', function (): void {
    $hit = fn (string $id, int $sort): array => ['_index' => 'fulmo_analytics_events', '_id' => $id, '_source' => ['n' => $sort], 'sort' => [$sort]];
    $transport = (new StubTransport)->push(
        Response::json(['id' => 'pit-1']),
        esSearchResponse([$hit('a', 1), $hit('b', 2)]),
        esSearchResponse([$hit('c', 3)]),
        Response::json(['succeeded' => true, 'num_freed' => 1]),
    );
    $seen = [];

    $done = esTable(transport: $transport)->where('type', 'a')->chunkById(2, function (Collection $rows, int $page) use (&$seen): void {
        $seen[$page] = $rows->pluck('id')->all();
    });

    [$open, $first, $second, $close] = $transport->requests;

    expect($done)->toBeTrue()
        ->and($seen)->toBe([1 => ['a', 'b'], 2 => ['c']])
        ->and($open->path)->toBe('/fulmo_analytics_events/_pit')
        ->and($open->query)->toBe(['keep_alive' => '1m'])
        ->and($first->path)->toBe('/_search')
        ->and(json_decode((string) $first->bodyString(), true))->toBe([
            'query' => ['term' => ['type' => ['value' => 'a']]],
            'size' => 2,
            'pit' => ['id' => 'pit-1', 'keep_alive' => '1m'],
            'sort' => [['_shard_doc' => ['order' => 'asc']]],
        ])
        ->and(json_decode((string) $second->bodyString(), true)['search_after'])->toBe([2])
        ->and($close->path)->toBe('/_pit')
        ->and($close->bodyString())->toBe('{"id":"pit-1"}');
});

it('closes the point in time when the callback stops', function (): void {
    $transport = (new StubTransport)->push(
        Response::json(['id' => 'pit-2']),
        esSearchResponse([['_index' => 'i', '_id' => 'a', '_source' => [], 'sort' => [1]]]),
    );

    $done = esTable(transport: $transport)->chunkById(1, fn (): bool => false);

    expect($done)->toBeFalse()
        ->and($transport->requests)->toHaveCount(3)
        ->and($transport->last()->path)->toBe('/_pit');
});

it('bulk inserts with ids lifted into the action and refresh honoured', function (): void {
    $transport = new StubTransport;

    $ok = esTable(transport: $transport)->insert([
        ['id' => 'e1', 'type' => 'click', 'at' => new DateTimeImmutable('2026-12-17 12:00:00+00:00')],
        ['type' => 'load', '_op_type' => 'create'],
    ]);
    $first = $transport->last();

    esTable(transport: $transport)->withoutRefresh()->insert(['type' => 'single']);

    expect($ok)->toBeTrue()
        ->and($first->path)->toBe('/_bulk')
        ->and($first->query)->toBe(['refresh' => 'true'])
        ->and($first->bodyString())->toBe(implode("\n", [
            '{"index":{"_index":"fulmo_analytics_events","_id":"e1"}}',
            '{"type":"click","at":"2026-12-17T12:00:00+00:00"}',
            '{"index":{"_index":"fulmo_analytics_events","op_type":"create"}}',
            '{"type":"load"}',
        ])."\n")
        ->and($transport->last()->query)->toBe(['refresh' => 'false'])
        ->and($transport->last()->bodyString())->toBe('{"index":{"_index":"fulmo_analytics_events"}}'."\n".'{"type":"single"}'."\n");
});

it('returns the generated id from insertGetId', function (): void {
    $transport = (new StubTransport)->push(Response::json(['errors' => false, 'items' => [['index' => ['_id' => 'gen-1', 'status' => 201]]]]));

    expect(esTable(transport: $transport)->insertGetId(['type' => 'x']))->toBe('gen-1');
});

it('updates by id and by query with a painless script', function (): void {
    $transport = (new StubTransport)->push(Response::json(['updated' => 1]));

    $updated = esTable('session_replays', $transport)->where('id', 'r1')->update(['status' => 'completed', 'meta.count' => 2]);
    $request = $transport->last();

    expect($updated)->toBe(1)
        ->and($request->path)->toBe('/fulmo_session_replays/_update_by_query')
        ->and($request->query)->toBe(['refresh' => 'true'])
        ->and(json_decode((string) $request->bodyString(), true))->toBe([
            'query' => ['term' => ['_id' => ['value' => 'r1']]],
            'conflicts' => 'proceed',
            'script' => [
                'source' => 'ctx._source.status = params.status; ctx._source.meta.count = params.meta_count;',
                'params' => ['status' => 'completed', 'meta_count' => 2],
            ],
        ]);
});

it('deletes by query and by id', function (): void {
    $transport = (new StubTransport)->push(Response::json(['deleted' => 7]), Response::json(['deleted' => 0]));

    $deleted = esTable('consent_logs', $transport)->where('consented_at', '<', '2025-12-17')->delete();
    $byQuery = $transport->last();
    $none = esTable('consent_logs', $transport)->withoutRefresh()->delete('c1');

    expect($deleted)->toBe(7)
        ->and($byQuery->path)->toBe('/fulmo_consent_logs/_delete_by_query')
        ->and($byQuery->query)->toBe(['conflicts' => 'abort', 'refresh' => 'true'])
        ->and($byQuery->bodyString())->toBe('{"query":{"range":{"consented_at":{"lt":"2025-12-17"}}}}')
        ->and($none)->toBe(0)
        ->and($transport->last()->query)->toBe(['conflicts' => 'abort', 'refresh' => 'false'])
        ->and($transport->last()->bodyString())->toBe('{"query":{"term":{"_id":{"value":"c1"}}}}');
});

it('proceeds on version conflicts when asked', function (): void {
    $transport = (new StubTransport)->push(Response::json(['deleted' => 3]), Response::json(['deleted' => 1]));

    $builder = esTable('consent_logs', $transport)->where('consented_at', '<', '2025-12-17');

    expect($builder->proceedOnConflicts())->toBe($builder);

    $builder->delete();
    $proceed = $transport->last();
    esTable('consent_logs', $transport)->proceedOnConflicts()->onConflicts('abort')->delete('c1');

    expect($proceed->query)->toBe(['conflicts' => 'proceed', 'refresh' => 'true'])
        ->and($transport->last()->query)->toBe(['conflicts' => 'abort', 'refresh' => 'true'])
        ->and(fn () => esTable('consent_logs', $transport)->onConflicts('skip'))
        ->toThrow(InvalidArgumentException::class, 'skip is an invalid conflict option, valid options are: abort, proceed');
});

it('runs rawSearch on the query index and rawDsl as given', function (): void {
    $transport = (new StubTransport)->push(
        esSearchResponse([['_index' => 'fulmo_vehicles', '_id' => 'AB123C', '_source' => ['merk' => 'VW']]], 1),
        Response::json(['aggregations' => ['x' => ['value' => 1]]]),
    );

    $rows = esTable('vehicles', $transport)->rawSearch(['query' => ['match_all' => new stdClass], 'from' => 20, 'size' => 10]);
    $rawPath = $transport->last()->path;
    $raw = esTable('vehicles', $transport)->rawDsl(['index' => 'fulmo_analytics_events*', 'body' => ['size' => 0]]);

    expect($rows)->toBe([['merk' => 'VW', '_id' => 'AB123C', 'id' => 'AB123C', '_meta' => ['_index' => 'fulmo_vehicles', '_score' => null]]])
        ->and($rawPath)->toBe('/fulmo_vehicles/_search')
        ->and($raw)->toBe(['aggregations' => ['x' => ['value' => 1]]])
        ->and($transport->last()->path)->toBe('/fulmo_analytics_events%2A/_search');
});

it('logs searches with their body and records nothing while pretending', function (): void {
    $transport = new StubTransport;
    $connection = esQueryConnection($transport);
    $connection->enableQueryLog();

    $connection->table('vehicles')->where('merk', 'VW')->get();
    $logged = $connection->getQueryLog()[0]['query'];
    $pretended = $connection->pretend(fn (Connection $connection) => $connection->table('vehicles')->get());

    expect($logged)->toBe('POST /fulmo_vehicles/_search {"query":{"term":{"merk":{"value":"VW"}}},"size":1000}')
        ->and($pretended[0]['query'])->toBe('POST /fulmo_vehicles/_search {"size":1000}')
        ->and($transport->requests)->toHaveCount(1);
});

function vehicleMapping(): Response
{
    $field = fn (string $name, array $mapping): array => [$name => ['full_name' => $name, 'mapping' => [$name => $mapping]]];

    return Response::json(['fulmo_vehicles' => ['mappings' => [
        ...$field('merk', ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]]),
        ...$field('kenteken', ['type' => 'keyword']),
        ...$field('omschrijving', ['type' => 'text']),
        ...$field('datum', ['type' => 'date']),
        ...$field('_id', ['type' => '_id']),
    ]]]);
}

it('resolves text fields to their keyword subfield from the mapping, once per index', function (): void {
    $transport = (new StubTransport)->push(vehicleMapping());
    $connection = esQueryConnection($transport, ['bypass_map_validation' => false]);

    $dsl = $connection->table('vehicles')
        ->where('merk', 'VW')->whereIn('kenteken', ['AB123C'])->wherePrefix('merk', 'V')->where('merk', 'like', '%olks%')
        ->where('datum', '>', '2020-01-01')->whereBetween('merk', ['A', 'Z'])->whereNotNull('merk')->where('id', 'AB123C')
        ->orderBy('merk')->orderByDesc('datum')
        ->toDsl();
    $again = $connection->table('vehicles')->where('merk', 'Opel')->toDsl();

    expect(esJson($dsl))->toBe(esJson(['index' => 'fulmo_vehicles', 'body' => [
        'query' => ['bool' => ['must' => [
            ['term' => ['merk.keyword' => ['value' => 'VW']]],
            ['terms' => ['kenteken' => ['AB123C']]],
            ['prefix' => ['merk.keyword' => ['value' => 'V']]],
            ['wildcard' => ['merk.keyword' => ['value' => '*olks*']]],
            ['range' => ['datum' => ['gt' => '2020-01-01']]],
            ['range' => ['merk' => ['gte' => 'A', 'lte' => 'Z']]],
            ['exists' => ['field' => 'merk']],
            ['term' => ['_id' => ['value' => 'AB123C']]],
        ]]],
        'sort' => [['merk.keyword' => ['order' => 'asc']], ['datum' => ['order' => 'desc']]],
        'size' => 1000,
    ]]))
        ->and($again['body']['query'])->toBe(['term' => ['merk.keyword' => ['value' => 'Opel']]])
        ->and($transport->requests)->toHaveCount(1)
        ->and($transport->requests[0]->path)->toBe('/fulmo_vehicles/_mapping/field/%2A');
});

it('throws for a text field without a keyword subfield, as pdphilip', function (): void {
    $connection = esQueryConnection((new StubTransport)->push(vehicleMapping()), ['bypass_map_validation' => false]);

    expect(fn () => $connection->table('vehicles')->where('omschrijving', 'x')->toDsl())
        ->toThrow(InvalidArgumentException::class, 'omschrijving does not have a keyword field.');
});

it('lets withFieldMap override the mapping lookup without fetching it', function (): void {
    $transport = new StubTransport;
    $connection = esQueryConnection($transport, ['bypass_map_validation' => false]);

    $dsl = $connection->table('vehicles')->withFieldMap(['merk' => 'merk.raw'])->where('merk', 'VW')->orderBy('merk')->toDsl();

    expect($dsl['body'])->toBe(['query' => ['term' => ['merk.raw' => ['value' => 'VW']]], 'sort' => [['merk.raw' => ['order' => 'asc']]], 'size' => 1000])
        ->and($transport->requests)->toBe([]);
});

it('uses fields as given and fetches no mapping with bypass_map_validation', function (): void {
    $transport = new StubTransport;

    $dsl = esQueryConnection($transport, ['bypass_map_validation' => true])->table('vehicles')->where('merk', 'VW')->orderBy('merk')->toDsl();

    expect($dsl['body'])->toBe(['query' => ['term' => ['merk' => ['value' => 'VW']]], 'sort' => [['merk' => ['order' => 'asc']]], 'size' => 1000])
        ->and($transport->requests)->toBe([]);
});
