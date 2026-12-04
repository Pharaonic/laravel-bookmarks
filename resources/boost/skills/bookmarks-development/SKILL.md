---
name: bookmarks-development
description: Add bookmarks with JSON metadata between Eloquent models with pharaonic/laravel-bookmarks, covering the CanBookmark and HasBookmarks traits, bookmark/unbookmark/toggle results, BookmarkMeta, relations, counts and scopes, morph maps and keys, events after commit, deletes, configuration, concurrency and testing. Use when letting a model save or bookmark another, storing notes or flags on a bookmark, showing "saved by me" in lists, listening to bookmark events, or testing code that bookmarks.
---

# Laravel Bookmarks Development

## When to use this skill

Use this skill when one model bookmarks another (users saving posts, teams bookmarking products), when a bookmark carries data such as a note, a priority or a reminder flag, when a page shows bookmark counts or whether the viewer saved an item, when code reacts to a bookmark being created, changed or removed, or when tests cover any of it.

## Setup

- `composer require pharaonic/laravel-bookmarks`. The provider is auto-discovered and the migration is loaded from the package: run `php artisan migrate`.
- Optional config: `php artisan vendor:publish --tag=bookmarks-config` creates `config/pharaonic/bookmarks.php`:

| Key | Default | Meaning |
| --- | --- | --- |
| `pharaonic.bookmarks.table` | `bookmarks` | The table; set it before the first migrate, changing it later doesn't rename the table. |
| `pharaonic.bookmarks.model` | `Pharaonic\Laravel\Bookmarks\Models\Bookmark` | The model the package reads, writes and returns: the package model or a subclass (its own `$table` and `$connection` win). |
| `pharaonic.bookmarks.events` | `true` | Dispatch `BookmarkCreated`, `BookmarkUpdated` and `BookmarkRemoved`. |
| `pharaonic.bookmarks.cleanup_on_delete` | `true` | Delete a model's bookmarks when the model is deleted (not soft deleted). |

- Other tags: `bookmarks-migrations` (the migration), `bookmarks-translations` (English and Arabic exception messages, namespace `bookmarks`), `laravel-bookmarks` or `pharaonic` (all of them).

## Declaring models

```php
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Pharaonic\Laravel\Bookmarks\Concerns\CanBookmark;
use Pharaonic\Laravel\Bookmarks\Concerns\HasBookmarks;

class User extends Authenticatable
{
    use CanBookmark;            // add HasBookmarks too if users can be bookmarked
}

class Post extends Model
{
    use HasBookmarks;
}
```

The bookmarker needn't be a user, and the package never reads the authenticated user: pass the model explicitly.

## Writing and reading

```php
$bookmark = $user->bookmark($post, ['note' => 'Read later']);  // Bookmark: created, replaced or unchanged
$user->bookmark($post);                 // keeps the stored metadata (a new bookmark starts with {})
$user->bookmark($post, []);             // empties it to {}
$user->bookmarkOf($post);               // ?Bookmark; null when either model is unsaved
$user->hasBookmarked($post);            // bool
$user->unbookmark($post);               // bool: true when this call removed it
$user->toggleBookmark($post, ['a' => 1]); // the new Bookmark, or null when it removed it

$post->bookmarkBy($user, $meta);        // same as $user->bookmark($post, $meta)
$post->unbookmarkBy($user);             // same as $user->unbookmark($post)
$post->bookmarkedBy($user);             // same as $user->hasBookmarked($post)
```

- Metadata replaces the whole object, never merges. To change one key: `$meta = $bookmark->meta->toArray(); $meta['priority'] = 1; $user->bookmark($post, $meta);`.
- Metadata equal to the stored one (same JSON, any key order) runs no UPDATE, keeps `updated_at` and dispatches no event.
- Writing with an unsaved model, a model without a key, a key over 64 characters or a morph type over 191 characters throws `InvalidArgumentException` before anything is written.

## Metadata

`$meta` is an array with string keys, a `stdClass`, a `BookmarkMeta` or `null`. Values can be strings, numbers, booleans, `null`, lists and nested objects. A top-level list, a scalar or JSON string, an object such as a Collection, Carbon or a model, `NAN`/`INF` or invalid UTF-8 throw `InvalidArgumentException`.

`$bookmark->meta` is an immutable `Pharaonic\Laravel\Bookmarks\ValueObjects\BookmarkMeta`:

```php
$bookmark->meta->note;                    // the value, null when absent
$bookmark->meta->preferences->notify;     // nested objects are BookmarkMeta
$bookmark->meta->get('priority', 0);      // default only when the key is absent
$bookmark->meta->has('reminder');         // true even when the value is null
$bookmark->meta->isEmpty();               // {} ?
$bookmark->meta->toArray();               // plain arrays
$bookmark->meta->toObject();              // stdClass that keeps {} and [] apart
```

Writing to a `BookmarkMeta` throws `LogicException`. Below the top level an empty PHP array is the list `[]`; use `new stdClass` for an empty object there.

## Relations, counts and scopes

```php
$post->bookmarks();                         // MorphMany of Bookmark: bookmarks received
$user->givenBookmarks();                    // MorphMany of Bookmark: bookmarks kept

$post->bookmarks()->count();                // one count query
Post::withCount('bookmarks')->get();        // bookmarks_count
Post::whereBookmarkedBy($user)->paginate(); // posts the user bookmarked
Post::whereNotBookmarkedBy($user)->paginate();
Post::withBookmarkedBy($request->user())->paginate(); // (bool) $post->is_bookmarked, one EXISTS subquery

$user->givenBookmarks()->where('meta->priority', '>=', 3)->get(); // JSON clauses on meta
Post::with('bookmarks.bookmarker')->get();
```

`Pharaonic\Laravel\Bookmarks\Models\Bookmark` has `bookmarker()` and `bookmarkable()` (`MorphTo`), the scopes `whereBookmarker($model)` and `whereBookmarkable($model)` (an unsaved model matches nothing), and the columns `bookmarker_type`, `bookmarker_id`, `bookmarkable_type`, `bookmarkable_id` (ids stored as strings), `meta`, `created_at`, `updated_at`. Cast `is_bookmarked` with `(bool)`: it is `1`/`0` on MySQL, MariaDB and SQLite. Call `withBookmarkedBy()` after `select()`.

## Morph maps and keys

- The type columns store `getMorphClass()`. Register `Relation::morphMap()` (or `enforceMorphMap()`) before storing bookmarks; rows stored with class names aren't rewritten later. Under `enforceMorphMap()`, an unmapped model throws `ClassMorphViolationException` before anything is written.
- Integer, UUID and ULID keys share the table (`varchar(64)`).

## Events

`Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated`, `BookmarkUpdated` and `BookmarkRemoved`, each with public `$bookmark`, `$bookmarker` and `$bookmarkable`, are dispatched only when a call inserted, changed or deleted the row, once the outermost transaction on the bookmark connection commits, and are dropped when it rolls back. Delete cleanups dispatch none, and the `Bookmark` model's `deleting`/`deleted` events don't fire on removal (it is a query delete); `creating`/`updating`/`saving` do fire, and returning `false` from them makes the write throw `RuntimeException`.

```php
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;

Bookmark::withoutBookmarkEvents(fn () => $user->bookmark($post)); // returns the callback's result
config(['pharaonic.bookmarks.events' => false]);                  // all events off
```

`withoutBookmarkEvents()` nests and is decided when the bookmark is written, even if the transaction commits later.

## Deletes

Deleting a model through Eloquent deletes the bookmarks it kept (`CanBookmark`) and received (`HasBookmarks`); a soft delete keeps them, `forceDelete()` deletes them. Query deletes (`Post::where(...)->delete()`), raw SQL and cascades skip the cleanup: delete the matching `Bookmark` rows yourself.

## Concurrency

- The unique index on the pair, not a read, decides: two simultaneous `bookmark()` calls create one row; the last metadata wins, whole.
- Outside a transaction, a deadlock, lock wait timeout or MariaDB snapshot conflict (error 1020) is retried a few times with a short pause; inside your transaction it reaches you as a `QueryException` (1020 with the code `40001`): run `DB::transaction($callback, $attempts)`.
- Under heavy contention on one pair (many requests bookmarking, unbookmarking and toggling it at once) a call can fail after its five runs and throw the last database error; nothing it did is kept, so retry it.
- When the row keeps disappearing under a write, `bookmark()` throws `RuntimeException` rather than report a bookmark that isn't stored.
- Concurrent toggles of one pair never leave two rows, but two toggles at once don't simply cancel out.

## Pitfalls

- `$post->bookmarks->count()` loads every bookmark; use `bookmarks()->count()` or `withCount('bookmarks')`.
- Calling `hasBookmarked()` per row of a list runs one query per row; use `withBookmarkedBy()`.
- Passing partial metadata replaces the whole object.
- Changing `pharaonic.bookmarks.table` after migrating points the package at a table that doesn't exist.
- Assert on exception classes, not messages: messages follow the application's locale.

## Testing

Use your normal database tests (`RefreshDatabase` works: the test's own transaction doesn't hold the events back). Assert state with `hasBookmarked()`, `bookmarkOf()->meta` or `assertDatabaseHas('bookmarks', [...])` with string ids, and events with `Event::fake([BookmarkCreated::class])` and `Event::assertDispatched(BookmarkCreated::class)`. Inside a `DB::transaction()` in the test, the events are dispatched when it commits. Fake only the package's events: a bare `Event::fake()` before the test's connection opens also fakes Laravel's transaction events, and the package then dispatches its events right after each write instead of after the commit (`RefreshDatabase` opens the connection first; otherwise call `DB::connection()` before faking).
