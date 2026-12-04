<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkRemoved;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkUpdated;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\Post;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\User;

/*
 * An application's tests with RefreshDatabase and Event::fake() see the
 * bookmark events: the transaction RefreshDatabase opened does not hold them.
 */

const REFRESH_DATABASE_BOOKMARK_EVENTS = [BookmarkCreated::class, BookmarkUpdated::class, BookmarkRemoved::class];

test('the test runs inside the transaction refresh database opened', function () {
    $this->assertSame(1, DB::transactionLevel());
});

test('events are dispatched at once outside the tests own transactions', function () {
    Event::fake(REFRESH_DATABASE_BOOKMARK_EVENTS);
    $user = User::create();
    $post = Post::create();

    $user->bookmark($post);
    Event::assertDispatchedTimes(BookmarkCreated::class, 1);

    $user->bookmark($post, ['a' => 1]);
    Event::assertDispatchedTimes(BookmarkUpdated::class, 1);

    $user->unbookmark($post);
    Event::assertDispatchedTimes(BookmarkRemoved::class, 1);

    $user->toggleBookmark($post);
    $user->toggleBookmark($post);
    Event::assertDispatchedTimes(BookmarkCreated::class, 2);
    Event::assertDispatchedTimes(BookmarkRemoved::class, 2);
});

test('events wait for the tests own outermost commit', function () {
    Event::fake(REFRESH_DATABASE_BOOKMARK_EVENTS);
    $user = User::create();

    DB::transaction(function () use ($user) {
        DB::transaction(function () use ($user) {
            $user->bookmark(Post::create());
        });

        Event::assertNotDispatched(BookmarkCreated::class);
    });

    Event::assertDispatchedTimes(BookmarkCreated::class, 1);
    $this->assertSame(1, DB::transactionLevel());
});

test('events are dropped when the tests own transaction rolls back', function () {
    Event::fake(REFRESH_DATABASE_BOOKMARK_EVENTS);
    $user = User::create();
    $post = Post::create();

    try {
        DB::transaction(function () use ($user, $post) {
            $user->bookmark($post);

            throw new RuntimeException('Rolled back.');
        });
    } catch (RuntimeException $exception) {
        $this->assertSame('Rolled back.', $exception->getMessage());
    }

    Event::assertNotDispatched(BookmarkCreated::class);
    $this->assertSame(0, Bookmark::query()->count());

    $user->bookmark($post);
    Event::assertDispatchedTimes(BookmarkCreated::class, 1);
});

test('silenced changes stay silent', function () {
    Event::fake(REFRESH_DATABASE_BOOKMARK_EVENTS);
    $user = User::create();

    Bookmark::withoutBookmarkEvents(function () use ($user) {
        $user->bookmark(Post::create());
    });

    Event::assertNotDispatched(BookmarkCreated::class);
});
