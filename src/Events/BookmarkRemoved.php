<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Events;

use Illuminate\Database\Eloquent\Model;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;

/**
 * Dispatched once for each bookmark this package deletes through unbookmark(),
 * unbookmarkBy() or toggleBookmark(), once the outermost transaction on the
 * bookmark connection commits (right away outside one). Never for cleanup on
 * delete, a rolled-back delete, with the events setting off, or inside
 * Bookmark::withoutBookmarkEvents().
 */
final class BookmarkRemoved
{
    public function __construct(
        public Bookmark $bookmark,
        public Model $bookmarker,
        public Model $bookmarkable,
    ) {
    }
}
