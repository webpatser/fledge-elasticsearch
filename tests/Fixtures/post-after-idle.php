<?php

declare(strict_types=1);

/**
 * Child process of the POST-after-idle canary in tests/Unit/Transport/HttpTransportTest.php,
 * after overheid.io's tests/Fixtures/fledge-post-deadlock.php.
 *
 * Usage: php post-after-idle.php <base url of keep-alive-http-server.php>
 *
 * Sends a bulk (a POST) over a pool of one connection per host, waits past
 * fledge-fiber's 2 s keep-alive grace, sends a second bulk and then a search,
 * all with a 5 s client timeout, and prints one JSON line: {"error": message
 * or null, "seconds": duration of the second bulk, "connections": the fixture
 * server's connection id per request}. It runs in its own process so a
 * waiter left behind in the event loop dies with it instead of stalling the
 * test process.
 */

use Fledge\Elasticsearch\Client\Client;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$client = Client::fromConfig([
    'hosts' => [$argv[1] ?? ''],
    'options' => ['connections_per_host' => 1, 'timeout' => 5, 'retries' => 0],
]);
$bulk = ['index' => 'a', 'body' => [['index' => ['_id' => '1']], ['n' => 1]]];

$error = null;
$connections = [];
$started = microtime(true);
$seconds = null;

try {
    $connections[] = $client->bulk($bulk)['connection'];
    usleep(2_200_000);
    $started = microtime(true);
    $connections[] = $client->bulk($bulk)['connection'];
    $seconds = round(microtime(true) - $started, 2);
    $connections[] = $client->search(['index' => 'a'])['connection'];
} catch (Throwable $exception) {
    $error = $exception->getMessage();
    $seconds ??= round(microtime(true) - $started, 2);
}

echo json_encode(['error' => $error, 'seconds' => $seconds, 'connections' => $connections])."\n";
