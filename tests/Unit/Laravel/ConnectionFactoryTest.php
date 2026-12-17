<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Laravel\ConnectionFactory;
use Fledge\Elasticsearch\Transport\HttpTransport;

function transportFor(array $config): HttpTransport
{
    $transport = ConnectionFactory::client($config)->transport;

    expect($transport)->toBeInstanceOf(HttpTransport::class);

    return $transport;
}

it('maps the overheid.io and scrpr config block', function (): void {
    $transport = transportFor([
        'driver' => 'elasticsearch',
        'auth_type' => 'http',
        'hosts' => ['https://es1:9200', 'https://es2:9200'],
        'username' => 'elastic',
        'password' => 'secret',
        'cloud_id' => '',
        'api_id' => '',
        'api_key' => '',
        'ssl_cert' => '/etc/ca.pem',
        'ssl' => ['cert' => '/etc/client.pem', 'cert_password' => 'cp', 'key' => '/etc/client.key', 'key_password' => ''],
        'index_prefix' => false,
        'options' => [
            'bypass_map_validation' => false,
            'logging' => false,
            'ssl_verification' => true,
            'retires' => '2',
            'meta_header' => true,
            'default_limit' => 1000,
            'allow_id_sort' => false,
        ],
    ]);

    expect($transport->pool->count())->toBe(2)
        ->and($transport->auth?->header)->toBe('Basic '.base64_encode('elastic:secret'))
        ->and($transport->retries)->toBe(2)
        ->and($transport->sslVerification)->toBe('/etc/ca.pem')
        ->and($transport->sslCert)->toBe(['/etc/client.pem', 'cp'])
        ->and($transport->sslKey)->toBe(['/etc/client.key', null]);
});

it('maps fulmo top-level timeouts and cloud api key auth', function (): void {
    $cloudId = 'fulmo:'.base64_encode('us-east-1.aws.found.io$abc123$def456');

    $transport = transportFor([
        'auth_type' => 'cloud',
        'cloud_id' => $cloudId,
        'hosts' => ['http://localhost:9200'],
        'api_key' => 'encoded-key',
        'connect_timeout' => 5.0,
        'timeout' => 20.0,
        'options' => ['retries' => 1],
        'number_of_replicas' => null,
    ]);

    expect($transport->timeout)->toBe(20.0)
        ->and($transport->connectTimeout)->toBe(5.0)
        ->and($transport->retries)->toBe(1)
        ->and($transport->auth?->header)->toBe('ApiKey encoded-key')
        ->and($transport->pool->nodes()[0]->host)->toBe('abc123.us-east-1.aws.found.io');
});

it('prefers options timeouts and ignores zero top-level timeouts', function (): void {
    expect(transportFor(['hosts' => ['http://es:9200'], 'timeout' => 30, 'options' => ['timeout' => 4]])->timeout)->toBe(4.0)
        ->and(transportFor(['hosts' => ['http://es:9200'], 'timeout' => 0, 'connect_timeout' => 0])->connectTimeout)->toBe(10.0);
});

it('reads the ikregeer ssl_verification and the kentekens verify_ssl switch', function (): void {
    expect(transportFor(['hosts' => ['https://es:9200'], 'options' => ['ssl_verification' => false]])->sslVerification)->toBeFalse()
        ->and(transportFor(['hosts' => ['https://es:9200'], 'options' => ['verify_ssl' => false]])->sslVerification)->toBeFalse()
        ->and(transportFor(['hosts' => ['https://es:9200'], 'options' => ['verify_ssl' => true]])->sslVerification)->toBeTrue();
});

it('rejects an invalid auth_type and missing hosts', function (array $config, string $message): void {
    expect(fn () => ConnectionFactory::client($config))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'auth type' => [['auth_type' => 'ftp', 'hosts' => ['x']], 'Invalid [auth_type]'],
    'hosts' => [['auth_type' => 'http', 'hosts' => []], 'requires `hosts`'],
    'cloud id' => [['auth_type' => 'cloud', 'cloud_id' => ''], 'requires `cloud_id`'],
]);
