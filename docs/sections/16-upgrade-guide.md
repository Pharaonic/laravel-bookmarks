## Upgrade Guide

### From 11.0 to 11.1

`composer update pharaonic/laravel-bookmarks` is enough: there is no migration to run and no configuration you have to publish again. Three behaviors change.

#### Events wait for your transaction to commit

`BookmarkCreated`, `BookmarkUpdated` and `BookmarkRemoved` used to be dispatched right after the package's own write, so inside your `DB::transaction()` listeners ran before your transaction committed, and still ran when it rolled back. They now wait for the outermost transaction on the bookmark model's connection to commit, and are dropped on rollback. Outside a transaction nothing changes.

If a listener relied on running inside your transaction (to write in the same transaction, for example), do that work in the transaction yourself, or listen to the `Bookmark` model's Eloquent events, which are unchanged.

#### Events can be turned off

The new `events` setting (default `true`) turns the three events off, and `Bookmark::withoutBookmarkEvents()` silences them for the calls inside it. A published `config/pharaonic/bookmarks.php` without the key keeps events on; add `'events' => true,` to it to see the setting.

#### MariaDB snapshot conflicts are retried

On MariaDB 11.6+ (`innodb_snapshot_isolation`, on by default), concurrent writes of the same pair could fail with error 1020. The package now retries them like deadlocks. Inside your own transaction the error reaches you as a `QueryException` with the code `40001` instead of `HY000`; run your transaction with retries (`DB::transaction($callback, 3)`).

#### Translated messages

Exception messages are now translatable (English and Arabic) and follow the application locale. The English messages are unchanged. Publish them with `--tag=bookmarks-translations` to change them.

### From one Laravel line to the next

Every line from 6.x to 13.x carries the same package code. When you upgrade Laravel, require the matching line, for example `composer require pharaonic/laravel-bookmarks:^7.0` for Laravel 7; nothing else changes.
