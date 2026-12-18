<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

use Fledge\Elasticsearch\Client\HttpMethod;

/**
 * A request as the Client hands it to a Transport: method, path, query
 * parameters already converted to strings, an encoded body and headers.
 *
 * `readOnly` marks a POST that only reads (search, msearch, count, mget, ...),
 * so a transport may resend it after it possibly reached the server. Left
 * null it is derived from the path's endpoint (READ_ONLY_ENDPOINTS).
 *
 * `timeout` is a client-side option, never sent to Elasticsearch: the
 * transport's whole-request limit for this one request.
 */
final readonly class Request
{
    /**
     * Final path segments of POST endpoints that only read.
     */
    public const array READ_ONLY_ENDPOINTS = [
        '_search', '_msearch', '_count', '_mget', '_field_caps', '_explain', '_validate/query',
        '_search/template', '_msearch/template', '_search/scroll', '_termvectors', '_mtermvectors',
        '_rank_eval', '_terms_enum', '_knn_search',
    ];

    /**
     * Whether this request reads only, whatever its method.
     */
    public bool $readOnly;

    /**
     * @param  array<string, string>  $query
     * @param  array<non-empty-string, string>  $headers
     * @param  string|null  $sink  File to stream the response body into.
     * @param  bool|null  $readOnly  Explicit read-only marker; null derives it from the path.
     * @param  float|null  $timeout  Seconds for this request (0 for no limit), overriding the transport's
     *                               configured timeout up or down; null uses the configured one.
     */
    public function __construct(
        public HttpMethod $method,
        public string $path,
        public array $query = [],
        public string|Ndjson|null $body = null,
        public array $headers = [],
        public ?string $sink = null,
        ?bool $readOnly = null,
        public ?float $timeout = null,
    ) {
        if ($timeout !== null && (! is_finite($timeout) || $timeout < 0)) {
            throw new \InvalidArgumentException('A request timeout must be a finite number of seconds, 0 or more');
        }

        $this->readOnly = $readOnly ?? self::readsOnly($path);
    }

    /**
     * Whether resending is safe after the request may have reached the
     * server: GET, HEAD and DELETE are idempotent, POST and PUT only when
     * marked read-only (bulk, index, update and *_by_query are not).
     */
    public function idempotent(): bool
    {
        return match ($this->method) {
            HttpMethod::Get, HttpMethod::Head, HttpMethod::Delete => true,
            HttpMethod::Post, HttpMethod::Put => $this->readOnly,
        };
    }

    /**
     * Whether the request only reads: GET, HEAD, or a POST or PUT marked read-only.
     */
    public function reads(): bool
    {
        return $this->method === HttpMethod::Get || $this->method === HttpMethod::Head || $this->readOnly;
    }

    private static function readsOnly(string $path): bool
    {
        $path = '/'.trim($path, '/');

        return array_any(self::READ_ONLY_ENDPOINTS, static fn (string $endpoint): bool => str_ends_with($path, '/'.$endpoint));
    }

    /**
     * The path with its query string.
     */
    public function target(): string
    {
        return $this->query === [] ? $this->path : $this->path.'?'.http_build_query($this->query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The body as one string (a streamed NDJSON body is collected), or null without one.
     */
    public function bodyString(): ?string
    {
        return $this->body instanceof Ndjson ? $this->body->toString() : $this->body;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}
