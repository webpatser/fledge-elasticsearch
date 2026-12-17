<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Fledge\Elasticsearch\Client\Exceptions\TaskFailedException;
use Fledge\Elasticsearch\Client\Exceptions\WaitTimeoutException;

/**
 * A running Elasticsearch task (for example a reindex): `->wait()` polls the
 * tasks API until it completed, `->cancel()` cancels it.
 */
final readonly class PendingTask
{
    /**
     * @param  string  $id  The task id, `node:number`.
     */
    public function __construct(private Client $client, public string $id) {}

    /**
     * The current task document (`GET /_tasks/{id}`).
     */
    public function status(): Response
    {
        return $this->client->tasks()->get(['task_id' => $this->id]);
    }

    /**
     * Cancel the task.
     */
    public function cancel(): Response
    {
        return $this->client->tasks()->cancel(['task_id' => $this->id]);
    }

    /**
     * Poll until the task completed and return that task response.
     *
     * @param  float  $pollInterval  Seconds between polls (fiber friendly sleep).
     * @param  float|null  $timeout  Seconds to wait at most; null waits for ever.
     *
     * @throws WaitTimeoutException when the task is still running after $timeout seconds
     * @throws TaskFailedException when the task ended with an error or with failures
     */
    public function wait(float $pollInterval = 1.0, ?float $timeout = null): Response
    {
        $task = $this->status();

        Poller::until(
            static function () use (&$task): bool {
                return (bool) ($task['completed'] ?? false);
            },
            function () use (&$task): void {
                $task = $this->status();
            },
            $pollInterval,
            $timeout,
            sprintf('Task %s', $this->id),
        );

        return $this->assertSucceeded($task);
    }

    private function assertSucceeded(Response $task): Response
    {
        $error = $task['error'] ?? null;

        if ($error !== null && $error !== []) {
            throw new TaskFailedException(sprintf('Task %s failed: %s', $this->id, json_encode($error, Client::JSON_FLAGS)));
        }

        if ($task['response']['canceled'] ?? $task['task']['cancelled'] ?? false) {
            throw new TaskFailedException(sprintf('Task %s was cancelled.', $this->id));
        }

        $failures = $task['response']['failures'] ?? [];

        if (is_array($failures) && $failures !== []) {
            throw new TaskFailedException(sprintf('Task %s finished with %d failure(s): %s', $this->id, count($failures), json_encode($failures, Client::JSON_FLAGS)));
        }

        return $task;
    }
}
