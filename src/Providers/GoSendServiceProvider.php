<?php

namespace ESolution\GoSend\Providers;

use ElgiborSolution\Support\Config\LegacyConfig;
use ESolution\GoSend\Console\InstallCommand;
use ESolution\GoSend\Contracts\GoSendClientInterface;
use ESolution\GoSend\Services\GoSendHttpClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class GoSendServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/gosend.php', 'gosend');
        // Old config only warns while gosend:install runs (plus laravel-support's maintenance commands).
        LegacyConfig::installCommand('gosend', 'gosend:install');

        $this->app->singleton(GoSendClientInterface::class, function ($app) {
            return new GoSendHttpClient(
                httpClient: $app->make(HttpFactory::class),
                config: $app['config']->get('gosend', [])
            );
        });

        $this->app->alias(GoSendClientInterface::class, 'gosend.client');
    }

    public function boot(): void
    {
        // Removed in 3.0 (UPGRADE.md): a customized value fails loudly; maintenance commands only warn.
        LegacyConfig::assertAbsent('elgibor-solution/laravel-delivery-gosend', 'gosend', [
            'routes.middleware' => ['renamed to routes.webhook_middleware', ['api']],
        ]);

        $this->publishes([
            __DIR__ . '/../../config/gosend.php' => config_path('gosend.php'),
        ], 'gosend-config');

        $this->publishes([
            __DIR__ . '/../../database/migrations/2025_01_01_000000_create_gosend_deliveries_table.php' =>
            database_path('migrations/' . date('Y_m_d_His') . '_create_gosend_deliveries_table.php'),
        ], 'gosend-migrations');

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');

        // PackageRoutes reads routes.enabled (false registers nothing).
        $this->loadRoutesFrom(__DIR__ . '/../../routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class]);
        }
    }
}
