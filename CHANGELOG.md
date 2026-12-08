# Changelog

## 0.3.0 - 2026-12-08

### Upgrading

- Run `php artisan migrate`. The tracking table now stores a hash of each email instead of the address, scoped to the Convertroo URL and API key. A new migration removes the rows written by earlier versions, so each contact is sent once more on its next call. If you published the migrations, publish them again first (`php artisan vendor:publish --tag=convertroo-migrations`).
- The package now requires `laravel/framework` instead of the separate `illuminate/*` packages.

### Added

- `ConvertrooException::$partial`: the result so far when a later request of `addContacts()` fails.
- `ConvertrooException::retryable()`.
- `Convertroo::force()->queue(...)` now forces the queued send too.
- `CONVERTROO_RETRY_MAX_DELAY_MS` (default 5000).

### Changed

- `addContacts()` reads its input 500 contacts at a time instead of loading it all, so lazy collections and cursors work on large tables.
- Retries wait longer on each attempt and follow the server's `Retry-After`, instead of a fixed delay.
- The queued job fails at once on errors a retry cannot fix (bad key, missing scope, unknown list, missing configuration) instead of using all its attempts.
- Changing the API key or URL no longer leaves contacts marked as already synced.

### Fixed

- A missing or unreachable tracking table no longer throws a database exception, and no longer makes a queued job send again a contact Convertroo already accepted. A warning is logged and the contact is sent without tracking.
- A successful response without one result per contact now throws a `ConvertrooException` instead of an "Undefined array key" error.

## 0.2.0 - 2026-12-08

### Breaking

- Removed the `CONVERTROO_LIST` and `CONVERTROO_TAGS` env variables and the `list` / `tags` config keys. Pass `list` and `tags` directly to `addContact`, `addContacts` or `queue`. When `list` is omitted, list membership is left untouched.

## 0.1.0 - 2026-12-08

First release.

- Add one contact (`addContact`) or many (`addContacts`) with email, name, list and tags.
- Lists can be given by name or UUID.
- Queue a contact with `queue`.
- Unchanged contacts are tracked locally and not sent again.
- Events and logs for sent, skipped and rejected contacts.
