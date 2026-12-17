<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Tests\Support;

use Closure;
use Fledge\Elasticsearch\Client\Response;
use Fledge\Elasticsearch\Transport\Request;
use Fledge\Elasticsearch\Transport\Transport;

use function Fledge\Async\delay;

/**
 * Minimal test transport: records every request and answers from a queue of
 * responses (or closures), defaulting to `{}` with 200. Not the FakeTransport.
 */
final class StubTransport implements Transport
{
    /** @var list<Request> */
    public array $requests = [];

    /** @var list<Response|Closure(Request): Response> */
    private array $queue = [];

    /**
     * @param  float  $latency  Seconds each send() parks its fiber, to observe overlap.
     */
    public function __construct(public float $latency = 0.0) {}

    public function push(Response|Closure ...$responses): self
    {
        array_push($this->queue, ...$responses);

        return $this;
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;

        if ($this->latency > 0) {
            delay($this->latency);
        }

        $next = array_shift($this->queue) ?? Response::json([]);

        return $next instanceof Closure ? $next($request) : $next;
    }

    public function last(): Request
    {
        return $this->requests[array_key_last($this->requests)];
    }
}
