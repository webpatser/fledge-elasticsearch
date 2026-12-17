<?php

declare(strict_types=1);

namespace Fledge\Elasticsearch\Tests;

use Fledge\Elasticsearch\Laravel\ElasticsearchServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [ElasticsearchServiceProvider::class];
    }
}
