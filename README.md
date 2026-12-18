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

Available endpoints: `search`, `msearch`, `count`, `get`, `mget`, `index`, `create`, `update`, `delete`, `bulk`, `deleteByQuery`, `updateByQuery`, `scroll`, `clearScroll`, `openPointInTime`, `closePointInTime`, `fieldCaps`, `exists`, plus the `indices()` (including data streams, `close`, `open` and `rollover`), `ilm()`, `tasks()`, `ingest()`, `enrich()` and `cluster()` namespaces, and the newer `esql()`, `inference()` and `asyncSearch()` namespaces plus `reindex()` (see below). Anything else goes through `request()`:

```php
use Fledge\Elasticsearch\Client\HttpMethod;

$client->request(HttpMethod::Get, '/_cat/indices', ['format' => 'json']);
```

A 4xx throws `ClientResponseException`, a 5xx `ServerResponseException`; the code is the HTTP status. A 200 with `timed_out: true` is returned as is. Bulk and msearch bodies are streamed as NDJSON; `Ndjson::fromFile()` sends a bulk file without loading it.

Network failures mark the node dead and retry on the next one; when every node is dead the one due soonest is still tried, so a single-node setup never blacks out. The timeout is one deadline for the whole call, retries included: each retry gets only the time left, and once it passes the call fails without further retries. A read that times out does not mark its node dead, nor does a request whose deadline passed while it waited for a free socket. GET, HEAD, DELETE and read-only POSTs (search, msearch, count, mget, ...) may be retried after they reached the server; writes are only retried when they never left the client, so a bulk or index request never runs twice.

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

### Timeouts

`options.timeout` bounds every request. `withTimeout()` gives a client on the same transport and connection pool whose requests use their own timeout instead, shorter or longer than the configured one:

```php
$hits = $client->withTimeout(3)->searchAsync(['index' => 'docs', 'body' => $query]);
$client->withTimeout(120)->bulk(['index' => 'docs', 'body' => $lines]);
$client->withTimeout(60)->bulkWindow(inFlight: 4);   // every bulk of the window gets 60 s
```

It covers sync calls, `*Async()` twins, namespaces (`->indices()`, `->tasks()`, ...), msearch and the bulk window. Follow-ups started from the derived client inherit its timeout: the polls of `AsyncSearchHandle::wait()`, `EsqlAsyncQuery::wait()` and `PendingTask` (`wait()`, `status()`, `cancel()`, including `reindexTask()`). Like the configured timeout it is one deadline per call, shared by its retries. When it expires the request fails with a `TransportException` and its socket is closed, so the pool slot is free for the next request instead of staying busy until Elasticsearch answers. `0` means no limit, `withTimeout(null)` restores the configured timeout. It is a client option, never sent to Elasticsearch: the endpoint's own `timeout` param (`'timeout' => '2s'`) still bounds the work on the server. A timed-out write is not resent (see retries above), and the server may still finish it.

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

Not supported: relations, soft deletes, cursor pagination, geo, nested and highlight builders, and aggregations on the DSL builder. Use `rawSearch()` or `rawDsl()` for those, or ES|QL `stats()` for aggregations (see [ES|QL](#esql)).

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

Vector and ranking fields:

```php
Schema::create('posts', function (Blueprint $index): void {
    $index->text('title');
    $index->denseVector('embedding', dims: 1024, similarity: 'cosine');   // also index:, elementType:, indexOptions: ['type' => 'hnsw', 'm' => 16]
    $index->semanticText('body_semantic', inferenceId: 'e5');             // also searchInferenceId:, chunkingSettings:
    $index->sparseVector('tokens');
    $index->rankFeature('pagerank');                                      // positiveScoreImpact: false for "lower is better"
    $index->rankFeatures('topics');
});
```

Null options are left out of the mapping, so the Elasticsearch defaults apply. An unknown `similarity` or `elementType` throws `InvalidArgumentException`.

## Vector and hybrid search

`knn()`, `semantic()`, `hybrid()` and `rerank()` live on the query builder and reach Eloquent through `Model::query()`:

```php
// kNN with a vector you computed yourself
Post::query()->knn('embedding', $vector, k: 10, candidates: 100)->get();

// kNN with a filter; the closure's wheres become the kNN filter
Post::query()
    ->knn('embedding', $vector, k: 10, filter: fn ($q) => $q->where('status', 'live'))
    ->get();

// let Elasticsearch embed the text at search time
Post::query()->knn('embedding', k: 10, inferenceId: 'e5', text: 'cheap flights to Lisbon')->get();

// semantic query on a semantic_text field, combined with the other wheres
Post::where('status', 'live')->semantic('body_semantic', 'cheap flights to Lisbon')->get();
Post::query()->semantic('body_semantic', 'lisbon')->orSemantic('body_semantic', 'porto')->get();
```

`hybrid()` searches with retrievers and fuses them with reciprocal rank fusion (`rrf()`, the default with more than one retriever) or `linear()`:

```php
use Fledge\Elasticsearch\Query\Retrievers;

Post::where('status', 'live')   // outer wheres filter every retriever
    ->hybrid(fn (Retrievers $r) => $r
        ->standard(fn ($q) => $q->where('title', 'like', 'lisbon'))
        ->knn('embedding', $vector, k: 10)
        ->rrf(rankWindowSize: 100)
    )
    ->rerank('body', 'cheap flights', inferenceId: 'my-reranker')   // text_similarity_reranker over the fused hits
    ->minScore(0.2)
    ->get();

// weighted score fusion instead of rrf: weights by retriever position
$r->linear(weights: [2, 1], normalizer: 'minmax');   // none, minmax or l2_norm
```

The `rrf` and `linear` retrievers and `rerank()` need an Enterprise or trial license; on Basic Elasticsearch answers 403 "license non-compliant". The `rank_window_size` defaults to `max(from + size, 10)`. `rerank()` also works without `hybrid()`, over the wheres and `knn()`. Sorting a query that has a hybrid fusion throws, because the fusion decides the order. `toDsl()` shows the compiled `knn` or `retriever` body.

## ES|QL

`$client->esql()` runs ES|QL. Values go as named params and are never written into the query string:

```php
$result = $client->esql()->query(
    'FROM posts | WHERE status == ?status | LIMIT 10',
    ['status' => 'live'],
);

$result->columns();      // ['title' => 'text', 'status' => 'keyword', ...]
$result->rows();         // Collection of associative arrays, also for columnar: true
$result->first();
$result->pluck('title');
count($result);
```

A list is sent as positional `?` params. Options go in the third argument (`columnar`, `locale`, `filter`, `profile`, `time_zone`, `include_ccs_metadata`, `include_execution_metadata`, `settings`, `tables`, `allow_partial_results`, plus `drop_null_columns`); a non-JSON `format` is rejected because the result is read as JSON. Without an explicit `limit()` ES|QL returns at most 1000 rows. `queryAsync()` returns a `Future`.

### Fluent builder

`Model::esql()` (or `$client->esql()->from('posts')` without a model) builds the query with Laravel-style calls. Each call appends a pipe command in call order:

```php
$rows = Post::esql()
    ->where('status', 'live')
    ->lookupJoin('authors', on: 'author_id')
    ->stats('count = COUNT(*)', by: 'category')
    ->sortDesc('count')
    ->limit(20)
    ->get();                     // Collection of rows

Post::esql()->where('status', 'live')->toEsql();    // "FROM posts METADATA _id\n| WHERE status == ?p0" (one command per line)
Post::esql()->where('status', 'live')->getBindings();   // ['p0' => 'live']
```

Available calls: `from`, `withMetadata`, `withOptions`, `where` (operators `=`, `==`, `!=`, `<>`, `<`, `<=`, `>`, `>=`, `like`, `not like`, `rlike`, `not rlike`, nested closures), `orWhere`, `whereIn`, `whereNotIn`, `whereNull`, `whereNotNull`, `whereBetween`, `whereNotBetween`, `whereRaw`, `keep`, `drop`, `eval`, `rename`, `stats(by:)`, `sort`, `sortDesc`, `orderBy`, `limit(by:)`, `take`, `dedup`, `lookupJoin(on:)`, `fork`, `fuse`, `raw`. Read with `get()`, `getAsync()`, `first()`, `pluck()`, `count()`, `result()` (the raw `EsqlResult`) or `async()`.

- Values in `where`, `whereIn`, `whereBetween` and the bindings of `whereRaw()` and `raw()` always go out as `?pN` params. Column and index names are validated and quoted; `eval()` and `stats()` expressions are code, so bind values through `where()` or `raw()`, never by concatenation.
- `Model::esql()` reads `METADATA _id` by default and returns hydrated models while the rows still carry `_id`; after a `stats()` or `keep()` that drops it you get plain rows. Without a model `get()` always returns rows.
- `dedup('slug')` compiles to `LIMIT 1 BY slug`, a preview feature in Elasticsearch 9.4 and 9.5. `sort()` first to choose which row survives.
- `fuse()` needs `fork()` branches, each with its own `limit()`, and the `_id`, `_index` and `_score` metadata:

```php
Post::esql()
    ->withMetadata('_index', '_score')
    ->fork(
        fn ($q) => $q->where('title', 'like', '*lisbon*')->sortDesc('_score')->limit(50),
        fn ($q) => $q->where('status', 'live')->sortDesc('published_at')->limit(50),
    )
    ->fuse()                    // rrf; fuse('linear', normalizer: 'minmax', weights: ['fork1' => 2.0]) is the alternative
    ->limit(10)
    ->get();
```

### Async queries

```php
$query = $client->esql()->submit('FROM logs-* | STATS count = COUNT(*) BY host', options: ['keep_on_completion' => true]);
$result = $query->wait(pollInterval: 0.5, timeout: 60);   // EsqlResult; sleeps on fibers between polls

$query->get();      // poll once
$query->stop();     // stop and return what was found so far
$query->delete();

Post::esql()->stats('count = COUNT(*)')->async()->wait();   // from the builder
```

`wait()` throws `WaitTimeoutException` when the timeout passes first. The low-level calls are `getAsyncQuery()`, `stopAsyncQuery()` and `deleteAsyncQuery()`; the submit twin is `submitAsync()`. The builder keeps its own `->async()`. `wait()` rejects a `pollInterval` of zero or less and long-polls the server between checks; a cancelled task or query throws `TaskFailedException`.

## Inference

`$client->inference()` manages inference endpoints and reads the common task types as Collections:

```php
$inference = $client->inference();

$inference->put(
    'e5',
    task: 'text_embedding',
    service: 'elasticsearch',
    settings: ['model_id' => '.multilingual-e5-small', 'num_allocations' => 1, 'num_threads' => 1],
);

$inference->embed('e5', ['first text', 'second']);            // Collection of float vectors
$inference->sparseEmbed('elser', 'surfboard');                // Collection of token => weight maps
$inference->completion('chat', 'Say hi');                     // string, or a Collection for a list of inputs
$inference->rerank('my-reranker', 'cheap flights', $docs, topN: 3);   // Collection of ['index', 'score', 'text'], best first

$inference->infer('e5', 'text', task: 'text_embedding');      // the raw Response
$inference->get('e5');                                        // get() lists every endpoint, get(task: 'rerank') one task type
$inference->update('e5', ['service_settings' => ['num_allocations' => 2]]);
$inference->delete('e5', force: true);
```

`put()` also takes `taskSettings:`, `chunkingSettings:` and `params:`. Every method has an `*Async()` twin returning a `Future`.

## Async search and reindex

```php
$handle = $client->asyncSearch()->submit('posts', ['query' => ['match' => ['title' => 'lisbon']]], [
    'wait_for_completion_timeout' => '1s',
    'keep_on_completion' => true,
]);

$handle->isRunning();
$response = $handle->wait(pollInterval: 0.5, timeout: 30);   // polls until done, then returns the final Response
$handle->cancel();                                           // deletes the stored search

$client->asyncSearch()->get($handle->id);      // also status(), delete()
```

`$handle->id` is null when the search finished within the submit and was not kept. `submitAsync()` and the other `*Async()` twins return a `Future`.

`reindex(['body' => [...]])` is the plain elasticsearch-php style call and returns a `Response`. `reindexTask()` (and `reindexTaskAsync()`) is the fluent helper: it runs as a background task (`wait_for_completion=false`) and polls the tasks API:

```php
$task = $client->reindexTask(from: 'posts_v1', to: 'posts_v2', body: ['conflicts' => 'proceed'], params: ['slices' => 'auto']);

$task->id;            // "node:123"
$task->status();      // GET /_tasks/{id}
$task->cancel();
$task->wait(pollInterval: 1.0, timeout: 600);   // the completed task Response
```

`wait()` throws `WaitTimeoutException` when the timeout passes and `TaskFailedException` when the task ended with an error or with failures. Both live in `Fledge\Elasticsearch\Client\Exceptions`.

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
$fake->lastTimeout();   // the withTimeout() seconds of the last request, null for the configured timeout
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
