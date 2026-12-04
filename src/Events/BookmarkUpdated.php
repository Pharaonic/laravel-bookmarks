<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Events;

use Illuminate\Database\Eloquent\Model;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;

/**
 * Dispatched once each time this package replaces the metadata of a bookmark with
 * different metadata, once the outermost transaction on the bookmark connection
 * commits (right away outside one). Never for a rolled-back update, with the
 * events setting off, or inside Bookmark::withoutBookmarkEvents().
 */
final class BookmarkUpdated
{
    public function __construct(
        public Bookmark $bookmark,
        public Model $bookmarker,
        public Model $bookmarkable,
    ) {
    }
}
