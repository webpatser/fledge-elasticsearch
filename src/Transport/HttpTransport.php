<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

use Fledge\Async\CancelledException;
use Fledge\Async\Http\Client\BufferedContent;
use Fledge\Async\Http\Client\Connection\ConnectionLimitingPool;
use Fledge\Async\Http\Client\Connection\DefaultConnectionFactory;
use Fledge\Async\Http\Client\HttpClient;
use Fledge\Async\Http\Client\HttpClientBuilder;
use Fledge\Async\Http\Client\HttpException;
use Fledge\Async\Http\Client\Interceptor\FollowRedirects;
use Fledge\Async\Http\Client\Request as AsyncRequest;
use Fledge\Async\Http\Client\Response as AsyncResponse;
use Fledge\Async\Http\Client\StreamedContent;
use Fledge\Async\Http\Client\TimeoutException as HttpTimeoutException;
use Fledge\Async\Stream\Certificate;
use Fledge\Async\Stream\ClientTlsContext;
use Fledge\Async\Stream\ConnectContext;
use Fledge\Async\Stream\DnsSocketConnector;
use Fledge\Async\Stream\ReadableIterableStream;
use Fledge\Async\Stream\StreamException;
use Fledge\Async\TimeoutCancellation;
use Fledge\Elasticsearch\Client\Exceptions\NoNodeAvailableException;
use Fledge\Elasticsearch\Client\Exceptions\TransportException;
use Fledge\Elasticsearch\Client\Response;

/**
 * The transport on fledge-fiber's async HTTP client, without Guzzle or PSR-7.
 *
 * Every request parks only its own fiber while fledge-loop polls the socket,
 * so requests started from async() (searchAsync(), Client::concurrently(),
 * the bulk window) overlap on one loop. Connections are kept alive in a
 * ConnectionLimitingPool keyed by authority: at most $connectionsPerHost
 * sockets per node, further requests queue for a free one.
 *
 * Response bodies are read off the socket chunk by chunk: buffered into the
 * one string the Response decodes, or written straight to the request's sink
 * file (parking only this fiber when the app enabled php-fiberio). NDJSON bodies are sent as a
 * stream of chunks.
 *
 * A network failure (connect, TLS, reset, or a timeout of a write) marks the
 * node dead in the resurrecting NodePool and retries on the next node, up to
 * $retries times. A read (GET, HEAD or a read-only POST) that times out after
 * it was sent is retried without marking its node dead: a slow query is not a
 * dead node.
 * A request that is not idempotent (POST or PUT not marked read-only: bulk,
 * index, update, *_by_query) is retried only when it never left the client
 * (connect or TLS failure, still queued for a socket); once it may have
 * reached the server, the failure is thrown at once so a write never runs
 * twice. HTTP error statuses are returned as responses, never retried here.
 *
 * The configured $timeout bounds every request; a Request with its own
 * timeout (Client::withTimeout()) uses that instead, longer or shorter. It is
 * one deadline for the whole send, retries included: each attempt gets the
 * time left as transfer and inactivity timeout and as the cancellation of the
 * response read, and once the deadline passes the request fails without
 * further retries. An expired request closes its socket and frees the pool
 * slot rather than leaving it busy until the server answers; expiring while
 * still queued for a socket does not mark the node dead.
 */
final class HttpTransport implements Transport
{
    public const string USER_AGENT = 'fledge-elasticsearch';

    private ?HttpClient $client = null;

    /**
     * @param  float  $timeout  Seconds for the whole request, 0 for no limit; a Request's own timeout overrides it.
     * @param  float  $connectTimeout  Seconds for TCP connect and TLS handshake.
     * @param  int  $connectionsPerHost  Keep-alive sockets per node.
     * @param  bool|string  $sslVerification  True to verify, false to skip, or a CA bundle file or directory.
     * @param  array{0: string, 1?: string|null}|null  $sslCert  Client certificate path and passphrase.
     * @param  array{0: string, 1?: string|null}|null  $sslKey  Client key path and passphrase.
     */
    public function __construct(
        public readonly NodePool $pool,
        public readonly ?Auth $auth = null,
        public readonly int $retries = 0,
        public readonly float $timeout = 0.0,
        public readonly float $connectTimeout = 10.0,
        public readonly int $connectionsPerHost = 8,
        public readonly bool|string $sslVerification = true,
        public readonly ?array $sslCert = null,
        public readonly ?array $sslKey = null,
    ) {
        if ($connectionsPerHost < 1) {
            throw new \InvalidArgumentException('connectionsPerHost must be at least 1');
        }
    }

    public function send(Request $request): Response
    {
        $failure = null;
        $timeout = $this->timeoutFor($request);
        $deadline = $timeout > 0 ? self::now() + $timeout : null;

        for ($attempt = 0; $attempt <= $this->retries; $attempt++) {
            $remaining = $deadline === null ? 0.0 : $deadline - self::now();

            if ($deadline !== null && $remaining <= 0) {
                break;
            }

            try {
                $node = $this->pool->nextNode();
            } catch (NoNodeAvailableException $e) {
                throw $failure === null ? $e : new NoNodeAvailableException($e->getMessage(), 0, $failure);
            }

            $async = $this->toAsyncRequest($node, $request, $remaining);
            $tracker = new SendTracker;
            $async->addEventListener($tracker);

            try {
                return $this->attempt($async, $request, $remaining);
            } catch (HttpException|StreamException|CancelledException $e) {
                $expired = $deadline !== null && self::isTimeout($e) && self::now() >= $deadline;

                // Our own deadline while still queued for a socket says
                // nothing about the node, and a read that timed out after it
                // reached the node says the query was slow: keep both alive.
                if (! (($expired && ! $tracker->sent) || ($tracker->sent && $request->reads() && self::isTimeout($e)))) {
                    $this->pool->markDead($node);
                }

                $failure = new TransportException(
                    sprintf('%s %s on %s failed: %s', $request->method->value, $request->path, $node->origin(), $e->getMessage()),
                    0,
                    $e,
                );

                if ($expired || ($tracker->sent && ! $request->idempotent())) {
                    throw $failure;
                }
            }
        }

        throw $failure ?? new TransportException('The request was not attempted');
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    private static function isTimeout(\Throwable $e): bool
    {
        return $e instanceof CancelledException || $e instanceof HttpTimeoutException;
    }

    /**
     * The async HTTP client, built once per transport so every request shares
     * its keep-alive pool.
     */
    public function client(): HttpClient
    {
        return $this->client ??= new HttpClientBuilder()
            ->usingPool(ConnectionLimitingPool::byAuthority(
                $this->connectionsPerHost,
                new DefaultConnectionFactory(new DnsSocketConnector, new ConnectContext()->withTlsContext($this->tlsContext())),
            ))
            ->followRedirects(0)
            ->retry(0)
            ->skipDefaultUserAgent()
            ->build();
    }

    /**
     * @param  float  $timeout  Seconds left of the request's deadline, 0 for no limit.
     */
    private function attempt(AsyncRequest $async, Request $request, float $timeout): Response
    {
        $cancellation = $timeout > 0 ? new TimeoutCancellation($timeout) : null;

        $response = $this->client()->request($async, $cancellation);

        return $request->sink === null
            ? $this->buffered($response, $cancellation)
            : $this->sunk($response, $request->sink, $cancellation);
    }

    /**
     * The request's own timeout when it has one, else the configured one.
     */
    public function timeoutFor(Request $request): float
    {
        return $request->timeout ?? $this->timeout;
    }

    private function toAsyncRequest(Node $node, Request $request, float $timeout): AsyncRequest
    {
        $async = new AsyncRequest($node->url($request->target()), $request->method->value);
        $async->setAttribute(FollowRedirects::ATTRIBUTE, false);
        $async->setProtocolVersions(['1.1']);
        $async->setTcpConnectTimeout($this->connectTimeout);
        $async->setTlsHandshakeTimeout($this->connectTimeout);
        $async->setTransferTimeout($timeout);
        $async->setInactivityTimeout($timeout);
        $async->setBodySizeLimit(PHP_INT_MAX);
        $async->setHeader('User-Agent', self::USER_AGENT);

        $contentType = null;

        foreach ($request->headers as $name => $value) {
            if (strcasecmp($name, 'Content-Type') === 0) {
                $contentType = $value;

                continue;
            }

            $async->setHeader($name, $value);
        }

        $authorization = $this->auth->header ?? $this->nodeAuthorization($node);

        if ($authorization !== null && $request->header('Authorization') === null) {
            $async->setHeader('Authorization', $authorization);
        }

        match (true) {
            $request->body instanceof Ndjson => $async->setBody(StreamedContent::fromStream(
                new ReadableIterableStream($request->body->getIterator()),
                $request->body->length,
                $contentType,
            )),
            is_string($request->body) && $request->body !== '' => $async->setBody(BufferedContent::fromString($request->body, $contentType)),
            default => null,
        };

        return $async;
    }

    private function nodeAuthorization(Node $node): ?string
    {
        return $node->username === null ? null : Auth::basic($node->username, $node->password ?? '')->header;
    }

    private function buffered(AsyncResponse $response, ?TimeoutCancellation $cancellation): Response
    {
        // Append chunk by chunk instead of Payload::buffer(), which keeps every
        // chunk in a list and implodes them: that holds the body twice at the end.
        $body = '';
        $payload = $response->getBody();

        while (($chunk = $payload->read($cancellation)) !== null) {
            $body .= $chunk;
        }

        return new Response($response->getStatus(), $this->headers($response), $body, $response->getReason());
    }

    /**
     * Stream the body into a file chunk by chunk. When the app enabled
     * php-fiberio (FiberIo::active()) the writes park only this fiber;
     * otherwise they block.
     */
    private function sunk(AsyncResponse $response, string $sink, ?TimeoutCancellation $cancellation): Response
    {
        $handle = @fopen($sink, 'wb');

        if ($handle === false) {
            $response->getBody()->close();

            throw new \RuntimeException("Cannot open response sink '{$sink}' for writing");
        }

        try {
            $body = $response->getBody();

            while (($chunk = $body->read($cancellation)) !== null) {
                if (fwrite($handle, $chunk) === false) {
                    throw new \RuntimeException("Cannot write response sink '{$sink}'");
                }
            }
        } finally {
            fclose($handle);
        }

        return new Response($response->getStatus(), $this->headers($response), '', $response->getReason(), $sink);
    }

    /**
     * @return array<string, list<string>>
     */
    private function headers(AsyncResponse $response): array
    {
        $headers = [];

        foreach ($response->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = $values;
        }

        return $headers;
    }

    private function tlsContext(): ClientTlsContext
    {
        $tls = new ClientTlsContext('');

        if ($this->sslVerification === false) {
            $tls = $tls->withoutPeerVerification();
        } elseif (is_string($this->sslVerification)) {
            $tls = is_dir($this->sslVerification)
                ? $tls->withCaPath($this->sslVerification)
                : $tls->withCaFile($this->sslVerification);
        }

        if ($this->sslCert !== null) {
            $tls = $tls->withCertificate(new Certificate(
                $this->sslCert[0],
                $this->sslKey[0] ?? $this->sslCert[0],
                $this->sslKey[1] ?? $this->sslCert[1] ?? null,
            ));
        }

        return $tls;
    }
}
