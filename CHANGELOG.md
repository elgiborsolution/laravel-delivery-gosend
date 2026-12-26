# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [3.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-2x-to-30).
- Config `gosend.routes.middleware` renamed to `gosend.routes.webhook_middleware` (same default `['api']`). A customized
  old key throws `LegacyConfigException` (HTTP, workers, `route:cache`); maintenance commands only warn. An untouched
  2.x published config keeps working.
- `gosend.routes.prefix` is required while routes are enabled (a `routes` array without it throws the same exception).
- Requires PHP ^8.3 and `elgibor-solution/laravel-support` ^1.1.

### Added
- `php artisan gosend:install [--force]`: publishes `gosend-config` idempotently and prints the next steps.
- `UPGRADE.md`; golden tests pinning the webhook bodies (unchanged with `ELGIBOR_RESPONSE_ENVELOPE` on or off).
- PHPStan level 5 (with baseline), README headings lint and money lint (`src/Models src/Jobs`) in CI; CI runs
  PHP 8.3/8.4 x Laravel 12/13; Dependabot and CODEOWNERS.

### Changed
- The webhook route is registered through laravel-support's `PackageRoutes::webhooks()` (never enveloped). URL, name and
  middleware are unchanged.

## [2.2.0] - 2026-12-26

### Added
- `ESolution\GoSend\Testing\GoSendFake`: `Http::fake` stubs for the GoSend API (price, booking, status, cancel) with
  realistic responses, `failNext()`, and intent-named assertions; sets a generated webhook token.
- `ESolution\GoSend\Testing\GoSendWebhook`: builds token-authenticated booking-event callbacks (`toRequest()`, `send()`).
- `GoSendDelivery::factory()` (`GoSendDeliveryFactory`, no Faker dependency).
- `GoSendFake::fake()` refuses to run outside the `testing` environment; `failNext()` on retried GETs (price, status) fails every attempt so the error surfaces.

## [2.1.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of the webhook route (request body fields, responses, token header in `x-signature-header`), generated with dedoc/scramble (dev dependency, pinned `0.13.55`).
- `composer openapi` regenerates the spec; `composer openapi:check` fails when it is stale (run in CI on PHP 8.4/Laravel 13).
- PHPDoc and `#[BodyParameter]` attributes on `WebhookController::handle` describing the callback payload; attributes are inert at runtime (no behaviour change).

## [2.0.3] - 2026-12-26

### Fixed
- The `gosend_deliveries` migration is now an anonymous class, `up()` skips when the table already exists, and `down()` drops the table only when no other `*_create_gosend_deliveries_table` migration is still recorded (rolling back a published copy that ran as a no-op no longer deletes all deliveries). Before, an app that published the migration (`gosend-migrations`) while the package also auto-loads it hit a fatal "Cannot redeclare class CreateGosendDeliveriesTable" on `php artisan migrate`. Schema is unchanged; the package migration filename is unchanged.
- `gosend-migrations` is always registered (the `class_exists('CreateGosendDeliveriesTable')` check is gone).

### Upgrading
- The migration is auto-loaded; publishing it is not needed or recommended.
- Apps that published the old named-class copy (`CreateGosendDeliveriesTable`): delete it. It no longer clashes with the package, but on a fresh database it fails with "table already exists" (the package migration, dated `2025_01_01`, runs first), and its `down()` drops the table unconditionally. Also delete its row from the `migrations` table, otherwise the package migration counts it as another recorded copy and `migrate:reset` never drops the table.

## [2.0.2] - 2026-12-26

### Added
- `AGENTS.md`, `CLAUDE.md` and `llms.txt` describing the package for developers and AI agents (docs only).

## [2.0.1] - 2026-12-26

### Fixed
- Webhook ordering check was off by the app's UTC offset when `APP_TIMEZONE` is not UTC (`event_date` was stored as UTC wall-clock and read back in the app timezone), so stale callbacks could overwrite a newer status or valid ones be ignored. `last_event_at` is now stored in the app timezone and compared as an absolute instant. Rows written by 2.0.0 on a non-UTC app keep the shifted value until their next callback.
- Webhook status updates now run in a transaction with `lockForUpdate` on the delivery row, so concurrent callbacks for one order are applied in order; `GoSendStatusUpdated` fires once, after commit.

## [2.0.0] - 2026-12-25

### Security
- Webhook token is compared timing-safe (`hash_equals`); empty/unset token rejects all calls.
- Replayed or out-of-order webhook callbacks are ignored (no status rollback, no duplicate event); a callback without `event_date` counts as oldest.

### Fixed
- `createBooking` and `cancelBooking` are no longer retried (non-idempotent); only GETs retry.
- A booking response without `storeOrderId` no longer overwrites an unrelated delivery row.
- Connect timeout added; empty API responses return `[]` instead of a type error.

### Changed
- Requires PHP ^8.2 and Laravel ^12.0|^13.0 (Laravel 10/11 dropped). **Breaking.**
- Test suite moved to Pest 3/4 + Testbench 10/11; GitHub Actions CI added.

## [1.0.0]
- Initial release (booking, status, cancel, estimate, webhook, event, runtime multi-tenant config).
