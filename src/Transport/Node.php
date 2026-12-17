<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

use Uri\Rfc3986\Uri;

/**
 * One Elasticsearch host: scheme, host, port and an optional path prefix,
 * parsed with PHP's native RFC 3986 parser. Credentials in the host URL
 * (`https://user:pass@host`) are kept apart and used for basic auth.
 *
 * A node is dead from markDead() until markAlive(); deadAt holds the pool
 * clock time it died at.
 */
final class Node
{
    public private(set) ?float $deadAt = null;

    public bool $alive {
        get => $this->deadAt === null;
    }

    public function __construct(
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly string $basePath = '',
        public readonly ?string $username = null,
        public readonly ?string $password = null,
    ) {}

    /**
     * Parse a host entry: a full URL, or `host[:port]` with http assumed.
     * A missing port defaults to 9200 for http and 443 for https.
     *
     * @throws \InvalidArgumentException for an unparsable host or a scheme other than http(s)
     */
    public static function fromHost(string $host): self
    {
        $host = trim($host);
        $uri = Uri::parse(str_contains($host, '://') ? $host : 'http://'.$host);
        $name = $uri?->getHost();

        if ($uri === null || $name === null || $name === '') {
            throw new \InvalidArgumentException("Invalid Elasticsearch host '{$host}'");
        }

        $scheme = strtolower($uri->getScheme() ?? 'http');

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new \InvalidArgumentException("Unsupported scheme '{$scheme}' in Elasticsearch host '{$host}', use http or https");
        }

        $username = $uri->getUsername();
        $password = $uri->getPassword();

        return new self(
            $scheme,
            $name,
            $uri->getPort() ?? ($scheme === 'https' ? 443 : 9200),
            rtrim($uri->getPath(), '/'),
            $username === null || $username === '' ? null : rawurldecode($username),
            $password === null ? null : rawurldecode($password),
        );
    }

    /**
     * Scheme, host and port, without credentials or path.
     */
    public function origin(): string
    {
        $host = str_contains($this->host, ':') && ! str_starts_with($this->host, '[') ? "[{$this->host}]" : $this->host;

        return "{$this->scheme}://{$host}:{$this->port}";
    }

    /**
     * The absolute URL for a request target (path plus query string).
     */
    public function url(string $target): string
    {
        return $this->origin().$this->basePath.$target;
    }

    public function markDead(float $at): void
    {
        $this->deadAt = $at;
    }

    public function markAlive(): void
    {
        $this->deadAt = null;
    }
}
