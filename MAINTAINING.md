# Maintaining This Package

This file records package-specific maintainer facts that are safe to keep in the public repository.

## Purpose

Polymorphic bookmarks between any two Eloquent models, each with JSON-object metadata: `CanBookmark` for the model that bookmarks, `HasBookmarks` for the model that is bookmarked, one `bookmarks` table whose unique index keeps each pair to one row.

## Supported Laravel lines

One branch per Laravel major, from `6.x` to the newest major. Each line's PHP range, `illuminate/*` constraint, and tools follow the Pharaonic Laravel line table. `6.x` runs PHPUnit; later lines run Pest.

## Core library

None. Everything the package does is Eloquent glue.

## Public API invariants

Configuration keys (`pharaonic.bookmarks.*`), publish tags, and registered Blade, Artisan, macro, and validation names are public API.

- Configuration: `pharaonic.bookmarks.table` (default `bookmarks`), `pharaonic.bookmarks.model` (default `Models\Bookmark`, or a subclass), `pharaonic.bookmarks.events` (default `true`), and `pharaonic.bookmarks.cleanup_on_delete` (default `true`).
- Publish tags: `pharaonic`, `laravel-bookmarks`, `pharaonic-config`, `bookmarks-config`, `pharaonic-migrations`, `bookmarks-migrations`, `pharaonic-translations`, and `bookmarks-translations`.
- Translations: namespace `bookmarks`, group `messages`, English and Arabic in `resources/lang`, published to `lang_path('vendor/bookmarks')` (`6.x`–`8.x` use `resourcePath('lang/vendor/bookmarks')`, because `lang_path()` needs 9.x). Translation keys are public API.
- `CanBookmark`: `givenBookmarks()`, `bookmark()`, `bookmarkOf()`, `hasBookmarked()`, `unbookmark()`, `toggleBookmark()`. `HasBookmarks`: `bookmarks()`, `bookmarkedBy()`, `bookmarkBy()`, `unbookmarkBy()`, `scopeWhereBookmarkedBy()`, `scopeWhereNotBookmarkedBy()`, `scopeWithBookmarkedBy()` (the `is_bookmarked` column). Neither trait defines a method of the other, so a model can use both.
- `bookmark()` and `bookmarkBy()` return the stored bookmark: created, replaced, or unchanged. Metadata replaces the whole object, never merges; `null` (or no argument) keeps it, and `[]` empties it to `{}`. Equal metadata (same JSON, any key order) runs no UPDATE and dispatches no event. `unbookmark()` and `unbookmarkBy()` return whether the call deleted the row; `toggleBookmark()` returns the new bookmark, or null when the pair has none afterwards. Reads return false or null for an unsaved model; the writes throw `InvalidArgumentException` for one.
- `Models\Bookmark` with `bookmarker()`, `bookmarkable()`, `scopeWhereBookmarker()`, `scopeWhereBookmarkable()`, `withoutBookmarkEvents()` (static; named apart from Eloquent's `withoutEvents()`), the `meta` accessor and mutator, and the columns `bookmarker_type`, `bookmarker_id`, `bookmarkable_type`, `bookmarkable_id`, `meta`.
- `ValueObjects\BookmarkMeta`, immutable: property access, `get()`, `has()`, `isEmpty()`, `toArray()`, `toObject()`, `jsonSerialize()`. It is deliberately not `Arrayable`, so `toJson()` keeps `{}` and `[]` apart.
- `Events\BookmarkCreated`, `Events\BookmarkUpdated`, and `Events\BookmarkRemoved`, each with public `$bookmark`, `$bookmarker`, and `$bookmarkable`, dispatched only when the call inserted, changed, or deleted the row, once the outermost transaction on the bookmark connection commits; none for a rolled-back change, with `events` off, or inside `withoutBookmarkEvents()`.
- Errors are SPL exceptions with translated messages: `InvalidArgumentException` for input, `UnexpectedValueException` for a stored value that is not a JSON object or a `model` setting that is not a Bookmark, `LogicException` for writing to `BookmarkMeta`, `RuntimeException` when a model event cancels the save.
- `Support\BookmarkManager`, `Support\MetaNormalizer`, `Support\MessageTranslator`, `Support\EventSwitch`, `Support\Transactions`, and `Relations\BookmarksMorphMany` are internal.

## Package-specific constraints

- The migration file name `2026_11_13_000001_create_pharaonic_bookmarks_table.php` and its class `CreatePharaonicBookmarksTable` never change. The class is named because `6.x` supports Laravel below 8.37.
- Later schema changes go in new migrations, never in the released one.
- The migration refuses to run over an existing table, and creates the table with the configured model's table name on the configured model's connection.
- `meta` is an accessor and mutator, not a cast class: custom casts need Laravel 7, and `ComparesCastableAttributes` needs Laravel 12.x, so neither can be in the shared code. The mutator writes canonical JSON (keys sorted at every depth, floats with a fraction) and keeps the stored string when the new metadata is equal, so the attribute stays clean even when the database reformatted it (MySQL does).
- Metadata comparison is canonical-JSON equality: key order is ignored at every depth; list order and JSON types are not (`1`, `1.0`, `"1"`, and `true` differ). Stored metadata comes back with sorted keys.
- Every write runs in a transaction on the model's connection, through `Connection::transaction()` without attempts (decided 2026-12-04): outside a caller's transaction the package itself runs it again on a deadlock or serialization failure (`40001`, `40P01`, 1213), a lock wait timeout (1205), MariaDB's snapshot conflict (1020) or a busy or locked SQLite database (5, 6), read from `errorInfo` only (`BookmarkManager::isConcurrencyError()`, through Laravel's `DeadlockException` when it wraps one), with one budget of 5 runs shared with the new transactions after a refused insert, and a jittered pause of `random_int(5000, 20000) * runs` microseconds before each retry. Inside one, the error goes to the caller. MariaDB 11.6+ (`innodb_snapshot_isolation`) refuses a locking read of a row changed after the snapshot with error 1020 and rolls the whole transaction back; early Laravel 12 releases do not recognize it (later ones do, from its message, wrapping it in a `DeadlockException` when it leaves a savepoint), so the package rethrows it as a `QueryException` with SQLSTATE `40001` (errorInfo kept), which Laravel hands to a caller's transaction like a deadlock. The insert runs in a savepoint, so a refused insert leaves PostgreSQL's transaction usable.
- Uniqueness comes from the `{table}_unique_pair` index. Its violation is told apart from any other unique index by name (MySQL, MariaDB, PostgreSQL, SQL Server) or by its four columns (SQLite); any other violation is thrown at once. After the pair's violation, the row is read with `lockForUpdate()`, so MySQL's REPEATABLE READ snapshot cannot hide it and a concurrent delete cannot slip in before the update. Outside a caller's transaction, except on SQLite, that read runs in a new transaction: the write commits the empty one first, because the refused insert holds a shared lock on the winning row and several writers that each held one while asking for the exclusive lock deadlocked one another (eight workers toggling one pair 25 times failed every run on MySQL 8.4 and MariaDB 11). For the same reason a locking read that misses the pair (it takes a gap lock) ends the transaction too, and the next one inserts first. Inside a caller's transaction, and on SQLite (whose refused insert already holds the database's write lock), the row is read in place.
- On MySQL and PostgreSQL the write reads first, so replacing existing metadata locks the row directly instead of upgrading a shared lock. On MariaDB (the `mariadb` driver, or a MariaDB server behind the `mysql` driver, detected from its version), outside a caller's transaction, that first read runs before the transaction, and inside it the write only inserts (pair not found) or reads with `FOR UPDATE` (pair found, and on every retry), so the transaction never takes the snapshot that MariaDB 11.6+ snapshot isolation checks locking reads against. A locking first read was tried and rejected: its gap locks deadlocked eight concurrent first bookmarks past the retries. On SQLite it inserts first: a SQLite transaction that reads first fails at once instead of waiting when it then writes.
- Removal is a query-builder delete checked by affected rows, so Eloquent `deleting`/`deleted` events do not run for it. Cleanup on delete is a bulk delete and dispatches no `BookmarkRemoved`.
- Events wait for the outermost commit through `Support\Transactions`, a container singleton fed by `TransactionBeginning`, `TransactionCommitted` and `TransactionRolledBack` (the same approach as `laravel-has-files`), because Laravel's own after-commit support needs 8.19 and `ShouldDispatchAfterCommit` 10.30. Whether a change dispatches is decided when it is made (`Support\EventSwitch`, a static counter restored in `finally`), so a change made inside `withoutBookmarkEvents()` stays silent when its transaction commits later. A transaction that began without a `TransactionBeginning` event does not count as a level (decided 2026-12-04): `RefreshDatabase` and `DatabaseTransactions` begin the test's transaction with the connection's event dispatcher unset and never commit it, so the test's own outermost transaction is the outermost one, as in Laravel's own after-commit handling (`tests/RefreshDatabase`).
- Cleanup on delete runs in the model's `deleted` event as one query on the bookmark connection: atomic with the model's delete only inside a caller's transaction on that connection, never across connections (documented).
- Ids are stored as strings (`varchar(64)`), so the bookmark relations compare the parent key as a string in `has()`, `whereHas()`, and `withCount()` (`BookmarksMorphMany`): PostgreSQL refuses `bigint = varchar` and `uuid = varchar`. MySQL uses `CONCAT()` rather than `CAST()`, which fails when the connection collation differs from the table's. A model on another connection cannot be used in `whereHas()`-style subqueries across databases.
- `phpstan.neon.dist` also analyses `tests/Fixtures`: PHPStan analyses a trait only through a class that uses it.
- `ConcurrencyTest` runs separate PHP processes (`tests/Processes/worker.php`) against a shared database: a SQLite file by default, MySQL, MariaDB (`BOOKMARKS_DB=mariadb`, Laravel's `mariadb` driver) or PostgreSQL through the `BOOKMARKS_DB*` environment variables (the `databases` job in `.github/workflows/build.yml`, inside the quality gate).
- The published-migration test needs a process where the migration class was never declared. `6.x` runs it as a PHPUnit class in separate processes; Pest cannot, so later lines run `tests/Processes/published-migration.php` as a subprocess.
- Pest calls a closure it finds in a dataset, so a test that passes a closure as a value has a test of its own instead of a dataset entry.

## AI ready

`resources/boost/guidelines/core.blade.php` and `resources/boost/skills/bookmarks-development/SKILL.md` ship from `10.x` on, written from the public API and kept aligned across lines. Boost compiles the guideline with Blade: code goes inside `@verbatim`, and `BoostResourcesTest` renders it. Never export-ignore `resources/`.

## Branch notes

Fixes land on the oldest affected line and are ported to every later line and `develop`.

## Documentation

https://pharaonic.dev/packages/laravel/bookmarks

Keep this file factual and package-specific. General Pharaonic engineering policy belongs in the private engineering repository, not here.
