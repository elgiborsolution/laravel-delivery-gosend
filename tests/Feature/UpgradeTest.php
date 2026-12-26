<?php

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\GoSend\Providers\GoSendServiceProvider;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/* 3.0 breaks: routes.middleware -> routes.webhook_middleware (fails loudly), install command. */

/** Boot the provider again as $command would (LegacyConfig only warns in maintenance commands). */
function bootGoSendAgain($app, bool $console, string $command = 'package:discover'): void
{
    $property = new ReflectionProperty($app, 'isRunningInConsole');
    $before = [$property->getValue($app), $_SERVER['argv'] ?? null];
    $property->setValue($app, $console);
    $_SERVER['argv'] = ['artisan', $command];
    try {
        (new GoSendServiceProvider($app))->boot();
    } finally {
        $property->setValue($app, $before[0]);
        $_SERVER['argv'] = $before[1];
    }
}

function gosendUris(): array
{
    Route::getRoutes()->refreshNameLookups();

    return collect(Route::getRoutes()->getRoutes())->map->uri()->all();
}

it('keeps an untouched 2.x published routes block inert', function () {
    config(['gosend.routes' => ['enabled' => true, 'prefix' => 'gosend', 'middleware' => ['api']]]);

    bootGoSendAgain($this->app, console: false);

    expect(gosendUris())->toContain('gosend/webhook');
});

it('fails loudly on a customized routes.middleware except in maintenance commands', function () {
    config(['gosend.routes.middleware' => ['api', 'throttle:60,1']]);

    expect(fn () => bootGoSendAgain($this->app, console: false))
        ->toThrow(LegacyConfigException::class, 'gosend.routes.middleware: renamed to routes.webhook_middleware');

    foreach (['queue:work', 'route:cache', 'config:cache'] as $command) {
        expect(fn () => bootGoSendAgain($this->app, console: true, command: $command))->toThrow(LegacyConfigException::class);
    }

    Log::spy();
    bootGoSendAgain($this->app, console: true, command: 'gosend:install');
    bootGoSendAgain($this->app, console: true, command: 'package:discover');
    Log::shouldHaveReceived('warning')->twice();
});

it('fails route:cache on a routes block without prefix', function () {
    config(['gosend.routes' => ['enabled' => true, 'middleware' => ['api']]]);

    expect(fn () => bootGoSendAgain($this->app, console: true, command: 'route:cache'))->toThrow(LegacyConfigException::class);
});

it('takes prefix, middleware and disabling from config', function () {
    config(['gosend.routes.prefix' => '/hooks/gosend/', 'gosend.routes.webhook_middleware' => ['api', 'throttle:60,1'], 'gosend.webhook.route_name' => 'gosend.webhook.custom']);
    bootGoSendAgain($this->app, console: true);
    Route::getRoutes()->refreshNameLookups();

    $route = Route::getRoutes()->getByName('gosend.webhook.custom');
    expect($route->uri())->toBe('hooks/gosend/webhook')
        ->and($route->gatherMiddleware())->toBe(['api', 'throttle:60,1']);

    $count = count(Route::getRoutes());
    config(['gosend.routes' => ['enabled' => false]]);
    bootGoSendAgain($this->app, console: false);
    expect(count(Route::getRoutes()))->toBe($count);
});

it('installs idempotently and overwrites with --force', function () {
    $target = config_path('gosend.php');
    File::delete($target);

    try {
        $this->artisan('gosend:install')->expectsOutputToContain('GOSEND_WEBHOOK_TOKEN')->assertSuccessful();
        expect($target)->toBeFile();

        file_put_contents($target, "<?php return ['edited' => true];\n");
        $this->artisan('gosend:install')->assertSuccessful();
        expect(file_get_contents($target))->toContain('edited');

        $this->artisan('gosend:install', ['--force' => true])->assertSuccessful();
        expect(file_get_contents($target))->not->toContain('edited');
    } finally {
        File::delete($target);
    }
});

it('only warns while its own install command runs (declared via LegacyConfig::installCommand)', function () {
    config(['gosend.routes.middleware' => ['api', 'throttle:60,1']]);

    foreach (['whatsapp:install', 'laravel-email:install', 'gosend:sync', 'migrate'] as $command) {
        expect(fn () => bootGoSendAgain($this->app, console: true, command: $command))->toThrow(LegacyConfigException::class);
    }

    Log::spy();
    bootGoSendAgain($this->app, console: true, command: 'gosend:install');
    Log::shouldHaveReceived('warning')->once();
});
