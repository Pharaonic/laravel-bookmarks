<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Tests\RefreshDatabase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkRemoved;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkUpdated;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\Post;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\User;
use Pharaonic\Laravel\Bookmarks\Tests\RefreshDatabaseTestCase;
use RuntimeException;

/**
 * An application's tests with RefreshDatabase and Event::fake() see the
 * bookmark events: the transaction RefreshDatabase opened does not hold them.
 */
class RefreshDatabaseTest extends RefreshDatabaseTestCase
{
    private const EVENTS = [BookmarkCreated::class, BookmarkUpdated::class, BookmarkRemoved::class];

    public function test_the_test_runs_inside_the_transaction_refresh_database_opened(): void
    {
        $this->assertSame(1, DB::transactionLevel());
    }

    public function test_events_are_dispatched_at_once_outside_the_tests_own_transactions(): void
    {
        Event::fake(self::EVENTS);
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
    }

    public function test_events_wait_for_the_tests_own_outermost_commit(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();

        DB::transaction(function () use ($user) {
            DB::transaction(function () use ($user) {
                $user->bookmark(Post::create());
            });

            Event::assertNotDispatched(BookmarkCreated::class);
        });

        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
        $this->assertSame(1, DB::transactionLevel());
    }

    public function test_events_are_dropped_when_the_tests_own_transaction_rolls_back(): void
    {
        Event::fake(self::EVENTS);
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
    }

    public function test_silenced_changes_stay_silent(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();

        Bookmark::withoutBookmarkEvents(function () use ($user) {
            $user->bookmark(Post::create());
        });

        Event::assertNotDispatched(BookmarkCreated::class);
    }
}
