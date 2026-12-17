<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Laravel\Connection;
use Fledge\Elasticsearch\Schema\Blueprint;
use Fledge\Elasticsearch\Schema\Builder;
use Fledge\Elasticsearch\Schema\Schema;
use Fledge\Elasticsearch\Tests\Support\StubTransport;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    foreach (['elasticsearch' => '', 'elasticsearch_other' => 'other_'] as $name => $prefix) {
        config()->set("database.connections.$name", [
            'driver' => 'elasticsearch',
            'hosts' => ['http://localhost:9200'],
            'index_prefix' => $prefix,
        ]);
    }
});

/**
 * @return array{StubTransport, Builder}
 */
function schemaOn(string $name = 'elasticsearch'): array
{
    $connection = DB::connection($name);
    assert($connection instanceof Connection);
    $transport = new StubTransport;
    $connection->setClient(new Client($transport));

    return [$transport, $connection->getSchemaBuilder()];
}

function missing(): Response
{
    return Response::json([], 404);
}

function fixtureJson(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/schema/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('resolves the schema builder through the facade and Schema::on', function (): void {
    expect(DB::connection('elasticsearch')->getSchemaBuilder())->toBeInstanceOf(Builder::class)
        ->and(Schema::on('elasticsearch_other')->getConnection()->getName())->toBe('elasticsearch_other')
        ->and(Schema::connection()->getConnection()->getName())->toBe('elasticsearch');
});

it('sends the migration calls to the default connection through static calls', function (): void {
    $transport = new StubTransport;
    $transport->push(missing());
    DB::connection('elasticsearch')->setClient(new Client($transport));

    Schema::createIfNotExists('things', fn (Blueprint $index) => $index->keyword('name'));

    expect($transport->requests)->toHaveCount(2)
        ->and($transport->requests[1]->method)->toBe(HttpMethod::Put)
        ->and($transport->requests[1]->path)->toBe('/things');
});

it('skips createIfNotExists when the index exists', function (): void {
    [$transport, $schema] = schemaOn();

    $schema->createIfNotExists('things', fn (Blueprint $index) => $index->keyword('name'));

    expect($transport->requests)->toHaveCount(1)
        ->and($transport->requests[0]->method)->toBe(HttpMethod::Head)
        ->and($transport->requests[0]->path)->toBe('/things');
});

it('attaches the index prefix once', function (): void {
    [$transport, $schema] = schemaOn('elasticsearch_other');
    $transport->push(missing(), Response::json([]), missing(), Response::json([]));

    $schema->createIfNotExists('things', fn (Blueprint $index) => $index->keyword('name'));
    $schema->createIfNotExists('other_pre', fn (Blueprint $index) => $index->keyword('name'));

    expect(array_map(fn ($r) => $r->method->value.' '.$r->path, $transport->requests))
        ->toBe(['HEAD /other_things', 'PUT /other_things', 'HEAD /other_pre', 'PUT /other_pre']);
});

it('creates an index and its alias', function (): void {
    [$transport, $schema] = schemaOn();
    $transport->push(Response::json([]), missing());

    $schema->create('things_v2', function (Blueprint $index): void {
        $index->alias('things');
        $index->integer('rank');
    });

    expect(array_map(fn ($r) => $r->method->value.' '.$r->path, $transport->requests))
        ->toBe(['PUT /things_v2', 'HEAD /_alias/things', 'PUT /things_v2/_alias/things'])
        ->and(json_decode((string) $transport->requests[0]->body, true))
        ->toBe(['mappings' => ['properties' => ['rank' => ['type' => 'integer']]]]);
});

it('drops an index, and only when it exists for dropIfExists', function (): void {
    [$transport, $schema] = schemaOn();
    $transport->push(missing());

    $schema->dropIfExists('gone');
    $schema->dropIfExists('there');
    $schema->deleteIfExists('there');
    $schema->delete('there');

    expect(array_map(fn ($r) => $r->method->value.' '.$r->path, $transport->requests))
        ->toBe(['HEAD /gone', 'HEAD /there', 'DELETE /there', 'HEAD /there', 'DELETE /there', 'DELETE /there']);
});

it('swallows a failed drop like pdphilip', function (): void {
    [$transport, $schema] = schemaOn();
    $transport->push(Response::json([]), Response::json(['error' => 'boom'], 500));

    $schema->dropIfExists('there');

    expect($transport->requests)->toHaveCount(2);
});

it('reports hasTable and indexExists', function (): void {
    [$transport, $schema] = schemaOn();
    $transport->push(Response::json([]), missing());

    expect($schema->hasTable('a'))->toBeTrue()
        ->and($schema->indexExists('b'))->toBeFalse();
});

it('has no index types', function (): void {
    [, $schema] = schemaOn();

    $schema->hasIndex('a', 'b');
})->throws(LogicException::class, 'does not support index types');

it('adds fields to an existing index with table()', function (): void {
    [$transport, $schema] = schemaOn();

    $schema->table('things', fn (Blueprint $index) => $index->keyword('extra'));

    expect($transport->requests)->toHaveCount(1)
        ->and($transport->requests[0]->method)->toBe(HttpMethod::Put)
        ->and($transport->requests[0]->path)->toBe('/things/_mapping')
        ->and(json_decode((string) $transport->requests[0]->body, true))
        ->toBe(['properties' => ['extra' => ['type' => 'keyword']]]);
});

it('closes the index around a settings change in table()', function (): void {
    [$transport, $schema] = schemaOn();

    $schema->modify('things', function (Blueprint $index): void {
        $index->withSetting('number_of_replicas', 2);
    });

    expect(array_map(fn ($r) => $r->method->value.' '.$r->path, $transport->requests))
        ->toBe(['PUT /things/_mapping', 'POST /things/_close', 'PUT /things/_settings', 'POST /things/_open'])
        ->and(json_decode((string) $transport->requests[2]->body, true))
        ->toBe(['settings' => ['number_of_replicas' => 2]]);
});

it('compiles field types and modifiers', function (): void {
    [, $schema] = schemaOn();

    $body = $schema->compileMapping(function (Blueprint $index): void {
        $index->withSetting('number_of_shards', 2);
        $index->withMapping('dynamic', 'strict');
        $index->keyword('kind');
        $index->text('title', hasKeyword: true);
        $index->text('plain');
        $index->integer('count');
        $index->integer('big', unsigned: true);
        $index->long('l');
        $index->short('s');
        $index->byte('b');
        $index->unsignedLong('ul');
        $index->float('f');
        $index->double('d');
        $index->boolean('flag');
        $index->date('at');
        $index->date('day', 'yyyy-MM-dd');
        $index->geo('where');
        $index->geoPoint('point');
        $index->geoShape('shape');
        $index->keyword('copied')->copyTo('all')->indexField(false)->nullValue('none')->docValues(false);
        $index->keyword('Camel')->searchAnalyzer('s')->searchQuoteAnalyzer('q')->boost(2);
        $index->keyword('tagged')->ignore_above(64);
    });

    expect($body)->toBe([
        'mappings' => [
            'properties' => [
                'kind' => ['type' => 'keyword'],
                'title' => [
                    'type' => 'text',
                    'fields' => [
                        'keyword' => ['type' => 'keyword', 'ignore_above' => 256],
                    ],
                ],
                'plain' => ['type' => 'text'],
                'count' => ['type' => 'integer'],
                'big' => ['type' => 'unsigned_long'],
                'l' => ['type' => 'long'],
                's' => ['type' => 'short'],
                'b' => ['type' => 'byte'],
                'ul' => ['type' => 'unsigned_long'],
                'f' => ['type' => 'float'],
                'd' => ['type' => 'double'],
                'flag' => ['type' => 'boolean'],
                'at' => ['type' => 'date'],
                'day' => ['type' => 'date', 'format' => 'yyyy-MM-dd'],
                'where' => ['type' => 'geo_point'],
                'point' => ['type' => 'geo_point'],
                'shape' => ['type' => 'geo_shape'],
                'copied' => ['type' => 'keyword', 'index' => false, 'null_value' => 'none', 'copy_to' => 'all', 'doc_values' => false],
                'camel' => ['type' => 'keyword', 'boost' => 2, 'search_analyzer' => 's', 'search_quote_analyzer' => 'q'],
                'tagged' => ['type' => 'keyword', 'ignore_above' => 64],
            ],
            'dynamic' => 'strict',
        ],
        'settings' => ['number_of_shards' => 2],
    ]);
});

it('folds a field declared twice into the first one as a sub-field', function (): void {
    [, $schema] = schemaOn();

    $body = $schema->compileMapping(function (Blueprint $index): void {
        $index->text('title');
        $index->keyword('title', ['ignore_above' => 64]);
    });

    expect($body['mappings']['properties']['title'])->toBe([
        'type' => 'text',
        'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 64]],
    ]);
});

it('rejects malformed modifiers', function (Closure $define, string $message): void {
    [, $schema] = schemaOn();

    expect(fn () => $schema->compileMapping($define))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'text null value' => [fn (Blueprint $b) => $b->text('a')->nullValue('x'), 'text fields can\'t have a nullValue'],
    'boost' => [fn (Blueprint $b) => $b->keyword('a')->boost('high'), 'Boost modifier must be numeric'],
    'dynamic' => [fn (Blueprint $b) => $b->nested('a')->dynamic('yes'), 'Dynamic modifier must be a boolean'],
    'format' => [fn (Blueprint $b) => $b->date('a')->format(5), 'Format modifier must be a string'],
]);

it('rejects an unknown dynamic option', function (): void {
    (new Blueprint('x'))->dynamic('maybe');
})->throws(InvalidArgumentException::class, 'invalid dynamic option');

/*
 * The three migrations below are the real overheid.io files, only the imports
 * changed to Fledge\Elasticsearch\Schema. Each .json is the body pdphilip 5.7.1
 * compiles for the same migration (Grammar::compileMapping on its Blueprint).
 */
it('sends the body pdphilip sends for the real migration', function (string $migration, string $fixture): void {
    app()->detectEnvironment(static fn (): string => 'local');
    [$transport] = schemaOn();
    $transport->push(missing());

    (require __DIR__.'/../../Fixtures/schema/'.$migration.'.migration.php')->up();

    $expected = fixtureJson($fixture);
    $index = array_key_first($expected);

    expect($transport->requests)->toHaveCount(2)
        ->and($transport->requests[0]->method)->toBe(HttpMethod::Head)
        ->and($transport->requests[0]->path)->toBe('/'.$index)
        ->and($transport->requests[1]->method)->toBe(HttpMethod::Put)
        ->and($transport->requests[1]->path)->toBe('/'.$index)
        ->and(json_decode((string) $transport->requests[1]->body, true))->toBe($expected[$index]);
})->with([
    'openkvk v2 (completion, geo, text with keyword)' => ['openkvk_v2', 'openkvk_v2'],
    'recall v3 (nested in nested)' => ['recall', 'recall'],
    'openbag (unsigned long, geo)' => ['openbag', 'openbag'],
]);
