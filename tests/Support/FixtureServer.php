<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Tests\Support;

/**
 * Runs tests/Fixtures/keep-alive-http-server.php in a child process.
 */
final class FixtureServer
{
    /** @var resource */
    private $process;

    public readonly int $port;

    public function __construct()
    {
        $process = proc_open([PHP_BINARY, __DIR__.'/../Fixtures/keep-alive-http-server.php'], [1 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            throw new \RuntimeException('Cannot start the fixture server');
        }

        $this->process = $process;
        $this->port = (int) trim((string) fgets($pipes[1]));
    }

    public function host(): string
    {
        return "http://127.0.0.1:{$this->port}";
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
