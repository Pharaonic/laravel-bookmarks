<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkRemoved;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkUpdated;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\Post;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\User;
use Pharaonic\Laravel\Bookmarks\Tests\TestCase;
use RuntimeException;

class EventsTest extends TestCase
{
    private const EVENTS = [BookmarkCreated::class, BookmarkUpdated::class, BookmarkRemoved::class];

    public function test_created_is_dispatched_once_with_the_bookmark_and_both_models(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();
        $post = Post::create();

        $bookmark = $user->bookmark($post, ['a' => 1]);
        $user->bookmark($post);

        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
        Event::assertDispatched(BookmarkCreated::class, function (BookmarkCreated $event) use ($bookmark, $user, $post) {
            return $event->bookmark->is($bookmark) && $event->bookmarker === $user && $event->bookmarkable === $post
                && $event->bookmark->meta->a === 1;
        });
        Event::assertNotDispatched(BookmarkUpdated::class);
    }

    public function test_updated_is_dispatched_only_for_different_metadata(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->bookmark($post, ['a' => 1, 'b' => 2]);
        Event::fake(self::EVENTS);

        $user->bookmark($post);
        $user->bookmark($post, null);
        $user->bookmark($post, ['b' => 2, 'a' => 1]);
        Event::assertNotDispatched(BookmarkUpdated::class);

        $post->bookmarkBy($user, ['c' => 3]);
        Event::assertDispatchedTimes(BookmarkUpdated::class, 1);
        Event::assertDispatched(BookmarkUpdated::class, function (BookmarkUpdated $event) use ($user, $post) {
            return $event->bookmark->meta->toArray() === ['c' => 3]
                && $event->bookmarker === $user && $event->bookmarkable === $post;
        });
        Event::assertNotDispatched(BookmarkCreated::class);
    }

    public function test_removed_is_dispatched_only_when_a_row_was_deleted(): void
    {
        $user = User::create();
        $post = Post::create();
        Event::fake(self::EVENTS);

        $this->assertFalse($user->unbookmark($post));
        Event::assertNotDispatched(BookmarkRemoved::class);

        $user->bookmark($post);
        $user->unbookmark($post);
        $post->bookmarkBy($user);
        $post->unbookmarkBy($user);
        $user->toggleBookmark($post);
        $user->toggleBookmark($post);

        Event::assertDispatchedTimes(BookmarkCreated::class, 3);
        Event::assertDispatchedTimes(BookmarkRemoved::class, 3);
        Event::assertDispatched(BookmarkRemoved::class, function (BookmarkRemoved $event) use ($user, $post) {
            return ! $event->bookmark->exists && $event->bookmarker === $user && $event->bookmarkable === $post;
        });
    }

    public function test_cleanup_on_delete_dispatches_no_removed_event(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->bookmark($post);
        Event::fake(self::EVENTS);

        $post->delete();

        $this->assertSame(0, Bookmark::query()->count());
        Event::assertNotDispatched(BookmarkRemoved::class);
    }

    public function test_a_cancelled_insert_throws_and_dispatches_nothing(): void
    {
        Bookmark::creating(function () {
            return false;
        });
        Event::fake(self::EVENTS);
        $user = User::create();
        $post = Post::create();

        foreach ([fn () => $user->bookmark($post), fn () => $user->toggleBookmark($post)] as $write) {
            try {
                $write();
                $this->fail('A cancelled insert returned a bookmark.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('cancelled saving the bookmark, so it was not created', $exception->getMessage());
            }
        }

        $this->assertSame(0, Bookmark::query()->count());
        Event::assertNotDispatched(BookmarkCreated::class);
    }

    public function test_a_cancelled_update_throws_keeps_the_row_and_dispatches_nothing(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->bookmark($post, ['a' => 1]);
        Bookmark::updating(function () {
            return false;
        });
        Event::fake(self::EVENTS);

        try {
            $user->bookmark($post, ['a' => 2]);
            $this->fail('A cancelled update returned a bookmark.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('so it was not updated', $exception->getMessage());
        }

        $this->assertSame(['a' => 1], $user->bookmarkOf($post)?->meta->toArray());
        Event::assertNotDispatched(BookmarkUpdated::class);
    }

    public function test_metadata_a_model_event_changes_is_what_is_returned_and_dispatched(): void
    {
        Bookmark::saving(function (Bookmark $bookmark) {
            $bookmark->meta = ['seen' => true] + $bookmark->meta->toArray();
        });
        Event::fake(self::EVENTS);
        $user = User::create();
        $post = Post::create();

        $bookmark = $user->bookmark($post, ['a' => 1]);

        $this->assertEquals(['seen' => true, 'a' => 1], $bookmark->meta->toArray());
        $this->assertSame(json_encode($bookmark->meta), json_encode($user->bookmarkOf($post)?->meta));
        Event::assertDispatched(BookmarkCreated::class, function (BookmarkCreated $event) {
            return $event->bookmark->meta->seen === true;
        });
    }

    public function test_a_model_event_that_restores_the_stored_metadata_dispatches_no_update(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->bookmark($post, ['a' => 1]);
        Bookmark::saving(function (Bookmark $bookmark) {
            $bookmark->meta = ['a' => 1];
        });
        Event::fake(self::EVENTS);

        $this->assertSame(['a' => 1], $user->bookmark($post, ['a' => 2])->meta->toArray());

        Event::assertNotDispatched(BookmarkUpdated::class);
    }

    public function test_inside_a_transaction_events_wait_for_the_outermost_commit(): void
    {
        $user = User::create();
        $post = Post::create();
        $levels = [];
        Event::listen(BookmarkCreated::class, function () use (&$levels) {
            $levels[] = DB::transactionLevel();
        });

        DB::transaction(function () use ($user, $post, &$levels) {
            DB::transaction(function () use ($user, $post) {
                $user->bookmark($post);
            });

            $this->assertSame([], $levels, 'An inner commit dispatched the event.');
        });
        $user->unbookmark($post);
        $user->bookmark($post);

        $this->assertSame([0, 0], $levels);
    }

    public function test_a_rolled_back_transaction_dispatches_nothing(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->bookmark($post, ['a' => 1]);
        Event::fake(self::EVENTS);

        DB::beginTransaction();
        $user->bookmark($post, ['a' => 2]);
        $user->bookmark(Post::create());
        $user->unbookmark($post);
        DB::rollBack();

        $this->assertSame(['a' => 1], $user->bookmarkOf($post)?->meta->toArray());
        Event::assertNotDispatched(BookmarkCreated::class);
        Event::assertNotDispatched(BookmarkUpdated::class);
        Event::assertNotDispatched(BookmarkRemoved::class);
    }

    public function test_an_inner_commit_followed_by_an_outer_rollback_dispatches_nothing(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();
        $post = Post::create();

        DB::beginTransaction();
        DB::transaction(function () use ($user, $post) {
            $user->bookmark($post);
        });
        DB::rollBack();

        $this->assertFalse($user->hasBookmarked($post));
        Event::assertNotDispatched(BookmarkCreated::class);

        // A later, unrelated commit does not release the dropped event.
        DB::transaction(function () use ($user) {
            $user->bookmark(Post::create());
        });
        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
    }

    public function test_a_rolled_back_savepoint_drops_only_its_own_events(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();
        $kept = Post::create();
        $dropped = Post::create();

        DB::transaction(function () use ($user, $kept, $dropped) {
            $user->bookmark($kept);

            try {
                DB::transaction(function () use ($user, $dropped) {
                    $user->bookmark($dropped);

                    throw new RuntimeException('roll the savepoint back');
                });
            } catch (RuntimeException $exception) {
                $this->assertSame('roll the savepoint back', $exception->getMessage());
            }
        });

        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
        Event::assertDispatched(BookmarkCreated::class, function (BookmarkCreated $event) use ($kept) {
            return $event->bookmarkable === $kept;
        });
    }

    public function test_the_events_setting_turns_every_event_off(): void
    {
        config(['pharaonic.bookmarks.events' => false]);
        Event::fake(self::EVENTS);
        $user = User::create();
        $post = Post::create();

        $user->bookmark($post);
        $user->bookmark($post, ['a' => 1]);
        $user->toggleBookmark($post);
        $user->bookmark($post);
        $user->unbookmark($post);

        $this->assertFalse($user->hasBookmarked($post));
        Event::assertNotDispatched(BookmarkCreated::class);
        Event::assertNotDispatched(BookmarkUpdated::class);
        Event::assertNotDispatched(BookmarkRemoved::class);
    }

    public function test_without_bookmark_events_suppresses_nested_scopes_and_returns_the_result(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();
        $first = Post::create();
        $second = Post::create();
        $third = Post::create();

        $result = Bookmark::withoutBookmarkEvents(function () use ($user, $first, $second) {
            $user->bookmark($first);

            Bookmark::withoutBookmarkEvents(function () use ($user, $second) {
                $user->bookmark($second);
            });

            $user->unbookmark($first);

            return 'done';
        });
        $user->bookmark($third);

        $this->assertSame('done', $result);
        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
        Event::assertDispatched(BookmarkCreated::class, function (BookmarkCreated $event) use ($third) {
            return $event->bookmarkable === $third;
        });
        Event::assertNotDispatched(BookmarkRemoved::class);
    }

    public function test_without_bookmark_events_restores_the_previous_state_when_the_callback_throws(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();
        $post = Post::create();

        try {
            Bookmark::withoutBookmarkEvents(function () use ($user) {
                $user->bookmark(Post::create());

                throw new RuntimeException('failed');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('failed', $exception->getMessage());
        }

        $user->bookmark($post);

        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
    }

    public function test_a_change_made_while_suppressed_stays_silent_when_its_transaction_commits_later(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();
        $silent = Post::create();
        $loud = Post::create();

        DB::transaction(function () use ($user, $silent, $loud) {
            Bookmark::withoutBookmarkEvents(function () use ($user, $silent) {
                $user->bookmark($silent);
            });

            $user->bookmark($loud);
        });

        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
        Event::assertDispatched(BookmarkCreated::class, function (BookmarkCreated $event) use ($loud) {
            return $event->bookmarkable === $loud;
        });
    }

    public function test_suppression_does_not_affect_model_events_or_other_events(): void
    {
        $user = User::create();
        $post = Post::create();
        $seen = [];
        Bookmark::created(function () use (&$seen) {
            $seen[] = 'eloquent created';
        });
        Event::listen('audit.other', function () use (&$seen) {
            $seen[] = 'other';
        });

        Bookmark::withoutBookmarkEvents(function () use ($user, $post) {
            $user->bookmark($post);
            Event::dispatch('audit.other');
        });

        $this->assertSame(['eloquent created', 'other'], $seen);
    }

    public function test_consecutive_operations_do_not_inherit_pending_or_suppressed_state(): void
    {
        Event::fake(self::EVENTS);
        $user = User::create();

        for ($i = 0; $i < 3; $i++) {
            $post = Post::create();

            DB::beginTransaction();
            $user->bookmark($post);
            DB::rollBack();

            Bookmark::withoutBookmarkEvents(function () use ($user) {
                $user->bookmark(Post::create());
            });

            $user->bookmark($post);
        }

        Event::assertDispatchedTimes(BookmarkCreated::class, 3);
    }
}
