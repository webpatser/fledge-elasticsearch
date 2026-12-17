<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\Exceptions\TransportException;
use Fledge\Elasticsearch\Client\HttpMethod;
use Fledge\Elasticsearch\Tests\Support\FixtureServer;
use Fledge\Elasticsearch\Transport\Ndjson;

// Real sockets against tests/Fixtures/keep-alive-http-server.php (no Elasticsearch needed).

beforeEach(function (): void {
    $this->server = new FixtureServer;
    $this->client = Client::builder()->hosts([$this->server->host()])->retries(0)->build();
});

afterEach(function (): void {
    $this->server->stop();
});

it('reuses one keep-alive connection for sequential requests', function (): void {
    $first = $this->client->search(['index' => 'a', 'body' => ['size' => 1]]);
    $second = $this->client->search(['index' => 'b']);

    expect($first['method'])->toBe('POST')
        ->and($first['path'])->toBe('/a/_search')
        ->and($second['method'])->toBe('GET')
        ->and($second['connection'])->toBe($first['connection']);
});

it('sends a write after 2 s idle on a fresh connection, with a full pool', function (): void {
    // fledge-fiber does not send a non-idempotent request on a keep-alive
    // connection idle past its 2 s grace (Elasticsearch sends no Keep-Alive
    // timeout): the server may have closed it, and a write is never resent.
    // With the pool full the idle socket is closed for a new one, which used
    // to deadlock (fixed in fledge-fiber 13.48). The canary runs in a child
    // process killed after 15 s, so a return of the deadlock fails this test
    // instead of stalling the suite.
    $process = proc_open([PHP_BINARY, __DIR__.'/../../Fixtures/post-after-idle.php', $this->server->host()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    stream_set_blocking($pipes[1], false);
    $output = '';
    $deadline = microtime(true) + 15;

    while (! str_contains($output, "\n") && microtime(true) < $deadline) {
        $read = [$pipes[1]];
        $write = $except = null;

        if (stream_select($read, $write, $except, 0, 100_000) > 0) {
            $chunk = fread($pipes[1], 8192);
            $output .= $chunk === false ? '' : $chunk;

            if (feof($pipes[1])) {
                break;
            }
        }
    }

    proc_terminate($process, 9);
    proc_close($process);

    expect($output)->not->toBe('', 'The POST-after-idle canary hung for 15 s: the pool deadlock is back');

    $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

    expect($result['error'])->toBeNull()
        ->and($result['seconds'])->toBeLessThan(2.0)
        ->and($result['connections'])->toHaveCount(3)
        ->and($result['connections'][1])->not->toBe($result['connections'][0])
        ->and($result['connections'][2])->toBe($result['connections'][1]);
});

it('overlaps concurrently() requests on one loop', function (): void {
    $start = microtime(true);

    $responses = Client::concurrently(...array_fill(0, 4, fn () => $this->client->request(HttpMethod::Get, '/', ['delay' => 300])));

    expect(microtime(true) - $start)->toBeLessThan(0.9)
        ->and($responses)->toHaveCount(4)
        ->and(count(array_unique(array_map(fn ($r) => $r['connection'], $responses))))->toBe(4);
});

it('keeps the bulk window overlapping on the same pool', function (): void {
    $start = microtime(true);
    $window = $this->client->bulkWindow(4);

    foreach (range(1, 8) as $i) {
        $window->send(['index' => 'delay-200', 'body' => [['index' => []], ['i' => $i]]]);
    }

    $responses = $window->flush();

    // Sequential would take 1.6 s; two waves of four take about 0.4 s.
    expect(microtime(true) - $start)->toBeLessThan(1.0)
        ->and($responses)->toHaveCount(8)
        ->and($responses[0]['path'])->toBe('/delay-200/_bulk')
        ->and($responses[0]['body_length'])->toBe(strlen(Ndjson::encode([['index' => []], ['i' => 1]])));
});

it('streams a file-backed NDJSON body and a response sink', function (): void {
    $source = tempnam(sys_get_temp_dir(), 'bulk');
    $sink = tempnam(sys_get_temp_dir(), 'sink');
    file_put_contents($source, str_repeat("{\"index\":{}}\n{\"a\":1}\n", 5000));

    $response = $this->client->request(HttpMethod::Post, '/_bulk', [], Ndjson::fromFile($source), $sink);

    expect($response->sink)->toBe($sink)
        ->and(json_decode((string) file_get_contents($sink), true)['body_length'])->toBe(filesize($source))
        ->and($response['body_length'])->toBe(filesize($source));

    unlink($source);
    unlink($sink);
});

it('marks an unreachable node dead but keeps trying it instead of blacking out', function (): void {
    $client = Client::builder()->hosts(['http://127.0.0.1:1'])->retries(2)->connectTimeout(1.0)->build();

    expect(fn () => $client->search())->toThrow(TransportException::class, 'GET /_search on http://127.0.0.1:1 failed')
        ->and(fn () => $client->search())->toThrow(TransportException::class, 'GET /_search on http://127.0.0.1:1 failed')
        ->and($client->transport->pool->nodes()[0]->alive)->toBeFalse();
});

it('reports a network failure as TransportException without retries', function (): void {
    $client = Client::builder()->hosts(['http://127.0.0.1:1'])->retries(0)->connectTimeout(1.0)->build();

    $client->search();
})->throws(TransportException::class, 'GET /_search on http://127.0.0.1:1 failed');

it('never resends a write that may have reached the server', function (): void {
    // Two nodes on the same fixture server; the delayed response outlasts the timeout.
    $client = Client::builder()
        ->hosts([$this->server->host(), $this->server->host()])
        ->retries(1)
        ->timeout(0.2)
        ->build();

    expect(fn () => $client->bulk(['index' => 'delay-1000', 'body' => [['index' => []], ['a' => 1]]]))
        ->toThrow(TransportException::class, 'POST /delay-1000/_bulk');

    $dead = array_filter($client->transport->pool->nodes(), fn ($node) => ! $node->alive);

    expect($dead)->toHaveCount(1);
});

it('resends a read-only POST search after a timeout without marking nodes dead', function (): void {
    $client = Client::builder()
        ->hosts([$this->server->host(), $this->server->host()])
        ->retries(1)
        ->timeout(0.2)
        ->build();

    expect(fn () => $client->search(['index' => 'delay-1000', 'body' => ['size' => 1]]))->toThrow(TransportException::class);

    $dead = array_filter($client->transport->pool->nodes(), fn ($node) => ! $node->alive);

    expect($dead)->toHaveCount(0);
});

it('retries a write when the connection never opened', function (): void {
    $client = Client::builder()->hosts(['http://127.0.0.1:1', $this->server->host()])->retries(1)->connectTimeout(1.0)->build();

    $results = array_map(fn () => $client->bulk(['index' => 'docs', 'body' => [['index' => []], ['a' => 1]]]), range(1, 2));

    expect($results[0]['path'])->toBe('/docs/_bulk')
        ->and($results[1]['path'])->toBe('/docs/_bulk');
});

it('decodes a 50 MB response without holding the raw body next to the array', function (): void {
    // The body plus its decoded copy need room above PHP's default 128 MB limit.
    $limit = ini_get('memory_limit');
    ini_set('memory_limit', '512M');

    // Warm up the connection and autoloading so the measurement only covers the body.
    $this->client->request(HttpMethod::Get, '/');
    gc_collect_cycles();

    $before = memory_get_usage();
    memory_reset_peak_usage();

    $response = $this->client->request(HttpMethod::Get, '/', ['bytes' => 50_000_000]);
    $hits = $response['hits']['hits'];
    $count = count($hits);

    $peak = memory_get_peak_usage() - $before;

    unset($response, $hits);
    ini_set('memory_limit', (string) $limit);

    expect($count)->toBe(50)
        ->and($peak)->toBeLessThan((int) (2.2 * 50_000_000));
});
