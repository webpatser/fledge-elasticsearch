<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

use Fledge\Async\Http\Client\ApplicationInterceptor;
use Fledge\Async\Http\Client\Connection\Connection;
use Fledge\Async\Http\Client\Connection\Stream;
use Fledge\Async\Http\Client\EventListener;
use Fledge\Async\Http\Client\NetworkInterceptor;
use Fledge\Async\Http\Client\Request;
use Fledge\Async\Http\Client\Response;

/**
 * Records whether a request started going out on the wire.
 *
 * Until the request headers are written, a failure (connect, TLS, waiting
 * for a pooled socket) left the server untouched and any request may be
 * resent. Request::isUnprocessed() cannot tell after the fact: a failed
 * request is in the Failed phase either way.
 *
 * @internal
 */
final class SendTracker implements EventListener
{
    public private(set) bool $sent = false;

    public function requestHeaderStart(Request $request, Stream $stream): void
    {
        $this->sent = true;
    }

    public function requestStart(Request $request): void {}

    public function requestFailed(Request $request, \Throwable $exception): void {}

    public function requestEnd(Request $request, Response $response): void {}

    public function requestRejected(Request $request): void {}

    public function applicationInterceptorStart(Request $request, ApplicationInterceptor $interceptor): void {}

    public function applicationInterceptorEnd(Request $request, ApplicationInterceptor $interceptor, Response $response): void {}

    public function networkInterceptorStart(Request $request, NetworkInterceptor $interceptor): void {}

    public function networkInterceptorEnd(Request $request, NetworkInterceptor $interceptor, Response $response): void {}

    public function connectionAcquired(Request $request, Connection $connection, int $streamCount): void {}

    public function push(Request $request): void {}

    public function requestHeaderEnd(Request $request, Stream $stream): void {}

    public function requestBodyStart(Request $request, Stream $stream): void {}

    public function requestBodyProgress(Request $request, Stream $stream): void {}

    public function requestBodyEnd(Request $request, Stream $stream): void {}

    public function responseHeaderStart(Request $request, Stream $stream): void {}

    public function responseHeaderEnd(Request $request, Stream $stream, Response $response): void {}

    public function responseBodyStart(Request $request, Stream $stream, Response $response): void {}

    public function responseBodyProgress(Request $request, Stream $stream, Response $response): void {}

    public function responseBodyEnd(Request $request, Stream $stream, Response $response): void {}
}
