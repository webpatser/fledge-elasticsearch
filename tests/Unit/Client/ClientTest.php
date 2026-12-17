<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\ClientBuilder;
use Fledge\Elasticsearch\Client\Exceptions\ArrayAccessException;
use Fledge\Elasticsearch\Client\Exceptions\ClientResponseException;
use Fledge\Elasticsearch\Client\Exceptions\MissingParameterException;
use Fledge\Elasticsearch\Client\Exceptions\ServerResponseException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Client\Refresh;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Tests\Support\StubTransport;
use Fledge\Elasticsearch\Transport\Auth;
use Fledge\Elasticsearch\Transport\HttpTransport;
use Fledge\Elasticsearch\Transport\Ndjson;
use Fledge\Elasticsearch\Transport\Request;

beforeEach(function (): void {
    $this->transport = new StubTransport;
    $this->client = new Client($this->transport);
});

it('splits search params into path, query string and body', function (): void {
    $this->client->search([
        'index' => ['news', 'archive'],
        'body' => ['query' => ['term' => ['id' => 1.0]]],
        '_source_includes' => ['title', 'id'],
        'timeout' => '2s',
        'track_total_hits' => true,
        'filter_path' => 'hits.hits',
        'not_a_param' => 'dropped',
    ]);

    $request = $this->transport->last();

    expect($request->method)->toBe(HttpMethod::Post)
        ->and($request->path)->toBe('/news%2Carchive/_search')
        ->and($request->query)->toBe([
            '_source_includes' => 'title,id',
            'timeout' => '2s',
            'track_total_hits' => 'true',
            'filter_path' => 'hits.hits',
        ])
        ->and($request->body)->toBe('{"query":{"term":{"id":1.0}}}');
});

it('searches with GET and no body when the body is empty', function (): void {
    $this->client->search(['scroll' => '1m']);

    $request = $this->transport->last();

    expect($request->method)->toBe(HttpMethod::Get)
        ->and($request->path)->toBe('/_search')
        ->and($request->target())->toBe('/_search?scroll=1m')
        ->and($request->body)->toBeNull()
        ->and($request->header('Content-Type'))->toBeNull()
        ->and($request->header('Accept'))->toBe('application/vnd.elasticsearch+json; compatible-with=9');
});

it('sends compatible-with=9 JSON headers with a body', function (): void {
    $this->client->search(['body' => ['size' => 0]]);

    expect($this->transport->last()->header('Content-Type'))->toBe(Client::JSON);
});

it('sends bulk bodies as streamed NDJSON with enum query values', function (): void {
    $this->client->bulk([
        'index' => 'docs',
        'refresh' => Refresh::WaitFor,
        'body' => [
            ['index' => ['_id' => 'a/1']],
            ['title' => 'één', 'score' => 2.0],
            [],
            '{"delete":{"_id":"b"}}',
        ],
    ]);

    $request = $this->transport->last();

    expect($request->method)->toBe(HttpMethod::Post)
        ->and($request->path)->toBe('/docs/_bulk')
        ->and($request->query)->toBe(['refresh' => 'wait_for'])
        ->and($request->body)->toBeInstanceOf(Ndjson::class)
        ->and($request->header('Content-Type'))->toBe('application/vnd.elasticsearch+x-ndjson; compatible-with=9')
        ->and($request->bodyString())->toBe(
            '{"index":{"_id":"a\/1"}}'."\n"
            .'{"title":"\u00e9\u00e9n","score":2.0}'."\n"
            ."{}\n"
            .'{"delete":{"_id":"b"}}'."\n"
        );
});

it('chunks NDJSON bodies and replays them on every iteration', function (): void {
    $lines = array_map(fn (int $i): array => ['n' => str_repeat('x', 100), 'i' => $i], range(1, 50));
    $body = Ndjson::from($lines, 1024);

    $chunks = iterator_to_array($body, false);

    expect(count($chunks))->toBeGreaterThan(1)
        ->and(implode('', $chunks))->toBe($body->toString())
        ->and(substr_count($body->toString(), "\n"))->toBe(50);
});

it('reads NDJSON bodies from a file with a known length', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'ndjson');
    file_put_contents($path, "{\"index\":{}}\n{\"a\":1}\n");

    $body = Ndjson::fromFile($path, 4);

    expect($body->length)->toBe(21)
        ->and($body->toString())->toBe("{\"index\":{}}\n{\"a\":1}\n");

    unlink($path);
});

it('throws MissingParameterException for a bulk without a body', function (): void {
    $this->client->bulk(['index' => 'docs']);
})->throws(MissingParameterException::class, 'The parameter body is required');

it('maps 4xx responses to ClientResponseException like elasticsearch-php', function (): void {
    $error = ['error' => ['type' => 'index_not_found_exception', 'reason' => 'no such index [nope]'], 'status' => 404];
    $this->transport->push(new Response(404, [], json_encode($error), 'Not Found'));

    try {
        $this->client->search(['index' => 'nope']);
        $this->fail('Expected a ClientResponseException');
    } catch (ClientResponseException $e) {
        expect($e->getCode())->toBe(404)
            ->and($e->getMessage())->toBe('404 Not Found: '.json_encode($error))
            ->and($e->isMissingIndex())->toBeTrue()
            ->and($e->getResponse()['error']['type'])->toBe('index_not_found_exception');
    }
});

it('maps 5xx responses to ServerResponseException', function (): void {
    $this->transport->push(new Response(503, [], '{"error":"unavailable"}', 'Service Unavailable'));

    $this->client->search();
})->throws(ServerResponseException::class, '503 Service Unavailable: {"error":"unavailable"}');

it('never throws for HEAD requests and reads them as booleans', function (): void {
    $this->transport->push(new Response(404, [], '', 'Not Found'), new Response(200));

    expect($this->client->request(HttpMethod::Head, '/missing')->asBool())->toBeFalse()
        ->and($this->client->request(HttpMethod::Head, 'present')->asBool())->toBeTrue()
        ->and($this->transport->last()->path)->toBe('/present');
});

it('passes a 200 with timed_out through untouched', function (): void {
    $this->transport->push(Response::json(['timed_out' => true, 'hits' => ['hits' => []]]));

    $response = $this->client->search(['index' => 'slow']);

    expect($response['timed_out'])->toBeTrue()
        ->and($response->getStatusCode())->toBe(200)
        ->and($response->hits->hits)->toBe([]);
});

it('keeps responses read-only', function (): void {
    $response = Response::json(['a' => 1]);

    $response['a'] = 2;
})->throws(ArrayAccessException::class);

it('returns concurrently results in argument order while overlapping the calls', function (): void {
    $this->transport->latency = 0.2;
    $start = microtime(true);

    $results = Client::concurrently(
        first: fn () => $this->client->search(['index' => 'one']),
        second: fn () => $this->client->searchAsync(['index' => 'two']),
        third: fn () => 'plain',
    );

    expect(microtime(true) - $start)->toBeLessThan(0.35)
        ->and(array_keys($results))->toBe(['first', 'second', 'third'])
        ->and($results['first'])->toBeInstanceOf(Response::class)
        ->and($results['third'])->toBe('plain');
});

it('keeps a bounded bulk window in flight', function (): void {
    $this->transport->latency = 0.1;
    $start = microtime(true);
    $window = $this->client->bulkWindow(3);

    foreach (range(1, 6) as $i) {
        $window->send(['index' => 'docs', 'body' => [['index' => []], ['i' => $i]]]);
        expect($window->pending)->toBeLessThanOrEqual(3);
    }

    $responses = $window->flush();

    expect(microtime(true) - $start)->toBeLessThan(0.3)
        ->and(array_keys($responses))->toBe([0, 1, 2, 3, 4, 5])
        ->and($this->transport->requests)->toHaveCount(6);
});

it('builds an HTTP client from a pdphilip-shaped config', function (): void {
    $client = Client::fromConfig([
        'auth_type' => 'http',
        'hosts' => ['https://es.example.com:9243'],
        'api_key' => 'secret',
        'api_id' => 'id',
        'options' => ['ssl_verification' => false, 'retries' => 2, 'connections_per_host' => 4],
        'index_prefix' => 'ignored_',
    ]);

    $transport = $client->transport;

    expect($transport)->toBeInstanceOf(HttpTransport::class)
        ->and($transport->auth?->header)->toBe('ApiKey '.base64_encode('id:secret'))
        ->and($transport->retries)->toBe(2)
        ->and($transport->connectionsPerHost)->toBe(4)
        ->and($transport->sslVerification)->toBeFalse()
        ->and($transport->pool->nodes()[0]->origin())->toBe('https://es.example.com:9243');
});

it('decodes Elastic Cloud ids', function (): void {
    $cloudId = 'my-deployment:'.base64_encode('eu-west-1.aws.found.io:9243$abc123$kib456');

    expect(Auth::cloudHost($cloudId))->toBe('https://abc123.eu-west-1.aws.found.io:9243')
        ->and(Auth::basic('elastic', 'pw')->header)->toBe('Basic '.base64_encode('elastic:pw'));
});

it('rejects invalid configs', function (array $config, string $message): void {
    expect(fn () => ClientBuilder::fromConfig($config))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'cloud without id' => [['auth_type' => 'cloud'], 'requires `cloud_id`'],
    'http without hosts' => [['auth_type' => 'http', 'hosts' => []], 'requires `hosts`'],
    'unknown auth type' => [['auth_type' => 'ldap'], 'Must be: http or cloud'],
]);

it('drops the raw body after decoding and re-encodes on asString()', function (): void {
    $response = new Response(200, [], '{"a":{"b":1.5}}');

    expect($response['a']['b'])->toBe(1.5)
        ->and($response->asString())->toBe('{"a":{"b":1.5}}')
        ->and($response->asObject()->a->b)->toBe(1.5);

    $kept = new Response(200, [], '{ "a" : 1 }');

    expect($kept->asString())->toBe('{ "a" : 1 }')
        ->and($kept['a'])->toBe(1)
        ->and($kept->asString())->toBe('{ "a" : 1 }');
});

it('keeps non-JSON bodies readable after a failed decode', function (): void {
    $response = new Response(200, [], 'green open docs');

    expect(fn () => $response->asArray())->toThrow(JsonException::class)
        ->and($response->asString())->toBe('green open docs');
});

it('marks read-only endpoints and idempotent methods on the request', function (): void {
    $this->client->search(['index' => 'a', 'body' => ['size' => 1]]);
    $search = $this->transport->last();

    $this->client->bulk(['body' => [['delete' => ['_id' => 1]]]]);
    $bulk = $this->transport->last();

    expect($search->readOnly)->toBeTrue()
        ->and($search->idempotent())->toBeTrue()
        ->and($bulk->readOnly)->toBeFalse()
        ->and($bulk->idempotent())->toBeFalse()
        ->and(new Request(HttpMethod::Post, '/a/_update_by_query')->idempotent())->toBeFalse()
        ->and(new Request(HttpMethod::Delete, '/a/_doc/1')->idempotent())->toBeTrue();
});

it('decodes once and keeps the decoded value for repeated property and offset access', function (): void {
    $response = new Response(200, [], '{"hits":{"total":{"value":2},"hits":[{"_id":"1"}]}}');

    $first = $response->hits;

    expect($response->hits)->toBe($first)
        ->and($response->asObject())->toBe($response->asObject())
        ->and($response['hits']['total']['value'])->toBe(2)
        ->and($response->hits->total->value)->toBe(2);
});

it('drops the errors of an abandoned bulk window without unhandled future errors, after logging them', function (): void {
    $logged = [];
    $logger = new class($logged) extends Psr\Log\AbstractLogger
    {
        /** @param list<string> $logged */
        public function __construct(private array &$logged) {}

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->logged[] = $level.': '.$message;
        }
    };

    $this->transport->push(Response::json(['error' => 'boom'], 500), Response::json(['error' => 'boom'], 500));
    $window = $this->client->bulkWindow(4, logger: $logger);
    $window->send(['body' => [['index' => []], ['i' => 1]]]);
    $window->send(['body' => [['index' => []], ['i' => 2]]]);

    unset($window);
    gc_collect_cycles();
    Fledge\Async\delay(0.01);

    expect($logged)->toHaveCount(2)
        ->and($logged[0])->toStartWith('warning: ')
        ->and($logged[0])->toContain('500');
});

it('drops abandoned bulk window errors silently without a logger', function (): void {
    $this->transport->push(Response::json(['error' => 'boom'], 500));
    $window = $this->client->bulkWindow(4);
    $window->send(['body' => [['index' => []], ['i' => 1]]]);

    unset($window);
    gc_collect_cycles();
    Fledge\Async\delay(0.01);

    expect($this->transport->requests)->toHaveCount(1);
});

it('JSON encodes object bodies like elasticsearch-php', function (): void {
    $this->client->search(['index' => 'a', 'body' => (object) ['query' => ['match_all' => new stdClass]]]);
    $this->client->request(HttpMethod::Post, '/a/_count', body: new ArrayObject(['query' => ['match_all' => new stdClass]]));

    expect($this->transport->requests[0]->method)->toBe(HttpMethod::Post)
        ->and($this->transport->requests[0]->bodyString())->toBe('{"query":{"match_all":{}}}')
        ->and($this->transport->requests[0]->header('Content-Type'))->toBe(Client::JSON)
        ->and($this->transport->requests[1]->bodyString())->toBe('{"query":{"match_all":{}}}');
});
