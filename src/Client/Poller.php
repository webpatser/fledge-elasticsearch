<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Closure;
use Fledge\Elasticsearch\Client\Exceptions\WaitTimeoutException;

use function Fledge\Async\delay;

/**
 * The one polling loop behind every `wait()` (async search, async ES|QL, tasks).
 *
 * @internal
 */
final class Poller
{
    /**
     * Run $poll until $done says so. The deadline is checked before each poll
     * and counts from the call: once it passed, a still unfinished job throws.
     *
     * @param  Closure(): bool  $done
     * @param  Closure(): mixed  $poll  one status request
     * @param  bool  $sleep  sleep $pollInterval between polls (fiber friendly); false when each poll long-polls on the server
     *
     * @throws \InvalidArgumentException when $pollInterval is not positive
     * @throws WaitTimeoutException when $timeout seconds pass first
     */
    public static function until(Closure $done, Closure $poll, float $pollInterval, ?float $timeout, string $subject, bool $sleep = true): void
    {
        if ($pollInterval <= 0.0) {
            throw new \InvalidArgumentException('The poll interval must be greater than zero.');
        }

        $deadline = $timeout === null ? null : hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (! $done()) {
            if ($deadline !== null && hrtime(true) >= $deadline) {
                throw new WaitTimeoutException(sprintf('%s did not finish within %s seconds.', $subject, $timeout));
            }

            if ($sleep) {
                delay($pollInterval);
            }

            $poll();
        }
    }

    /**
     * The `wait_for_completion_timeout` value that makes one poll block for about $pollInterval on the server.
     */
    public static function longPoll(float $pollInterval): string
    {
        return max(1, (int) round($pollInterval * 1000)).'ms';
    }
}
