<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Laravel;

use Fledge\Elasticsearch\Client\Client;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the `elasticsearch` database driver and binds Client to the
 * client of the default elasticsearch connection, resolved lazily on every
 * make() so a swapped client (setClient(), FakeTransport::install()) is seen.
 */
final class ElasticsearchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving('db', static function (DatabaseManager $db): void {
            $db->extend('elasticsearch', new ConnectionFactory);
        });

        $this->app->bind(Client::class, static function (Application $app): Client {
            $connection = $app->make('db')->connection(self::defaultConnection($app));

            return $connection instanceof Connection
                ? $connection->getClient()
                : throw new \LogicException('No elasticsearch database connection is configured.');
        });
    }

    public function boot(): void {}

    /**
     * The connection named `elasticsearch`, else the default connection when
     * it uses the driver, else the first connection that does.
     */
    private static function defaultConnection(Application $app): string
    {
        $config = $app->make('config');
        $connections = (array) $config->get('database.connections', []);

        if (isset($connections['elasticsearch'])) {
            return 'elasticsearch';
        }

        $default = $config->get('database.default');

        if (is_string($default) && ($connections[$default]['driver'] ?? null) === 'elasticsearch') {
            return $default;
        }

        foreach ($connections as $name => $connection) {
            if (is_array($connection) && ($connection['driver'] ?? null) === 'elasticsearch') {
                return (string) $name;
            }
        }

        return 'elasticsearch';
    }
}
