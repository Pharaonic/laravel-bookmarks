<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Events;

use Illuminate\Database\Eloquent\Model;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;

/**
 * Dispatched once for each bookmark that bookmark(), bookmarkBy() or toggleBookmark()
 * inserts, once the outermost transaction on the bookmark connection commits
 * (right away outside one). Never for a rolled-back insert, with the events
 * setting off, or inside Bookmark::withoutBookmarkEvents().
 */
final class BookmarkCreated
{
    public function __construct(
        public Bookmark $bookmark,
        public Model $bookmarker,
        public Model $bookmarkable,
    ) {
    }
}
