# Upgrade guide

## From 2.x to 3.0

Requires elgibor-solution/laravel-support ^1.0 (installed with the package), PHP ^8.3, Laravel 12 or 13.
Webhook URL (`POST /gosend/webhook`), route name (`gosend.webhook`), middleware and response bodies are unchanged.

### Config: routes

```diff
 'routes' => [
     'enabled' => env('GOSEND_ROUTES_ENABLED', true),
     'prefix' => env('GOSEND_ROUTE_PREFIX', 'gosend'),
-    'middleware' => ['api'],
+    'webhook_middleware' => ['api'],
 ],
```

A published 2.x `config/gosend.php` with the default `'middleware' => ['api']` keeps working (the old default is
ignored). A customized `routes.middleware` throws `ElgiborSolution\Support\Exceptions\LegacyConfigException` until it
is moved to `routes.webhook_middleware`: on HTTP requests, in queue workers, `route:cache`/`optimize`/`config:cache`
and `migrate`. Only maintenance commands (`package:discover`, `vendor:publish`, `config:clear`, `cache:clear`,
`optimize:clear`, `route:clear`, `about`, `list`, `help`, `gosend:install`) warn instead, so you can fix the config.

`routes.prefix` is now required while `routes.enabled` is true: a `routes` array without `prefix` throws the same
exception (maintenance commands warn and register no GoSend route). `'routes' => ['enabled' => false]` needs no prefix.

### Responses (optional envelope)

None. The webhook is a provider callback and keeps `{"message":"ok"}` / `{"message":"Unauthorized"}` also when the app
sets `ELGIBOR_RESPONSE_ENVELOPE=true`.

### Commands

New `php artisan gosend:install [--force]`: publishes `config/gosend.php` (an existing file is kept unless `--force`)
and prints the next steps. It never migrates or edits `.env`.

## From 1.x to 2.0

- Requires Laravel 12 or 13 (Laravel 10/11 support dropped).
- `POST`/`PUT` calls (`createBooking`, `cancelBooking`) are no longer retried on failure.
  If you relied on that, retry only after confirming via `getStatusByStoreOrderId()` that
  the booking does not exist.
- The webhook ignores stale/duplicate events; listeners that expected every callback must
  not rely on duplicates.
- `GOSEND_WEBHOOK_TOKEN` must be set, otherwise all webhook calls return 401 (unchanged, now documented).
