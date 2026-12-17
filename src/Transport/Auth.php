<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Transport;

/**
 * Credentials for every request: none, HTTP basic, or an Elasticsearch API key.
 * Also decodes Elastic Cloud ids into the deployment's Elasticsearch URL.
 */
final readonly class Auth
{
    private function __construct(public ?string $header) {}

    public static function none(): self
    {
        return new self(null);
    }

    public static function basic(string $username, string $password): self
    {
        return new self('Basic '.base64_encode("{$username}:{$password}"));
    }

    /**
     * An API key: the encoded key as Kibana shows it, or the raw key plus its id
     * (elasticsearch-php's setApiKey($key, $id)).
     */
    public static function apiKey(string $apiKey, ?string $id = null): self
    {
        return new self('ApiKey '.($id === null || $id === '' ? $apiKey : base64_encode("{$id}:{$apiKey}")));
    }

    /**
     * The Elasticsearch URL encoded in an Elastic Cloud id
     * (`name:base64(domain[:port]$es_uuid$kibana_uuid)`).
     *
     * @throws \InvalidArgumentException for a malformed cloud id
     */
    public static function cloudHost(string $cloudId): string
    {
        $encoded = str_contains($cloudId, ':') ? substr($cloudId, strpos($cloudId, ':') + 1) : $cloudId;
        $decoded = base64_decode($encoded, true);
        $parts = $decoded === false ? [] : explode('$', $decoded);

        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            throw new \InvalidArgumentException('Invalid Elastic Cloud id');
        }

        [$domain, $port] = str_contains($parts[0], ':') ? explode(':', $parts[0], 2) : [$parts[0], '443'];

        return "https://{$parts[1]}.{$domain}:{$port}";
    }
}
