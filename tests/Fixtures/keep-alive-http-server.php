<?php

declare(strict_types=1);

/**
 * A minimal HTTP/1.1 server with keep-alive and per-request delays for tests.
 *
 * Copied from scrpr.nl's tests/Fixtures/keep-alive-http-server.php and
 * extended: a `delay` query parameter or a `/delay-<ms>` path segment (an
 * index name, for endpoints without a free query parameter) holds that
 * response back without blocking other connections, and chunked request
 * bodies are read. A `bytes` query parameter pads the answer to about that
 * many bytes, for memory tests on large responses.
 *
 * Prints the port it listens on (127.0.0.1, chosen by the OS) as its first
 * line, then answers every request with 200 and a JSON body naming the
 * request method, path, body length and the id of the TCP connection,
 * without ever closing a connection itself. Unlike `php -S`, which sends
 * Connection: close, this lets a client keep idle connections open. Stops
 * after 60 seconds.
 */
$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

if ($server === false) {
    fwrite(STDERR, "Cannot listen: {$errorMessage}\n");

    exit(1);
}

$name = (string) stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1)."\n";

$clients = [];
$buffers = [];
$pending = [];
$deadline = time() + 60;

/**
 * Split one complete request off the front of the buffer, or return null.
 *
 * @return array{string, string, string}|null [head, body, rest]
 */
$parse = static function (string $buffer): ?array {
    $end = strpos($buffer, "\r\n\r\n");

    if ($end === false) {
        return null;
    }

    $head = substr($buffer, 0, $end);
    $rest = substr($buffer, $end + 4);

    if (preg_match('/^transfer-encoding:\s*chunked/im', $head) === 1) {
        $body = '';
        $offset = 0;

        while (true) {
            $lineEnd = strpos($rest, "\r\n", $offset);

            if ($lineEnd === false) {
                return null;
            }

            $size = hexdec(trim(substr($rest, $offset, $lineEnd - $offset)));

            if (strlen($rest) < $lineEnd + 2 + $size + 2) {
                return null;
            }

            if ($size === 0) {
                return [$head, $body, substr($rest, $lineEnd + 4)];
            }

            $body .= substr($rest, $lineEnd + 2, (int) $size);
            $offset = $lineEnd + 2 + (int) $size + 2;
        }
    }

    $length = preg_match('/^content-length:\s*(\d+)/im', $head, $matches) === 1 ? (int) $matches[1] : 0;

    if (strlen($rest) < $length) {
        return null;
    }

    return [$head, substr($rest, 0, $length), substr($rest, $length)];
};

while (time() < $deadline) {
    $read = [$server, ...array_values($clients)];
    $write = null;
    $except = null;

    if (stream_select($read, $write, $except, 0, 5000) === false) {
        break;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = stream_socket_accept($server, 0);

            if ($client !== false) {
                $clients[(int) $client] = $client;
                $buffers[(int) $client] = '';
            }

            continue;
        }

        $id = (int) $stream;
        $chunk = fread($stream, 65536);

        if ($chunk === '' || $chunk === false) {
            if (feof($stream)) {
                fclose($stream);
                unset($clients[$id], $buffers[$id]);
            }

            continue;
        }

        $buffers[$id] .= $chunk;

        while (($request = $parse($buffers[$id])) !== null) {
            [$head, $body, $buffers[$id]] = $request;
            [$method, $target] = explode(' ', strtok($head, "\r\n")) + [1 => '/'];
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
            $delay = match (true) {
                is_numeric($query['delay'] ?? null) => (int) $query['delay'],
                preg_match('#/delay-(\d+)(/|$)#', (string) parse_url($target, PHP_URL_PATH), $match) === 1 => (int) $match[1],
                default => 0,
            };

            $answer = [
                'method' => $method,
                'path' => parse_url($target, PHP_URL_PATH),
                'body_length' => strlen($body),
                'connection' => $id,
            ];

            // `bytes=<n>`: pad the answer with search hits of 1 MB strings to about n bytes.
            if (is_numeric($query['bytes'] ?? null)) {
                $answer['hits']['hits'] = array_fill(0, max(1, intdiv((int) $query['bytes'], 1_000_000)), ['_source' => ['blob' => str_repeat('x', 999_970)]]);
            }

            $payload = (string) json_encode($answer);

            $pending[] = [
                'due' => microtime(true) + $delay / 1000,
                'id' => $id,
                'response' => "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($payload)."\r\n\r\n".$payload,
            ];
        }
    }

    $now = microtime(true);

    foreach ($pending as $key => $item) {
        if ($item['due'] <= $now) {
            if (isset($clients[$item['id']])) {
                fwrite($clients[$item['id']], $item['response']);
            }

            unset($pending[$key]);
        }
    }
}
