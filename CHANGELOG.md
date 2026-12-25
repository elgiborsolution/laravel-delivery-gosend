# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased] - 2.0.0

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
