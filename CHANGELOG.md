# Changelog

All notable changes to this project are documented here.

## 13.2.0 - 2026-12-04

### Added

- Supports PHP 8.6. The line allows Pest 5 (`^5.3.4`) with PHPUnit 13 (`^13.4.5`) next to Pest 4, because Pest 4 cannot install on PHP 8.6, and requires Pint `^1.30.6`, the first release without PHP 8.6 deprecations.
- Laravel Boost resources: a guideline (`resources/boost/guidelines/core.blade.php`) and the `bookmarks-development` skill, written from the public API, with an AI Ready docs section, the README badge and landing items. Boost 2 installs both.

### Changed

- Outside a caller's transaction, deadlocks, lock wait timeouts, MariaDB snapshot conflicts (1020) and a busy or locked SQLite database are retried by the package with one budget of 5 runs and a short, growing, jittered pause, recognized from `errorInfo` only. No `attempts` are passed to `transaction()` any more (it used to be 3 runs back to back, matched by Laravel from the exception message). Inside a caller's transaction the error still goes to the caller.
- Explained, in the docs and the Boost skill that under heavy contention on one pair a call can still fail after its 5 runs and can be retried, and how to order a bare `Event::fake()` in tests so the events still wait for the commit.

### Fixed

- Concurrent `toggleBookmark()` calls of one pair no longer deadlock one another on MySQL and MariaDB: after the pair's unique index refuses the insert, the package commits the empty transaction and locks and removes the row in a new one, instead of asking for the exclusive lock while holding the shared lock the refused insert left. `bookmark()` does the same, and never inserts while holding the gap lock of a locking read that missed. Inside a caller's transaction and on SQLite the row is still read in place.
- Tests that use `RefreshDatabase` or `DatabaseTransactions` see `BookmarkCreated`, `BookmarkUpdated` and `BookmarkRemoved` with `Event::fake()`: the transaction the trait opens without events, and never commits, no longer counts as the outermost one.

## 13.1.0 - 2026-12-04

### Added

- `events` configuration option (default `true`) to turn off `BookmarkCreated`, `BookmarkUpdated` and `BookmarkRemoved`.
- `Bookmark::withoutBookmarkEvents()` to run calls without the package's events; scopes nest and restore their state when the callback throws.
- English and Arabic translations for every exception message, in the `bookmarks` namespace, published with the `bookmarks-translations` and `pharaonic-translations` tags.

### Changed

- Inside a database transaction, the package's events wait for the outermost transaction on the bookmark connection to commit, and are dropped when it rolls back. They used to be dispatched before the caller's transaction committed.
- `declare(strict_types=1)` in every PHP file, and native return types on the internal relation class and the migration.
- `illuminate/container` is now a declared requirement, because the package uses the container directly.

### Fixed

- Database errors are classified from the SQLSTATE, the driver's error code and the driver's own text, never from the exception message, which includes the statement's bindings: a stored key or morph type quoting `UNIQUE constraint failed` or the `{table}_unique_pair` index name can no longer make another unique index's violation pass as "already bookmarked" and be retried.
- Concurrent writes of the same pair on MariaDB 11.6+ (`innodb_snapshot_isolation`) no longer fail with error 1020: the conflict is retried like a deadlock, and reaches a caller's transaction as a `QueryException` with the code `40001`. Laravel's `mariadb` driver and a MariaDB server behind the `mysql` driver are both recognized.

### Compatibility

- Behavior changes from 13.0.x: event timing inside transactions, the `40001` code for MariaDB snapshot conflicts, and translated messages (English text unchanged). See the upgrade guide.
- CI now runs MariaDB 11 next to MySQL 8.4 and PostgreSQL 16, inside the required quality gate.

## 13.0.0 - 2026-11-13

First release of the Laravel 13 line, built from 12.0.0.

### Compatibility

- Laravel 13 on PHP 8.3, 8.4 or 8.5. PHP 8.2 is no longer supported on this line.
- The same API and behavior as 12.0.0.

## 12.0.0 - 2026-11-13

First release of the Laravel 12 line, built from 11.0.0.

### Compatibility

- Laravel 12 on PHP 8.2, 8.3, 8.4 or 8.5.
- The same API and behavior as 11.0.0.

## 11.0.0 - 2026-11-13

First release of the Laravel 11 line, built from 10.0.0.

### Compatibility

- Laravel 11 on PHP 8.2, 8.3 or 8.4. PHP 8.1 is no longer supported on this line.
- The same API and behavior as 10.0.0.

## 10.0.0 - 2026-11-13

First release of the Laravel 10 line, built from 9.0.0.

### Compatibility

- Laravel 10 on PHP 8.1, 8.2 or 8.3. PHP 8.0 is no longer supported on this line.
- The same API and behavior as 9.0.0.

## 9.0.0 - 2026-11-13

First release of the Laravel 9 line, built from 8.0.0.

### Compatibility

- Laravel 9.33+ on PHP 8.0, 8.1 or 8.2. Laravel 9.33 is the first 9.x release that requires a Carbon release (2.62.1+) working on PHP 8.2; with older ones, every date method throws a `TypeError` on PHP 8.2.
- The same API and behavior as 8.0.0.

## 8.0.0 - 2026-11-13

First release of the Laravel 8 line, built from 7.0.0.

### Compatibility

- Laravel 8.75+ on PHP 8.0 and 8.1.
- The same API and behavior as 7.0.0.

## 7.0.0 - 2026-11-13

First release of the Laravel 7 line, built from 6.0.0.

### Compatibility

- Laravel 7.30+ on PHP 8.0.
- The same API and behavior as 6.0.0.

## 6.0.0 - 2026-11-13

### Added

- Initial release.
