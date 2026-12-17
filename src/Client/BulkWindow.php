<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Closure;
use Fledge\Async\Future;
use Psr\Log\LoggerInterface;

/**
 * Keeps a bounded number of `_bulk` requests in flight.
 *
 * send() starts a bulk request in its own fiber and returns at once while
 * fewer than $size requests are open; at the limit it first waits for the
 * earliest one to complete. flush() waits for the rest. Responses arrive in
 * completion order and carry their send sequence: passed to $onResponse when
 * given, otherwise kept and returned by flush() in send order.
 *
 * A failed bulk request rethrows from the send() or flush() that collects
 * it; the other requests stay in flight and a later flush() collects them.
 * A 200 response with `errors: true` is a normal response: check
 * `$response['errors']`.
 *
 * A window dropped without flush() waits for its open requests when it is
 * destroyed. Their failures are logged as warnings on $logger when there is
 * one, else dropped, and never surface as unhandled future errors.
 */
final class BulkWindow
{
    /** @var array<int, Future<Response>> */
    private array $inFlight = [];

    /** @var array<int, Response> */
    private array $responses = [];

    public private(set) int $sent = 0;

    /**
     * @param  (Closure(Response, int): void)|null  $onResponse
     */
    public function __construct(
        private readonly Client $client,
        public readonly int $size,
        private readonly ?Closure $onResponse = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        if ($size < 1) {
            throw new \InvalidArgumentException('A bulk window needs room for at least one request');
        }
    }

    /**
     * Requests started and not yet collected.
     */
    public int $pending {
        get => count($this->inFlight);
    }

    /**
     * Start a bulk request with elasticsearch-php bulk params, waiting for a
     * free slot first when the window is full.
     *
     * @param  array<string, mixed>  $params
     */
    public function send(array $params): void
    {
        while (count($this->inFlight) >= $this->size) {
            $this->collectNext();
        }

        $future = $this->client->bulkAsync($params);
        // Failures still surface from send() or flush(); this only keeps an
        // abandoned window from raising unhandled future errors.
        $future->ignore();

        $this->inFlight[$this->sent++] = $future;
    }

    public function __destruct()
    {
        foreach ($this->inFlight as $sequence => $future) {
            try {
                $future->await();
            } catch (\Throwable $e) {
                $this->logger?->warning("Bulk request {$sequence} of an abandoned bulk window failed: {$e->getMessage()}", ['exception' => $e]);
            }
        }

        $this->inFlight = [];
    }

    /**
     * Wait for every open request. Returns the kept responses keyed by send
     * sequence (empty when an $onResponse callback takes them).
     *
     * @return array<int, Response>
     */
    public function flush(): array
    {
        while ($this->inFlight !== []) {
            $this->collectNext();
        }

        $responses = $this->responses;
        ksort($responses);
        $this->responses = [];

        return $responses;
    }

    private function collectNext(): void
    {
        foreach (Future::iterate($this->inFlight) as $sequence => $future) {
            unset($this->inFlight[$sequence]);

            $response = $future->await();

            if ($this->onResponse !== null) {
                ($this->onResponse)($response, $sequence);
            } else {
                $this->responses[$sequence] = $response;
            }

            return;
        }
    }
}
