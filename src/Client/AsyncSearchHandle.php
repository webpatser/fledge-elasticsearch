<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Fledge\Elasticsearch\Client\Exceptions\WaitTimeoutException;
use Fledge\Elasticsearch\Client\Namespaces\AsyncSearch;

/**
 * A submitted async search: `->wait()` polls until it is done and returns the final response.
 */
final class AsyncSearchHandle
{
    /**
     * The async search id; null when the search finished within the submit and was not kept.
     */
    public readonly ?string $id;

    public function __construct(private readonly AsyncSearch $search, private Response $response)
    {
        $id = $response['id'] ?? null;
        $this->id = is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Whether the last response seen said the search is still running.
     */
    public function isRunning(): bool
    {
        return (bool) ($this->response['is_running'] ?? false);
    }

    /**
     * The latest response seen (the submit response until wait() or refresh() polled).
     */
    public function response(): Response
    {
        return $this->response;
    }

    /**
     * Poll once and return the fresh response.
     *
     * @param  array<string, mixed>  $params  `wait_for_completion_timeout`, `keep_alive`, ...
     */
    public function refresh(array $params = []): Response
    {
        if ($this->id === null) {
            return $this->response;
        }

        return $this->response = $this->search->get($this->id, $params);
    }

    /**
     * Poll until the search is no longer running and return that response;
     * returns at once when the submit already finished.
     *
     * @param  float  $pollInterval  Seconds between polls (fiber friendly sleep).
     * @param  float|null  $timeout  Seconds to wait at most; null waits for ever.
     *
     * @throws WaitTimeoutException when the search is still running after $timeout seconds
     */
    public function wait(float $pollInterval = 0.5, ?float $timeout = null): Response
    {
        Poller::until(
            fn (): bool => ! $this->isRunning() || $this->id === null,
            fn (): Response => $this->refresh(['wait_for_completion_timeout' => Poller::longPoll($pollInterval)]),
            $pollInterval,
            $timeout,
            sprintf('Async search %s', $this->id ?? ''),
            sleep: false,
        );

        return $this->response;
    }

    /**
     * Cancel the search and delete its stored result.
     */
    public function cancel(): void
    {
        if ($this->id !== null) {
            $this->search->delete($this->id);
        }

        $this->response = Response::json(['is_running' => false, 'is_partial' => true]);
    }
}
