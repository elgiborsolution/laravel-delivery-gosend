<?php

namespace ESolution\GoSend\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use ESolution\GoSend\Providers\GoSendServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [SupportServiceProvider::class, GoSendServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('gosend.environment', 'staging');
        $app['config']->set('gosend.credentials.staging.client_id', 'test-client');
        $app['config']->set('gosend.credentials.staging.pass_key', 'test-key');
        $app['config']->set('gosend.http.retry_sleep_ms', 0);
        $app['config']->set('gosend.webhook.token_header', 'Authorization');
        $app['config']->set('gosend.webhook.token', 'secret-token');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }
}
