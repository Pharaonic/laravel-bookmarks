## Events

The package dispatches three events, only when a call actually changed the table, and only once that change is committed:

| Event | Dispatched by | Not dispatched |
| --- | --- | --- |
| `Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated` | `bookmark()`, `bookmarkBy()`, `toggleBookmark()` when they insert the bookmark | When the bookmark already existed |
| `Pharaonic\Laravel\Bookmarks\Events\BookmarkUpdated` | `bookmark()`, `bookmarkBy()` when they replace the metadata with different metadata | When the metadata was omitted, `null` or equal; for a direct `$bookmark->save()` |
| `Pharaonic\Laravel\Bookmarks\Events\BookmarkRemoved` | `unbookmark()`, `unbookmarkBy()`, `toggleBookmark()` when they delete the bookmark | When there was none, and for the cleanup on delete |

Each has three public properties: `$bookmark` (the `Bookmark` row, or your configured subclass), `$bookmarker`, and `$bookmarkable`. In `BookmarkUpdated`, `$bookmark->meta` is the new metadata; in `BookmarkRemoved`, `$bookmark` is the deleted row, with `exists` false.

```php title="app/Listeners/ScheduleReminder.php"
namespace App\Listeners;

use App\Jobs\SendReminder;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;

class ScheduleReminder
{
    public function handle(BookmarkCreated $event)
    {
        if ($event->bookmark->meta->get('remind') === true) {
            SendReminder::dispatch($event->bookmark)->delay(now()->addDay());
        }
    }
}
```

Laravel discovers the listener in `app/Listeners` from the `BookmarkCreated` type of its `handle()` method. To register it yourself, add it in a service provider:

```php title="app/Providers/AppServiceProvider.php"
use App\Listeners\ScheduleReminder;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;

public function boot(): void
{
    Event::listen(BookmarkCreated::class, ScheduleReminder::class);
}
```

### When listeners run

Outside a transaction, each write runs in a short transaction of its own, and the event is dispatched right after it commits.

Inside your own database transaction, the event waits for the **outermost** transaction on the bookmark model's connection to commit. A nested `DB::transaction()` that commits is not enough, and a rollback of your transaction (or of the savepoint the change was made in) drops the event, so listeners only ever see bookmarks that are stored:

```php
DB::transaction(function () use ($user, $post) {
    $user->bookmark($post);   // stored, BookmarkCreated not dispatched yet
    // ...
});                           // committed: BookmarkCreated is dispatched now

DB::transaction(function () use ($user, $post) {
    $user->unbookmark($post);
    throw new Exception();    // rolled back: no BookmarkRemoved
});
```

### Events in your tests

Tests that use `RefreshDatabase` (or `DatabaseTransactions`) run inside a transaction that the trait opens and never commits. That transaction does not count: the events are dispatched as if it were not there, so `Event::fake()` sees them right after the call, and a `DB::transaction()` in the test dispatches them when it commits.

```php
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;

class BookmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_bookmarking_dispatches_the_event(): void
    {
        Event::fake([BookmarkCreated::class]);

        $user->bookmark($post);

        Event::assertDispatched(BookmarkCreated::class);
    }
}
```

Fake only the events you assert on, as above. A bare `Event::fake()` also fakes Laravel's own transaction events on any connection opened after it, so the package cannot see transactions begin: it dispatches its events right after each write, before the transaction commits and even when it rolls back. `RefreshDatabase` opens the connection before the test runs. In a test without it, call `DB::connection()` (or run a query) before a bare `Event::fake()`.

### Turning events off

Set `events` to `false` to dispatch none of the three events:

```php title="config/pharaonic/bookmarks.php"
'events' => false,
```

To silence them for some calls only, run those calls inside `Bookmark::withoutBookmarkEvents()`. It returns what the callback returns:

```php
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;

$count = Bookmark::withoutBookmarkEvents(function () use ($user, $posts) {
    foreach ($posts as $post) {
        $user->bookmark($post, ['imported' => true]);
    }

    return $posts->count();
});
```

- Scopes nest, and the previous state comes back even when the callback throws.
- A change made inside the scope stays silent when its transaction commits after the scope ended.
- Only the package's three events are silenced: the `Bookmark` model's own Eloquent events and every other event are dispatched as usual. Eloquent's `Model::withoutEvents()` is a different method, for model events.

### Model events

Inserts and updates go through Eloquent's `save()`, so the `Bookmark` model's own `creating`, `created`, `saving`, `saved`, `updating` and `updated` events fire.

- A listener that returns `false` from `creating`, `updating` or `saving` cancels the write. `bookmark()` and `toggleBookmark()` then throw a `RuntimeException` ("A model event cancelled saving the bookmark…") instead of returning a bookmark that isn't stored, and no package event is dispatched.
- A listener that changes the metadata changes what is stored, and the returned bookmark and the event carry the stored metadata.

The removal deletes the row with a query, so the `Bookmark` model's `deleting` and `deleted` events do not fire. Listen to `BookmarkRemoved` instead.
