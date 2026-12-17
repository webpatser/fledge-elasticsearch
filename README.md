# Fledge Elasticsearch

Elasticsearch client, Laravel database driver and Eloquent integration for Fledge. Requests run on Fledge's fiber-aware async HTTP client, so parallel queries and bulk writes share one event loop without Guzzle or PSR-7. It speaks Elasticsearch 9 (`compatible-with=9` headers) and has no dependency on `elasticsearch/elasticsearch`.

## Requirements

PHP 8.6 only. This package supports only the latest stable PHP release.

## Installation

```bash
composer require webpatser/fledge-elasticsearch
```

The service provider is auto-discovered and registers the `elasticsearch` database driver.

## Configuration

Add a connection to `config/database.php`. The keys follow pdphilip/elasticsearch, so existing blocks keep working:

```php
'elasticsearch' => [
    'driver' => 'elasticsearch',
    'auth_type' => env('ES_AUTH_TYPE', 'http'),   // http or cloud
    'hosts' => explode(',', env('ES_HOSTS', 'http://localhost:9200')),
    'username' => env('ES_USERNAME', ''),
    'password' => env('ES_PASSWORD', ''),
    'cloud_id' => env('ES_CLOUD_ID', ''),
    'api_id' => env('ES_API_ID', ''),
    'api_key' => env('ES_API_KEY', ''),
    'ssl_cert' => env('ES_SSL_CA', ''),           // CA bundle file or directory
    'ssl' => ['cert' => '', 'cert_password' => '', 'key' => '', 'key_password' => ''],
    'index_prefix' => env('ES_INDEX_PREFIX', false),
    'options' => [
        'ssl_verification' => true,
        'retries' => 3,                  // retries on another node after a network failure
        'timeout' => 0,                  // seconds per request, 0 for none
        'connect_timeout' => 10,
        'connections_per_host' => 8,     // keep-alive sockets per node
        'resurrect_after' => 5,          // seconds a dead node is skipped
        'default_limit' => 1000,         // search size when a query has no limit()
        'track_total_hits' => null,      // added to every builder search when set
        'allow_id_sort' => false,
        'bypass_map_validation' => false,
        'auto_create_index' => true,     // create a missing index and rerun the query
    ],
],
```

With `auth_type` set to `cloud`, `cloud_id` replaces `hosts`. An API key wins over basic auth when both are set.

## Client

The client keeps the elasticsearch-php call shape: params arrays in, a `Response` out.

```php
use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\ClientResponseException;
use Illuminate\Support\Facades\DB;

$client = app(Client::class);   // the elasticsearch connection's client
// or DB::connection('elasticsearch')->getClient(),
// or standalone: Client::fromConfig(config('database.connections.elasticsearch'))

$response = $client->search([
    'index' => 'products',
    'body' => ['query' => ['match' => ['name' => 'surfboard']]],
    '_source_includes' => 'id,name',
]);

$hits = $response['hits']['hits'];          // array access
$total = $response->asArray()['hits']['total']['value'];

$client->indices()->create(['index' => 'products', 'body' => ['mappings' => [/* ... */]]]);
$exists = $client->indices()->exists(['index' => 'products'])->asBool();   // HEAD never throws

try {
    $client->get(['index' => 'products', 'id' => 'missing']);
} catch (ClientResponseException $e) {
    $e->getCode();          // 404
    $e->getMessage();       // "404 Not Found: {...Elasticsearch error JSON...}"
    $e->isMissingIndex();   // true for index_not_found_exception
}
```

Available endpoints: `search`, `msearch`, `count`, `get`, `mget`, `index`, `create`, `update`, `delete`, `bulk`, `deleteByQuery`, `updateByQuery`, `scroll`, `clearScroll`, `openPointInTime`, `closePointInTime`, `fieldCaps`, `exists`, plus the `indices()` (including data streams, `close`, `open` and `rollover`), `ilm()`, `tasks()`, `ingest()`, `enrich()` and `cluster()` namespaces. Anything else goes through `request()`:

```php
use Fledge\Elasticsearch\Client\HttpMethod;

$client->request(HttpMethod::Get, '/_cat/indices', ['format' => 'json']);
```

A 4xx throws `ClientResponseException`, a 5xx `ServerResponseException`; the code is the HTTP status. A 200 with `timed_out: true` is returned as is. Bulk and msearch bodies are streamed as NDJSON; `Ndjson::fromFile()` sends a bulk file without loading it.

Network failures mark the node dead and retry on the next one; when every node is dead the one due soonest is still tried, so a single-node setup never blacks out. A read that times out is retried without marking its node dead. GET, HEAD, DELETE and read-only POSTs (search, msearch, count, mget, ...) may be retried after they reached the server; writes are only retried when they never left the client, so a bulk or index request never runs twice.

Keep-alive and POST: a POST (bulk, update, `*_by_query`, an index without id, and also search, msearch and count with a body) is never sent on a keep-alive connection that sat idle for more than 2 seconds; it opens a fresh connection instead. Elasticsearch sends no `Keep-Alive` timeout, so after that grace the client cannot tell whether the server or a load balancer has closed the socket, and a request that dies on a stale socket may already have run, so a write could not be retried safely. This is fledge-fiber's HTTP client rule and deliberate: under a steady write load the connections stay warm, after a pause the first write costs one TCP (and TLS) handshake. GET, HEAD, PUT and DELETE reuse idle connections.

## Concurrency

Every endpoint has an `*Async()` twin returning a `Fledge\Async\Future`. `Client::concurrently()` runs closures in their own fibers and returns the results in argument order:

```php
[$orders, $customers] = Client::concurrently(
    fn () => $client->searchAsync(['index' => 'orders', 'body' => $ordersQuery]),
    fn () => $client->count(['index' => 'customers']),
);
```

A bulk window keeps a bounded number of `_bulk` requests in flight on the same keep-alive pool:

```php
$window = $client->bulkWindow(inFlight: 4);

foreach ($batches as $lines) {
    $window->send(['body' => $lines, 'refresh' => false]);
}

$responses = $window->flush();
```

## Models

```php
use Fledge\Elasticsearch\Eloquent\Model;

final class Product extends Model
{
    protected $index = 'products';       // behind the connection's index_prefix

    protected $defaultLimit = 50;        // search size without limit(), 0 for the connection default

    protected $fillable = ['name', 'price', 'tags'];

    protected function casts(): array
    {
        return ['price' => 'float'];
    }
}

Product::where('tags', 'surf')->whereBetween('price', [100, 500])->orderBy('price')->get();
Product::wherePrefix('name', 'long')->pluck('name');
Product::find('abc123');
Product::where('brand', 'Firewire')->paginate(25);       // total from hits.total
Product::query()->chunkById(500, fn ($products) => /* ... */);   // point in time + search_after
Product::withoutRefresh()->insert($rows);                 // one _bulk request
Product::where('status', 'stale')->proceedOnConflicts()->delete();   // _delete_by_query with conflicts=proceed
Product::updateOrCreate(['sku' => 'FW-1'], ['price' => 649.0]);
Product::rawSearch(['query' => ['match' => ['name' => 'fish']]]);
Product::where('name', 'fish')->toDsl();                  // the search params get() would send
```

Supported where clauses: `where` (`=`, `!=`, `<>`, `<`, `<=`, `>`, `>=`, `like`, `not like`), `whereIn`, `whereNotIn`, `whereBetween`, `whereNull`, `whereNotNull`, `whereNot`, `wherePrefix`, `whereRaw` (a DSL array) and nested closures, each with its `or` variant. Text fields resolve to their `.keyword` subfield from the index mapping for exact matches and sorts, unless `bypass_map_validation` is on. Keys are the documents' `_id`; hit metadata (`_index`, `_score`, `sort`, `highlight`) is on `$model->getMeta()`.

Not supported: relations, soft deletes, cursor pagination, aggregation, geo, nested and highlight builders. Use `rawSearch()` or `rawDsl()` for those.

### Dynamic indices

`DynamicIndex` spreads a model over time-suffixed indices such as `events_2026_12`:

```php
use Fledge\Elasticsearch\Eloquent\Concerns\DynamicIndex;

final class Event extends Model
{
    use DynamicIndex;

    protected $index = 'events';
}

Event::where('type', 'click')->get();   // reads events* (readSuffix())
Event::create(['type' => 'click']);     // writes events_2026_12 (writeSuffix())
$event->update([...]);                  // stays in the index the document came from
(new Event)->setSuffix('_2026_11');     // pins one suffix for this instance
```

Override `readSuffix()` or `writeSuffix()` for another scheme.

### Auto-created indices

With `auto_create_index` on (the default), a query on a missing index creates it and runs again. A model that overrides `mappingDefinition(Blueprint $index)` gets its index created with that mapping.

## Schema

```php
use Fledge\Elasticsearch\Schema\Blueprint;
use Fledge\Elasticsearch\Schema\Schema;

Schema::createIfNotExists('products', function (Blueprint $index): void {
    $index->keyword('sku');
    $index->text('name', hasKeyword: true);
    $index->float('price');
    $index->geoPoint('location');
    $index->date('created_at');
    $index->withSetting('number_of_replicas', 0);
});

Schema::dropIfExists('products');
Schema::on('other')->hasTable('products');
```

## Testing

`Client::fake()` returns a client on a `FakeTransport` that records every request and answers from a queue (an empty search result when the queue is empty):

```php
use Fledge\Elasticsearch\Testing\FakeTransport;

$fake = FakeTransport::install();     // binds the faked Client and puts it under every elasticsearch connection
$fake->pushHits([['id' => '1', 'name' => 'Fish']]);
$fake->pushMissingIndex('products');
$fake->rejectsSort('price');
$fake->timesOut();

// ... run the code under test ...

$fake->lastRequest();   // method, path, index, query, body
$fake->lastBody();      // the decoded JSON body
```

To answer from the request itself, give the fake a responder. It runs once the queue is empty (queued responses still win) until `respondUsing(null)`, and gets the recorded request with an NDJSON body decoded under `lines`, plus the raw `Request`. Return a body array for a 200, or a `Response` for any other status:

```php
$fake->respondUsing(fn (array $request) => [
    'errors' => false,
    'items' => array_map(
        fn (array $action) => ['index' => ['_id' => $action['index']['_id'] ?? null, 'status' => 201]],
        array_values(array_filter($request['lines'], fn (array $line) => isset($line['index']))),
    ),
]);
```

Models hit the fake too. Without the container, hand a connection the fake client yourself: `$connection->setClient($fake->client)`.

## Credits

The Eloquent, query and schema layers are ported in part from [pdphilip/elasticsearch](https://github.com/pdphilip/laravel-elasticsearch) by Peter David Philip (MIT). See `NOTICE`.

## License

MIT
