<?php

use ElgiborSolution\Support\Http\PackageRoutes;
use ESolution\GoSend\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// config('gosend.routes'): prefix + webhook_middleware. Provider callback: never enveloped.
PackageRoutes::webhooks('gosend', function () {
    Route::post('/webhook', [WebhookController::class, 'handle'])
        ->name(config('gosend.webhook.route_name', 'gosend.webhook'));
});
