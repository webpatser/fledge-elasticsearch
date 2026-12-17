<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\EsqlAsyncQuery;
use Fledge\Elasticsearch\Esql\Builder;
use Fledge\Elasticsearch\Testing\FakeTransport;
use Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures\Event;
use Fledge\Elasticsearch\Tests\Unit\Eloquent\Fixtures\MonthlyEvent;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

describe('plain builder', function (): void {
    beforeEach(function (): void {
        $this->client = Client::fake();
        $this->fake = $this->client->faked();
        $this->columns = [['name' => 'title', 'type' => 'keyword'], ['name' => 'views', 'type' => 'long']];
    });

    it('sends the compiled query with named params and returns rows', function (): void {
        $this->fake->push(['columns' => $this->columns, 'values' => [['a', 1], ['b', 2]]]);

        $rows = new Builder($this->client)->from('posts')->where('status', 'live')->keep('title', 'views')->get();

        expect($this->fake->last()['method'])->toBe('POST')
            ->and($this->fake->last()['path'])->toBe('/_query')
            ->and($this->fake->lastBody())->toBe([
                'query' => "FROM posts\n| WHERE status == ?p0\n| KEEP title, views",
                'params' => [['p0' => 'live']],
            ])
            ->and($rows)->toBeInstanceOf(Collection::class)
            ->and($rows->all())->toBe([['title' => 'a', 'views' => 1], ['title' => 'b', 'views' => 2]]);
    });

    it('omits params when there are no bindings and passes options', function (): void {
        new Builder($this->client)->from('posts')->withOptions(['locale' => 'nl-NL', 'bogus' => 1])->get();

        expect($this->fake->lastBody())->toBe(['query' => 'FROM posts', 'locale' => 'nl-NL']);
    });

    it('appends LIMIT 1 for first() without changing the builder', function (): void {
        $this->fake->push(['columns' => $this->columns, 'values' => [['a', 1]]]);
        $query = new Builder($this->client)->from('posts')->sortDesc('views');

        expect($query->first())->toBe(['title' => 'a', 'views' => 1])
            ->and($this->fake->lastBody()['query'])->toBe("FROM posts\n| SORT views DESC\n| LIMIT 1")
            ->and($query->toEsql())->toBe("FROM posts\n| SORT views DESC");
    });

    it('returns null from first() without rows', function (): void {
        $this->fake->push(['columns' => $this->columns, 'values' => []]);

        expect(new Builder($this->client)->from('posts')->first())->toBeNull();
    });

    it('plucks one column', function (): void {
        $this->fake->push(['columns' => $this->columns, 'values' => [['a', 1], ['b', 2]]]);

        expect(new Builder($this->client)->from('posts')->pluck('title')->all())->toBe(['a', 'b']);
    });

    it('counts through STATS count = COUNT(*)', function (): void {
        $this->fake->push(['columns' => [['name' => 'count', 'type' => 'long']], 'values' => [[42]]]);

        $count = new Builder($this->client)->from('posts')->where('status', 'live')->count();

        expect($count)->toBe(42)
            ->and($this->fake->lastBody())->toBe([
                'query' => "FROM posts\n| WHERE status == ?p0\n| STATS count = COUNT(*)",
                'params' => [['p0' => 'live']],
            ]);
    });

    it('submits async with the compiled query', function (): void {
        $this->fake->push(['id' => 'q1', 'is_running' => true]);

        $query = new Builder($this->client)->from('posts')->where('a', 1)->withOptions(['locale' => 'en'])->async(['keep_alive' => '1d']);

        expect($query)->toBeInstanceOf(EsqlAsyncQuery::class)
            ->and($query->id)->toBe('q1')
            ->and($this->fake->last()['path'])->toBe('/_query/async')
            ->and($this->fake->lastBody())->toBe([
                'query' => "FROM posts\n| WHERE a == ?p0",
                'params' => [['p0' => 1]],
                'locale' => 'en',
                'keep_alive' => '1d',
            ]);
    });

    it('runs get() on a fiber with getAsync()', function (): void {
        $this->fake->push(['columns' => $this->columns, 'values' => [['a', 1]]]);

        $rows = new Builder($this->client)->from('posts')->getAsync()->await();

        expect($rows->all())->toBe([['title' => 'a', 'views' => 1]]);
    });

    it('keeps rows plain without a model even when they carry _id', function (): void {
        $this->fake->push(['columns' => [['name' => '_id', 'type' => 'keyword']], 'values' => [['x']]]);

        expect(new Builder($this->client)->from('posts')->withMetadata('_id')->get()->all())->toBe([['_id' => 'x']]);
    });
});

describe('Model::esql()', function (): void {
    beforeEach(function (): void {
        config()->set('database.connections.elasticsearch', [
            'driver' => 'elasticsearch',
            'hosts' => ['http://localhost:9200'],
            'index_prefix' => 'app_',
            'options' => ['bypass_map_validation' => true],
        ]);
        DB::purge('elasticsearch');
        $this->fake = FakeTransport::install();
    });

    it('presets the prefixed index and _id metadata', function (): void {
        $query = Event::esql();

        expect($query)->toBeInstanceOf(Builder::class)
            ->and($query->getModel())->toBeInstanceOf(Event::class)
            ->and($query->where('type', 'deploy')->toEsql())->toBe("FROM app_events METADATA _id\n| WHERE type == ?p0");
    });

    it('reads DynamicIndex models through their read suffix', function (): void {
        expect(MonthlyEvent::esql()->toEsql())->toBe('FROM app_monthly_events* METADATA _id');
    });

    it('hydrates models when rows carry _id', function (): void {
        $this->fake->push([
            'columns' => [
                ['name' => '_id', 'type' => 'keyword'],
                ['name' => '_index', 'type' => 'keyword'],
                ['name' => 'type', 'type' => 'keyword'],
                ['name' => 'count', 'type' => 'long'],
            ],
            'values' => [['e1', 'app_events', 'deploy', '3'], ['e2', 'app_events', 'build', 5]],
        ]);

        $events = Event::esql()->withMetadata('_index')->where('count', '>', 1)->get();

        expect($this->fake->lastBody()['query'])->toBe("FROM app_events METADATA _id, _index\n| WHERE count > ?p0")
            ->and($events)->toBeInstanceOf(EloquentCollection::class)
            ->and($events)->toHaveCount(2)
            ->and($events->first())->toBeInstanceOf(Event::class)
            ->and($events->first()->id)->toBe('e1')
            ->and($events->first()->count)->toBe(3)
            ->and($events->first()->label)->toBe('DEPLOY#3')
            ->and($events->first()->exists)->toBeTrue()
            ->and($events->first()->getMeta())->toBe(['_index' => 'app_events', '_score' => null])
            ->and($events->first()->toArray())->not->toHaveKey('_index');
    });

    it('hydrates from first()', function (): void {
        $this->fake->push(['columns' => [['name' => '_id', 'type' => 'keyword'], ['name' => 'type', 'type' => 'keyword']], 'values' => [['e1', 'deploy']]]);

        $event = Event::esql()->first();

        expect($event)->toBeInstanceOf(Event::class)
            ->and($event->type)->toBe('deploy');
    });

    it('returns plain rows when the projection drops _id', function (): void {
        $this->fake->push(['columns' => [['name' => 'count', 'type' => 'long'], ['name' => 'type', 'type' => 'keyword']], 'values' => [[2, 'deploy']]]);

        $rows = Event::esql()->stats('count = COUNT(*)', by: 'type')->get();

        expect($rows)->not->toBeInstanceOf(EloquentCollection::class)
            ->and($rows->all())->toBe([['count' => 2, 'type' => 'deploy']])
            ->and($this->fake->lastBody()['query'])->toBe("FROM app_events METADATA _id\n| STATS count = COUNT(*) BY type");
    });
});
