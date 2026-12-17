<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Laravel;

use Fledge\Elasticsearch\Client\Client;
use Fledge\Elasticsearch\Client\ClientBuilder;

/**
 * Builds Elasticsearch connections from a pdphilip-shaped `config/database.php`
 * block, and is the resolver registered for the `elasticsearch` driver.
 *
 * Client keys are read by ClientBuilder::fromConfig(). On top of those this
 * factory maps the variants found in existing apps:
 *  - top-level `timeout` and `connect_timeout` (seconds, ignored unless > 0)
 *    become `options.timeout` and `options.connect_timeout`, unless those are set;
 *  - `options.verify_ssl` is read as `options.ssl_verification`.
 *
 * Connection keys (`index_prefix`, `default_limit` or `options.default_limit`,
 * `options.allow_id_sort`) are read by Connection itself.
 */
final class ConnectionFactory
{
    /**
     * The DatabaseManager extension resolver: `$db->extend('elasticsearch', new ConnectionFactory)`.
     *
     * @param  array<string, mixed>  $config
     */
    public function __invoke(array $config, string $name): Connection
    {
        return self::make($config, $name);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function make(array $config, string $name): Connection
    {
        return new Connection(['name' => $name] + $config);
    }

    /**
     * A client from a connection config, after normalize().
     *
     * @param  array<string, mixed>  $config
     *
     * @throws \InvalidArgumentException for an invalid auth_type, or a missing cloud_id or hosts
     */
    public static function client(array $config): Client
    {
        return ClientBuilder::fromConfig(self::normalize($config))->build();
    }

    /**
     * Fold the key variants of existing configs into the shape ClientBuilder reads.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function normalize(array $config): array
    {
        $options = is_array($config['options'] ?? null) ? $config['options'] : [];

        foreach (['timeout', 'connect_timeout'] as $key) {
            $value = $config[$key] ?? null;

            if (! isset($options[$key]) && is_numeric($value) && (float) $value > 0) {
                $options[$key] = (float) $value;
            }
        }

        if (! isset($options['ssl_verification']) && isset($options['verify_ssl'])) {
            $options['ssl_verification'] = $options['verify_ssl'];
        }

        $config['options'] = $options;

        return $config;
    }
}
