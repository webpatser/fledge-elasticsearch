<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\ClientResponseException;
use Fledge\Elasticsearch\Client\HttpMethod;

// Replays representative request bodies of the overheid.io 2027 API (SearchBody for v2/v3, QueryBuilder and
// GeoQueryBuilder for v4, Suggest\ReferenceQuery, DatasetExportJob scroll) against a real Elasticsearch 9.5 at
// ES_HOST (default http://127.0.0.1:9200). The client must carry these bodies through verbatim.
// Fixtures live in tests/Fixtures/overheid/*.json and are decoded to objects so `{}` stays an object on the wire.

if (! function_exists('overheidFixture')) {
    function overheidFixture(string $name): object
    {
        $decoded = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/overheid/'.$name.'.json'), flags: JSON_THROW_ON_ERROR);

        assert(is_object($decoded));

        return $decoded;
    }
}

beforeEach(function (): void {
    $this->client = Client::fromConfig(['hosts' => [getenv('ES_HOST') ?: 'http://127.0.0.1:9200']]);
    $this->index = 'fledge-es-ovio-'.bin2hex(random_bytes(4));

    $rotterdam = [[4.3, 51.8], [4.7, 51.8], [4.7, 52.0], [4.3, 52.0], [4.3, 51.8]];
    $amsterdam = [[4.7, 52.2], [5.1, 52.2], [5.1, 52.5], [4.7, 52.5], [4.7, 52.2]];

    $this->client->indices()->create([
        'index' => $this->index,
        'body' => [
            'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
            'mappings' => ['properties' => [
                'id' => ['type' => 'keyword'],
                'ref' => ['type' => 'keyword'],
                'kvknummer' => ['type' => 'keyword'],
                'rechtsvorm' => ['type' => 'keyword'],
                'provincie' => ['type' => 'keyword'],
                'postcode' => ['type' => 'keyword'],
                'actief' => ['type' => 'boolean'],
                'omvang' => ['type' => 'rank_feature'],
                'plaats' => ['type' => 'text'],
                'bedrijfsnaam_slug' => ['type' => 'keyword'],
                'naam' => [
                    'type' => 'text',
                    'fields' => ['kern' => ['type' => 'text'], 'prefix' => ['type' => 'text']],
                ],
                'locatie' => ['type' => 'geo_point'],
                'geometrie' => ['type' => 'geo_shape'],
                'naam_suggest' => [
                    'type' => 'completion',
                    'contexts' => [['name' => 'actief', 'type' => 'category']],
                ],
            ]],
        ],
    ]);

    $docs = [
        ['id' => '1', 'ref' => 'r1', 'kvknummer' => '11111111', 'naam' => 'Bakkerij De Zon', 'plaats' => 'Rotterdam', 'provincie' => 'Zuid-Holland', 'rechtsvorm' => 'BV', 'actief' => true, 'omvang' => 50, 'postcode' => '3011AB', 'bedrijfsnaam_slug' => 'bakkerij-de-zon', 'locatie' => ['lat' => 51.9244, 'lon' => 4.4777], 'geometrie' => ['type' => 'polygon', 'coordinates' => [$rotterdam]], 'naam_suggest' => ['input' => ['Bakkerij De Zon'], 'contexts' => ['actief' => ['true']]]],
        ['id' => '2', 'ref' => 'r2', 'kvknummer' => '22222222', 'naam' => 'Zonnepanelen Amsterdam', 'plaats' => 'Amsterdam', 'provincie' => 'Noord-Holland', 'rechtsvorm' => 'NV', 'actief' => true, 'omvang' => 500, 'postcode' => '1011AB', 'bedrijfsnaam_slug' => 'zonnepanelen-amsterdam', 'locatie' => ['lat' => 52.3676, 'lon' => 4.9041], 'geometrie' => ['type' => 'polygon', 'coordinates' => [$amsterdam]], 'naam_suggest' => ['input' => ['Zonnepanelen Amsterdam'], 'contexts' => ['actief' => ['true']]]],
        ['id' => '3', 'ref' => 'r3', 'kvknummer' => '33333333', 'naam' => 'Zonnebloem Utrecht', 'plaats' => 'Utrecht', 'provincie' => 'Utrecht', 'rechtsvorm' => 'BV', 'actief' => false, 'omvang' => 5, 'postcode' => '3511AB', 'bedrijfsnaam_slug' => 'zonnebloem-utrecht', 'locatie' => ['lat' => 52.0907, 'lon' => 5.1214], 'naam_suggest' => ['input' => ['Zonnebloem Utrecht'], 'contexts' => ['actief' => ['false']]]],
        ['id' => '4', 'ref' => 'r4', 'kvknummer' => '11111111', 'naam' => 'Bakkerij De Zon Filiaal', 'plaats' => 'Rotterdam', 'provincie' => 'Zuid-Holland', 'rechtsvorm' => 'BV', 'actief' => true, 'omvang' => 10, 'postcode' => '3012CD', 'bedrijfsnaam_slug' => 'bakkerij-de-zon-filiaal', 'locatie' => ['lat' => 51.93, 'lon' => 4.48]],
    ];

    $body = [];

    foreach ($docs as $doc) {
        $body[] = ['index' => ['_id' => $doc['id']]];
        $body[] = $doc;
    }

    $bulk = $this->client->bulk(['index' => $this->index, 'refresh' => true, 'body' => $body]);

    expect($bulk['errors'])->toBeFalse();
});

afterEach(function (): void {
    $this->client->request(HttpMethod::Delete, '/'.$this->index, ['ignore_unavailable' => true]);
});

if (! function_exists('overheidIds')) {
    /**
     * @return list<string> the `_id` of every hit
     */
    function overheidIds(mixed $result): array
    {
        return array_map(fn (array $hit): string => $hit['_id'], $result['hits']['hits']);
    }
}

it('replays the v3 list body: bool must with exists, match and query_string, plus a geo_distance filter', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v3-list')]);

    expect($result['timed_out'])->toBeFalse()
        ->and($result['hits']['total']['value'])->toBe(2)
        ->and(overheidIds($result))->toBe(['1', '4'])
        ->and($result['hits']['hits'][0]['_source'])->toEqual(['id' => '1', 'naam' => 'Bakkerij De Zon', 'plaats' => 'Rotterdam', 'kvknummer' => '11111111']);
})->group('integration');

it('replays the v2 list body: match and query_string without exists, sorted descending', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v2-list')]);

    expect($result['hits']['total']['value'])->toBe(3)
        ->and(overheidIds($result))->toBe(['4', '3', '1'])
        ->and($result['hits']['hits'][0]['_source'])->toEqual(['id' => '4', 'naam' => 'Bakkerij De Zon Filiaal']);
})->group('integration');

it('replays the v3 document lookup and keeps derived fields out of _source', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v3-document')]);

    expect(overheidIds($result))->toBe(['2'])
        ->and($result['hits']['hits'][0]['_source'])->not->toHaveKeys(['naam_suggest', 'bedrijfsnaam_slug'])
        ->and($result['hits']['hits'][0]['_source']['naam'])->toBe('Zonnepanelen Amsterdam');
})->group('integration');

it('replays the v2 completion suggest with an actief context', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v2-suggest')]);
    $options = $result['suggest']['naam'][0]['options'];

    expect($options)->toHaveCount(1)
        ->and($options[0]['_id'])->toBe('2')
        ->and($options[0]['_source'])->toEqual(['id' => '2', 'naam' => 'Zonnepanelen Amsterdam']);
})->group('integration');

it('replays the v4 list body: term and terms filters with a cross_fields multi_match', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v4-list')]);
    $ids = overheidIds($result);
    sort($ids);

    expect($result['hits']['total']['value'])->toBe(2)
        ->and($ids)->toBe(['1', '4'])
        ->and($result['hits']['hits'][0]['_source'])->toHaveKeys(['id', 'ref', 'naam', 'rechtsvorm', 'provincie']);
})->group('integration');

it('replays the v4 match_all body with an id tie-breaker', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v4-match-all')]);

    expect($result['hits']['total']['value'])->toBe(4)
        ->and(overheidIds($result))->toBe(['1', '2', '3', '4'])
        ->and($result['hits']['hits'][1]['_source'])->toEqual(['id' => '2', 'ref' => 'r2']);
})->group('integration');

it('replays the v4 geo radius body with a _geo_distance sort', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v4-geo-radius')]);

    expect(overheidIds($result))->toBe(['1', '4'])
        ->and($result['hits']['hits'][0]['sort'][0])->toBeLessThan(1.0)
        ->and($result['hits']['hits'][1]['sort'][0])->toBeGreaterThan(500.0)
        ->and($result['hits']['hits'][1]['sort'][0])->toBeLessThan(2000.0);
})->group('integration');

it('replays the v4 geo bounding box body', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v4-geo-box')]);

    expect(overheidIds($result))->toBe(['1', '4']);
})->group('integration');

it('replays the v4 geo around body: exists filter and nearest first without a maximum distance', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v4-geo-around')]);

    expect($result['hits']['total']['value'])->toBe(4)
        ->and(overheidIds($result))->toBe(['2', '3']);
})->group('integration');

it('replays the v4 geo punt body: a point shape that intersects geo_shape', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('v4-geo-punt')]);

    expect(overheidIds($result))->toBe(['1']);
})->group('integration');

it('replays the suggest ReferenceQuery body: constant_score, dis_max, rank_feature, collapse and highlight', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('reference-query')]);
    $hits = $result['hits']['hits'];

    // track_total_hits false: no total in the response. Docs 1 and 4 share a kvknummer, so collapse keeps one.
    expect($result['hits'])->not->toHaveKey('total')
        ->and($hits)->toHaveCount(1)
        ->and($hits[0]['_source']['kvknummer'])->toBe('11111111')
        ->and($hits[0]['fields']['kvknummer'])->toBe(['11111111'])
        ->and($hits[0]['matched_queries'])->toContain('prefix')
        ->and($hits[0])->toHaveKey('highlight');
})->group('integration');

it('replays the ReferenceQuery match_none body for an empty input', function (): void {
    $result = $this->client->search(['index' => $this->index, 'body' => overheidFixture('reference-empty')]);

    expect($result['hits']['hits'])->toBe([]);
})->group('integration');

it('passes _source_includes and _source_excludes through on search, get and mget', function (): void {
    $search = $this->client->search([
        'index' => $this->index,
        '_source_includes' => 'id,naam,locatie',
        '_source_excludes' => 'locatie',
        'body' => ['query' => ['match_all' => (object) []], 'sort' => [['id' => 'asc']], 'size' => 1],
    ]);

    $get = $this->client->get([
        'index' => $this->index,
        'id' => '1',
        '_source_includes' => 'id,ref,naam,geometrie',
        '_source_excludes' => 'geometrie',
    ]);

    $mget = $this->client->mget([
        'index' => $this->index,
        '_source_includes' => 'id,ref',
        'body' => ['ids' => ['1', '2']],
    ]);

    expect($search['hits']['hits'][0]['_source'])->toEqual(['id' => '1', 'naam' => 'Bakkerij De Zon'])
        ->and($get['_source'])->toEqual(['id' => '1', 'ref' => 'r1', 'naam' => 'Bakkerij De Zon'])
        ->and($mget['docs'][1]['_source'])->toEqual(['id' => '2', 'ref' => 'r2']);
})->group('integration');

it('passes a timeout through and returns the timed_out flag untouched', function (): void {
    // A timed out search is still a 200 with partial hits; whether this one trips depends on the node,
    // so the check is that the flag is carried as a boolean and nothing is thrown or rewritten.
    $result = $this->client->search([
        'index' => $this->index,
        'timeout' => '1nanos',
        'body' => ['query' => ['match_all' => (object) []], 'size' => 10],
    ]);

    expect($result->getStatusCode())->toBe(200)
        ->and($result['timed_out'])->toBeBool()
        ->and($result['hits']['hits'])->toBeArray();

    $inBody = $this->client->search(['index' => $this->index, 'body' => ['timeout' => '1nanos', 'query' => ['match_all' => (object) []]]]);

    expect($inBody['timed_out'])->toBeBool();
})->group('integration');

it('raises index_not_found_exception for a missing index', function (): void {
    try {
        $this->client->search(['index' => $this->index.'-missing', 'body' => overheidFixture('v4-match-all')]);
        $this->fail('Expected a ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(404)
            ->and($e->getMessage())->toContain('index_not_found_exception')
            ->and($e->isMissingIndex())->toBeTrue();
    }
})->group('integration');

it('reads the 404 partial body of getAlias with a comma list', function (): void {
    $alias = $this->index.'-alias';

    $this->client->indices()->updateAliases(['body' => ['actions' => [['add' => ['index' => $this->index, 'alias' => $alias]]]]]);

    expect($this->client->indices()->getAlias(['name' => $alias])->asArray())->toHaveKey($this->index);

    try {
        $this->client->indices()->getAlias(['name' => $alias.',missing-alias-'.$this->index]);
        $this->fail('Expected a ClientResponseException');
    } catch (ClientResponseException $e) {
        $partial = $e->getResponse()->asArray();

        expect($e->getCode())->toBe(404)
            ->and($e->isMissingIndex())->toBeFalse()
            ->and($partial['status'])->toBe(404)
            ->and($partial['error'])->toContain('missing-alias-'.$this->index)
            ->and($partial[$this->index]['aliases'])->toHaveKey($alias);
    }
})->group('integration');

it('scrolls with sort _doc as the export job does and clears the scroll', function (): void {
    $first = $this->client->search(['index' => $this->index, 'scroll' => '1m', 'body' => overheidFixture('export-scroll')]);
    $scrollId = $first['_scroll_id'];
    $ids = overheidIds($first);

    expect($first['hits']['hits'])->toHaveCount(2)
        ->and($scrollId)->toBeString();

    while (true) {
        $page = $this->client->scroll(['body' => ['scroll_id' => $scrollId, 'scroll' => '1m']]);

        if ($page['hits']['hits'] === []) {
            break;
        }

        $scrollId = $page['_scroll_id'];
        $ids = [...$ids, ...overheidIds($page)];
    }

    sort($ids);

    expect($ids)->toBe(['1', '2', '3', '4']);

    $cleared = $this->client->clearScroll(['body' => ['scroll_id' => $scrollId]]);

    expect($cleared['succeeded'])->toBeTrue();

    try {
        $this->client->scroll(['body' => ['scroll_id' => $scrollId, 'scroll' => '1m']]);
        $this->fail('Expected the cleared scroll to be gone');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(404);
    }
})->group('integration');
