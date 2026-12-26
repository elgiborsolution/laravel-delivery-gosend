# elgibor-solution/laravel-delivery-gosend

GoSend (Gojek) delivery API client for Laravel: booking, status, cancel, price estimate, and a
token-checked webhook that updates a `gosend_deliveries` table and fires `GoSendStatusUpdated`.

## Install

```bash
composer require elgibor-solution/laravel-delivery-gosend
php artisan vendor:publish --tag=gosend-config        # optional; writes config/gosend.php
php artisan migrate
```

- Provider `ESolution\GoSend\Providers\GoSendServiceProvider` and facade alias `GoSend` are auto-discovered.
- Publish tags: `gosend-config`, `gosend-migrations`.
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

Routes (when `gosend.routes.enabled`; OpenAPI 3.1 spec in `docs/openapi.json`):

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
| `routes` | `enabled`, `prefix` (default `gosend`), `middleware` (default `['api']`). |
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

No fake yet. Use `Http::fake` for `integration-kilat-api.gojekapi.com` (staging) / `kilat-api.gojekapi.com` (production),
or bind a mock of `GoSendClientInterface` in the container. For the webhook, post to `route('gosend.webhook')` with the
configured token header and use `Queue::fake()` or `Event::fake([GoSendStatusUpdated::class])` (the job runs inline on the `sync` queue). The package's own tests
(`tests/Feature`) use `Http::fake` and `Event::fake`.

## Invariants (do not break)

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
- `composer validate --strict`, `composer audit`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- CI (`.github/workflows/ci.yml`): PHP 8.3/Laravel 12, PHP 8.4/Laravel 13.
- CHANGELOG.md (Keep a Changelog) entry per release; SemVer; git tags without prefix (`2.0.1`).
