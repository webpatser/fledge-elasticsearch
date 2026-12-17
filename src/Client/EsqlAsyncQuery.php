<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Fledge\Elasticsearch\Client\Exceptions\WaitTimeoutException;

/**
 * An async ES|QL query: the handle `Esql::async()` returns. `wait()` polls
 * until the query finished, on a fiber-friendly sleep, so other fibers keep
 * running meanwhile. A query that already finished at submit returns at once.
 */
final class EsqlAsyncQuery
{
    public private(set) ?string $id;

    public private(set) bool $isRunning;

    public function __construct(
        private readonly Client $client,
        private EsqlResult $result,
        private readonly bool $columnar = false,
    ) {
        $this->id = $result->id();
        $this->isRunning = $result->isRunning();
    }

    /**
     * Poll `GET /_query/async/{id}` until the query is done.
     *
     * @param  float  $pollInterval  seconds between polls
     * @param  float|null  $timeout  give up after this many seconds
     *
     * @throws WaitTimeoutException when the timeout passes first
     */
    public function wait(float $pollInterval = 0.5, ?float $timeout = null): EsqlResult
    {
        Poller::until(
            fn (): bool => ! $this->isRunning || $this->id === null,
            fn (): EsqlResult => $this->get(['wait_for_completion_timeout' => Poller::longPoll($pollInterval)]),
            $pollInterval,
            $timeout,
            sprintf('The ES|QL query %s', $this->id ?? ''),
            sleep: false,
        );

        return $this->result;
    }

    /**
     * Fetch the current status or result once.
     *
     * @param  array<string, mixed>  $options  `wait_for_completion_timeout`, `keep_alive`, ...
     */
    public function get(array $options = []): EsqlResult
    {
        return $this->update($this->client->esql()->getAsyncQuery($this->requireId(), $options));
    }

    /**
     * Stop the query and return the rows found so far.
     */
    public function stop(): EsqlResult
    {
        return $this->update($this->client->esql()->stopAsyncQuery($this->requireId()));
    }

    /**
     * Delete the query and its stored result.
     */
    public function delete(): Response
    {
        return $this->client->esql()->deleteAsyncQuery($this->requireId());
    }

    private function update(Response $response): EsqlResult
    {
        $this->result = new EsqlResult($response, $this->columnar);
        $this->isRunning = $this->result->isRunning();

        return $this->result;
    }

    private function requireId(): string
    {
        return $this->id ?? throw new \LogicException('The ES|QL query finished at submit and was not stored, so it has no id.');
    }
}
