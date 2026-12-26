# elgibor-solution/laravel-delivery-gosend

GoSend (Gojek) delivery API client for Laravel: booking, status, cancel, price estimate, and a
token-checked webhook that updates a `gosend_deliveries` table and fires `GoSendStatusUpdated`.

## Install

```bash
composer require elgibor-solution/laravel-delivery-gosend
php artisan gosend:install                            # optional; publishes config/gosend.php (--force overwrites), prints next steps
php artisan migrate
```

- Provider `ESolution\GoSend\Providers\GoSendServiceProvider` and facade alias `GoSend` are auto-discovered.
- Requires `elgibor-solution/laravel-support` ^1.1 (routes via `PackageRoutes`, `LegacyConfig`, `InstallsPackage`), PHP ^8.3.
- Publish tags: `gosend-config`, `gosend-migrations`. Command `gosend:install {--force}` (`src/Console/InstallCommand.php`) publishes `gosend-config` only.
- Migrations are **auto-loaded** (`loadMigrationsFrom`); `php artisan migrate` creates `gosend_deliveries`
  without publishing; publishing is not recommended. `gosend-migrations` publishes a copy (new timestamped
  filename). The migration is an anonymous class; `up()` skips when the table exists and `down()` drops it only when
  no other `*_create_gosend_deliveries_table` migration is still recorded (rollback of one copy keeps data).
- Required env: `GOSEND_ENV` (`staging`|`production`), `GOSEND_<ENV>_CLIENT_ID`, `GOSEND_<ENV>_PASS_KEY`,
  `GOSEND_WEBHOOK_TOKEN` (webhook returns 401 for every call while empty).

## Public API

- `ESolution\GoSend\Contracts\GoSendClientInterface` (singleton, alias `gosend.client`, facade `ESolution\GoSend\Facades\GoSend`),
  implemented by `ESolution\GoSend\Services\GoSendHttpClient`:
  - `withConfig(array $config): GoSendClientInterface` — clone with config merged (`array_replace_recursive`); multi-tenant entry point.
  - `estimatePrice(string $originLatLong, string $destinationLatLong, int $paymentType = 3): array` — GET `/gokilat/v10/calculate/price`.
  - `createBooking(array $payload): GoSendDelivery` — POST `/gokilat/v10/booking`; upserts by `storeOrderId` (new row if the response has none). Never retried.
  - `getStatusByOrderNo(string $orderNo): array`, `getStatusByStoreOrderId(string $storeOrderId): array` — GET; also update the local row matched by `orderNo`.
  - `cancelBooking(string $orderNo): array` — PUT `/gokilat/v10/booking/cancel`; sets local `status = 'cancelled'`. Never retried.
  - HTTP failures throw `ESolution\GoSend\Exceptions\GoSendException` (code = HTTP status).
- `ESolution\GoSend\Models\GoSendDelivery` — table `gosend_deliveries`: `store_order_id` (unique), `order_no`, `booking_type`,
  `status`, driver fields, `receiver_name`, `total_distance_in_kms` (decimal:3), `price` (unsigned bigint), `live_tracking_url`,
  `raw_request` / `raw_response` / `raw_webhook` (array casts), `order_*_at`, `last_event_type`, `last_event_at`.
- `ESolution\GoSend\Jobs\ProcessWebhook` — queued job applying a webhook payload.

Routes (`PackageRoutes::webhooks('gosend', ...)` in `routes/api.php`: registered unless `gosend.routes.enabled` is false; never enveloped, body identical with `ELGIBOR_RESPONSE_ENVELOPE` on or off; OpenAPI 3.1 spec in `docs/openapi.json`):

| Method | Path | Ability | Purpose |
|---|---|---|---|
| POST | `/{gosend.routes.prefix}/webhook` (name `gosend.webhook`) | none (shared token in `gosend.webhook.token_header`) | GoSend status callback; dispatches `ProcessWebhook` |

## Config

`config/gosend.php`:

| Key | Meaning |
|---|---|
| `environment` | `staging` or `production`; selects base URL and credentials. |
| `base_urls` | `staging` / `production` API base URLs. |
| `credentials` | Per environment `client_id`, `pass_key` (sent as `Client-ID` / `Pass-Key` headers). |
| `http` | `timeout` (s; connect timeout `min(timeout, 5)`), `retries` and `retry_sleep_ms` (GET only). |
| `routes` | `enabled` (`GOSEND_ROUTES_ENABLED`), `prefix` (`GOSEND_ROUTE_PREFIX`, default `gosend`, required while enabled), `webhook_middleware` (default `['api']`). Removed in 3.0: `routes.middleware` (customized value throws `LegacyConfigException` via `LegacyConfig::assertAbsent()` in `boot()`; old default `['api']` is inert). |
| `webhook` | `token_header` (default `authorization`), `token`, `route_name`. |

## Permissions

None. The only route is the webhook, authenticated by a shared token. Booking/status/cancel are PHP APIs;
apps exposing them over HTTP guard their own routes (README suggests `GoSend.Bookings.Create|View|Cancel`).

## Events

- `ESolution\GoSend\Events\GoSendStatusUpdated` — fired by `ProcessWebhook` after the delivery row update commits.
  Payload: `public GoSendDelivery $delivery`, `public array $payload` (raw webhook body).
- Webhook behaviour: header token compared with `hash_equals` before anything is dispatched; empty configured token rejects all.
  The job finds the delivery by `booking_id` (fallback `entity_id`) under `lockForUpdate` in a transaction. Callbacks with an
  `event_date` older than `last_event_at`, the same `event_date` + `type` again, or no `event_date` once one is stored are ignored
  (no update, no event). Unknown order numbers are ignored.

## Testing in apps

Use the shipped fakes in `ESolution\GoSend\Testing` (no network, real client code runs):
- `GoSendFake::fake(array $overrides = []): static` — `Http::fake` stubs for the GoSend hosts in `gosend.base_urls` only
  (`price`, `booking`, `status`, `cancel` operations; realistic bodies, booking echoes `routes[0].storeOrderId`); sets
  `gosend.webhook.token` to a random test value, fills empty credentials, rebuilds the client singleton. Overrides merge into
  a success body (`['status' => ['status' => 'delivered']]`, `['webhook_token' => '...']`).
  `failNext(string $operation, int|Throwable $statusOrException = 500, array $body = [])`; assertions `assertBookingCreated(?callable)`,
  `assertPriceEstimated(?callable)`, `assertStatusChecked(?string)`, `assertBookingCancelled(?string)`,
  `assertSentCount(int, ?string $operation)`, `assertNothingSent()`; `webhookToken()`.
- `GoSendWebhook::{confirmed,driverFound,pickedUp,delivered,cancelled,noDriver}(GoSendDelivery|string, array $extra = [])`,
  `::event($delivery, $type, $status, $extra)`; `->at(DateTimeInterface|int $ms)`, `->with(array)`, `->withToken(string)`,
  `->withoutToken()`, `->toRequest(): array{method,uri,body,headers}`, `->send($testCase): TestResponse`.
- `GoSendDelivery::factory()` (states `delivered()`, `cancelled()`, `status()`), no Faker dependency.
`fake()` throws `LogicException` outside the `testing` env. `failNext` on GETs fails every retry attempt (`gosend.http.retries`).
The webhook only queues `ProcessWebhook`: status assertions after `send()` need the `sync` queue; combine with `Event::fake([GoSendStatusUpdated::class])`.
Example: README "Testing your app (fakes)". The package's own `tests/Feature/TestingFakesTest.php` uses them.

## Invariants (do not break)

- Webhook body is the provider format in both envelope modes (`tests/Feature/LegacyResponsesTest.php` + `tests/Fixtures/legacy/responses.json`, recorded from 2.2.0).
- Webhook token check (timing-safe, fail closed on empty token) happens before any job or event.
- Never retry non-idempotent calls (`createBooking`, `cancelBooking`); only GETs retry.
- Webhook ordering: stale/duplicate callbacks never overwrite a newer status or fire the event twice; row lock serialises
  callbacks per order; event fires after commit. `last_event_at` is stored in the app timezone.
- A booking response without `storeOrderId` must not overwrite an unrelated row.
- Outbound HTTP always has timeouts. Credentials are headers only and never logged.
- `raw_*` columns hold personal data (names, phones, addresses).
- Released migrations are immutable: schema changes go in a new migration with rerun-safe guards.
- Migrations are anonymous classes (`return new class extends Migration`), never named classes.

## Working on this repo

- `composer install`, `composer test` (Pest + Orchestra Testbench). Tests in `tests/Feature`.
- `composer validate --strict`, `composer audit`, `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`; fix new findings instead of baselining), `vendor/bin/esol-lint readme README.md`, `vendor/bin/esol-lint money src/Models src/Jobs`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 x Laravel 12/13; openapi, PHPStan, README and money lint in the 8.4/13 cell.
- Breaking changes: `UPGRADE.md` section per major (with diffs), CHANGELOG `### Breaking` links it.
- CHANGELOG.md (Keep a Changelog) entry per release; SemVer; git tags without prefix (`2.0.1`).
