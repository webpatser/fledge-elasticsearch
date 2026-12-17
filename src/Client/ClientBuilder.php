<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Client;

use Fledge\Elasticsearch\Transport\Auth;
use Fledge\Elasticsearch\Transport\HttpTransport;
use Fledge\Elasticsearch\Transport\NodePool;
use Fledge\Elasticsearch\Transport\Transport;

/**
 * Fluent setup for a Client on the HTTP transport, or from a pdphilip-shaped
 * connection config via fromConfig().
 */
final class ClientBuilder
{
    /** @var list<string> */
    private array $hosts = [];

    private ?Auth $auth = null;

    private bool|string $sslVerification = true;

    /** @var array{0: string, 1?: string|null}|null */
    private ?array $sslCert = null;

    /** @var array{0: string, 1?: string|null}|null */
    private ?array $sslKey = null;

    private int $retries = 3;

    private float $timeout = 0.0;

    private float $connectTimeout = 10.0;

    private int $connectionsPerHost = 8;

    private float $resurrectAfter = NodePool::DEFAULT_RESURRECT_AFTER;

    private ?Transport $transport = null;

    /**
     * Read a pdphilip/elasticsearch connection config:
     * `auth_type` (http or cloud), `hosts`, `cloud_id`, `username`, `password`,
     * `api_key`, `api_id`, `ssl_cert` (CA bundle), `ssl.cert`, `ssl.cert_password`,
     * `ssl.key`, `ssl.key_password`, and `options.ssl_verification`, `options.retries`.
     * Added here: `options.timeout`, `options.connect_timeout`,
     * `options.connections_per_host` and `options.resurrect_after`. Keys that
     * belong to the Laravel connection (`index_prefix`, `options.default_limit`,
     * ...) are ignored.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws \InvalidArgumentException for an invalid auth_type, or a missing cloud_id or hosts
     */
    public static function fromConfig(array $config): self
    {
        $builder = new self;
        $authType = strtolower((string) ($config['auth_type'] ?? 'http'));
        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        $ssl = is_array($config['ssl'] ?? null) ? $config['ssl'] : [];

        match ($authType) {
            'cloud' => empty($config['cloud_id'])
                ? throw new \InvalidArgumentException('auth_type of `cloud` requires `cloud_id` to be set')
                : $builder->cloudId((string) $config['cloud_id']),
            'http' => empty($config['hosts'])
                ? throw new \InvalidArgumentException('auth_type of `http` requires `hosts` to be set')
                : $builder->hosts(self::hostList($config['hosts'])),
            default => throw new \InvalidArgumentException('Invalid [auth_type] in database config. Must be: http or cloud'),
        };

        if (! empty($config['username']) && ! empty($config['password'])) {
            $builder->basicAuth((string) $config['username'], (string) $config['password']);
        }

        if (! empty($config['api_key'])) {
            $builder->apiKey((string) $config['api_key'], empty($config['api_id']) ? null : (string) $config['api_id']);
        }

        if (! empty($config['ssl_cert'])) {
            $builder->sslVerification((string) $config['ssl_cert']);
        }

        if (isset($options['ssl_verification']) && ! $options['ssl_verification']) {
            $builder->sslVerification(false);
        }

        if (! empty($ssl['cert'])) {
            $builder->sslCert((string) $ssl['cert'], empty($ssl['cert_password']) ? null : (string) $ssl['cert_password']);
        }

        if (! empty($ssl['key'])) {
            $builder->sslKey((string) $ssl['key'], empty($ssl['key_password']) ? null : (string) $ssl['key_password']);
        }

        $retries = $options['retries'] ?? $options['retires'] ?? null;

        if (is_numeric($retries)) {
            $builder->retries((int) $retries);
        }

        if (is_numeric($options['timeout'] ?? null)) {
            $builder->timeout((float) $options['timeout']);
        }

        if (is_numeric($options['connect_timeout'] ?? null)) {
            $builder->connectTimeout((float) $options['connect_timeout']);
        }

        if (is_numeric($options['connections_per_host'] ?? null)) {
            $builder->connectionsPerHost((int) $options['connections_per_host']);
        }

        if (is_numeric($options['resurrect_after'] ?? null)) {
            $builder->resurrectAfter((float) $options['resurrect_after']);
        }

        return $builder;
    }

    /**
     * @param  list<string>  $hosts  URLs or `host[:port]` entries.
     */
    public function hosts(array $hosts): self
    {
        $this->hosts = $hosts;

        return $this;
    }

    public function cloudId(string $cloudId): self
    {
        $this->hosts = [Auth::cloudHost($cloudId)];

        return $this;
    }

    public function basicAuth(string $username, string $password): self
    {
        $this->auth = Auth::basic($username, $password);

        return $this;
    }

    public function apiKey(string $apiKey, ?string $id = null): self
    {
        $this->auth = Auth::apiKey($apiKey, $id);

        return $this;
    }

    /**
     * @param  bool|string  $verification  False to skip verification, or a CA bundle file or directory.
     */
    public function sslVerification(bool|string $verification): self
    {
        $this->sslVerification = $verification;

        return $this;
    }

    public function sslCert(string $path, ?string $passphrase = null): self
    {
        $this->sslCert = [$path, $passphrase];

        return $this;
    }

    public function sslKey(string $path, ?string $passphrase = null): self
    {
        $this->sslKey = [$path, $passphrase];

        return $this;
    }

    /**
     * Retries on another node after a network failure (not after an HTTP error status).
     */
    public function retries(int $retries): self
    {
        $this->retries = max(0, $retries);

        return $this;
    }

    public function timeout(float $seconds): self
    {
        $this->timeout = max(0.0, $seconds);

        return $this;
    }

    public function connectTimeout(float $seconds): self
    {
        $this->connectTimeout = $seconds;

        return $this;
    }

    public function connectionsPerHost(int $connections): self
    {
        $this->connectionsPerHost = $connections;

        return $this;
    }

    public function resurrectAfter(float $seconds): self
    {
        $this->resurrectAfter = $seconds;

        return $this;
    }

    /**
     * Use this transport instead of building the HTTP transport (fakes, stubs).
     */
    public function transport(Transport $transport): self
    {
        $this->transport = $transport;

        return $this;
    }

    public function build(): Client
    {
        return new Client($this->transport ?? new HttpTransport(
            new NodePool($this->hosts, $this->resurrectAfter),
            $this->auth,
            $this->retries,
            $this->timeout,
            $this->connectTimeout,
            $this->connectionsPerHost,
            $this->sslVerification,
            $this->sslCert,
            $this->sslKey,
        ));
    }

    /**
     * @return list<string>
     */
    private static function hostList(mixed $hosts): array
    {
        $hosts = is_string($hosts) ? explode(',', $hosts) : (array) $hosts;

        return array_values(array_filter(array_map(static fn (mixed $host): string => trim((string) $host), $hosts), static fn (string $host): bool => $host !== ''));
    }
}
