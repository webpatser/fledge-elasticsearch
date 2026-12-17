<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

use Closure;
use Fledge\Elasticsearch\Client\Exceptions\NoNodeAvailableException;

/**
 * A node pool that revives its hosts, but never makes a request wait for a dead one.
 *
 * Nodes are handed out round-robin. A dead node is skipped until its
 * `resurrectAfter` window (seconds, counted from the moment it was marked
 * dead) has passed; then it is tried again, and a failed attempt marks it
 * dead anew. When every node is dead and none is past its window the pool
 * still hands out the one whose window ends soonest (it stays marked dead),
 * as elastic-transport does, so a single-node setup never blacks out: a
 * request that succeeds on it simply runs, a failed one marks it dead again.
 *
 * Ported from fledge-fiber's Search\ResurrectingNodePool, without
 * elastic-transport.
 */
final class NodePool
{
    public const float DEFAULT_RESURRECT_AFTER = 5.0;

    /** @var list<Node> */
    private array $nodes = [];

    private int $cursor = 0;

    private readonly Closure $clock;

    /**
     * @param  list<Node|string>  $hosts
     * @param  float  $resurrectAfter  Seconds a dead node is skipped before it is tried again.
     * @param  (Closure(): float)|null  $clock  Current time in seconds; defaults to microtime(true).
     * @param  bool  $shuffle  Start the rotation in random order, spreading processes over the hosts.
     */
    public function __construct(
        array $hosts,
        public readonly float $resurrectAfter = self::DEFAULT_RESURRECT_AFTER,
        ?Closure $clock = null,
        bool $shuffle = true,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);

        foreach ($hosts as $host) {
            $this->nodes[] = $host instanceof Node ? $host : Node::fromHost($host);
        }

        if ($shuffle) {
            shuffle($this->nodes);
        }
    }

    /**
     * @return list<Node>
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    public function count(): int
    {
        return count($this->nodes);
    }

    /**
     * @throws NoNodeAvailableException when no host is configured
     */
    public function nextNode(): Node
    {
        $count = count($this->nodes);

        if ($count === 0) {
            throw new NoNodeAvailableException('No Elasticsearch hosts are configured.');
        }

        $now = ($this->clock)();

        for ($i = 0; $i < $count; $i++) {
            $node = $this->nodes[$this->cursor];
            $this->cursor = ($this->cursor + 1) % $count;

            if ($node->alive) {
                return $node;
            }

            if ($now - ($node->deadAt ?? $now) >= $this->resurrectAfter) {
                // Eligible again. A failed attempt marks it dead anew.
                $node->markAlive();

                return $node;
            }
        }

        // Every node is dead and inside its window: try the one due soonest.
        $soonest = $this->nodes[0];

        foreach ($this->nodes as $node) {
            if (($node->deadAt ?? $now) < ($soonest->deadAt ?? $now)) {
                $soonest = $node;
            }
        }

        return $soonest;
    }

    public function markDead(Node $node): void
    {
        $node->markDead(($this->clock)());
    }

    public function markAlive(Node $node): void
    {
        $node->markAlive();
    }
}
