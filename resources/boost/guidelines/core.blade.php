## Laravel Bookmarks (pharaonic/laravel-bookmarks)

Polymorphic bookmarks between any two Eloquent models, each holding a JSON object of metadata, one row per bookmarker and bookmarkable pair, enforced by a unique index. With Boost 2 (Laravel 11.45.3+), the `bookmarks-development` skill covers the full API, metadata rules, events, concurrency and testing; Boost 1 on Laravel 10 installs this guideline only.

### Conventions

- Add `Pharaonic\Laravel\Bookmarks\Concerns\CanBookmark` to the model that bookmarks and `Pharaonic\Laravel\Bookmarks\Concerns\HasBookmarks` to the model that is bookmarked; a model can use both. Run `php artisan migrate` for the `bookmarks` table. Both models must be saved before writing.
- `bookmark($post, $meta)` creates the bookmark or replaces its **whole** metadata (never a merge) and returns the stored `Bookmark`; `bookmark($post)` keeps the metadata; `[]` empties it. Metadata equal to the stored one writes nothing.
- `unbookmark()` returns whether this call removed the row; `toggleBookmark()` returns the new bookmark or `null`. Prefer `bookmark()` / `unbookmark()` with the state the user wants over `toggleBookmark()`.
- `$bookmark->meta` is an immutable `Pharaonic\Laravel\Bookmarks\ValueObjects\BookmarkMeta`: read keys as properties or with `get()` / `has()`. To change one key, pass the whole object back.
- Count, filter and flag in SQL (`bookmarks()->count()`, `withCount('bookmarks')`, `whereBookmarkedBy($user)`, `withBookmarkedBy($user)`), never `$post->bookmarks->count()`.
- `BookmarkCreated`, `BookmarkUpdated` and `BookmarkRemoved` are dispatched after the outermost transaction commits and dropped on rollback. Turn them off with `pharaonic.bookmarks.events`, or for some calls with `Bookmark::withoutBookmarkEvents()`.

### Main features

@verbatim
<code-snippet name="Bookmark with metadata" lang="php">
use Pharaonic\Laravel\Bookmarks\Concerns\CanBookmark;
use Pharaonic\Laravel\Bookmarks\Concerns\HasBookmarks;

class User extends Authenticatable { use CanBookmark; }
class Post extends Model { use HasBookmarks; }

$bookmark = $user->bookmark($post, ['note' => 'Read later', 'priority' => 5]);
$bookmark->meta->note;             // "Read later"
$user->bookmark($post);            // keeps the metadata
$user->hasBookmarked($post);       // true
$user->unbookmark($post);          // true: this call removed it
</code-snippet>
@endverbatim

@verbatim
<code-snippet name="Lists, counts and filters in SQL" lang="php">
$posts = Post::withBookmarkedBy($request->user())  // adds is_bookmarked
    ->withCount('bookmarks')
    ->latest()
    ->paginate();

Post::whereBookmarkedBy($user)->latest()->get();
$user->givenBookmarks()->where('meta->priority', '>=', 3)->with('bookmarkable')->get();
</code-snippet>
@endverbatim
