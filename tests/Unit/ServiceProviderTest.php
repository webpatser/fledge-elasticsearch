<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Laravel\ElasticsearchServiceProvider;

it('boots the service provider', function (): void {
    expect(app()->getProvider(ElasticsearchServiceProvider::class))
        ->toBeInstanceOf(ElasticsearchServiceProvider::class);
});

it('binds the Client to the elasticsearch connection client, lazily', function (): void {
    config()->set('database.connections.elasticsearch', ['driver' => 'elasticsearch', 'hosts' => ['http://localhost:9200']]);

    $client = app(Fledge\Elasticsearch\Client\Client::class);

    expect($client)->toBe(Illuminate\Support\Facades\DB::connection('elasticsearch')->getClient());

    $swapped = Fledge\Elasticsearch\Client\Client::fake();
    Illuminate\Support\Facades\DB::connection('elasticsearch')->setClient($swapped);

    expect(app(Fledge\Elasticsearch\Client\Client::class))->toBe($swapped);
});
