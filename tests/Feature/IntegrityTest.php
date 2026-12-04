<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Tests\Feature;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkRemoved;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkUpdated;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;
use Pharaonic\Laravel\Bookmarks\Support\BookmarkManager;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\Post;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\User;
use Pharaonic\Laravel\Bookmarks\Tests\TestCase;
use RuntimeException;
use stdClass;

class IntegrityTest extends TestCase
{
    public function test_a_bookmark_another_connection_wrote_gets_the_new_metadata(): void
    {
        $this->useSharedDatabase();
        $user = User::create();
        $post = Post::create();
        $this->insertFromAnotherConnection($user, $post, '{"from":"other"}');

        Event::fake([BookmarkCreated::class, BookmarkUpdated::class]);

        $bookmark = $user->bookmark($post, ['from' => 'this']);

        $this->assertSame(['from' => 'this'], $bookmark->meta->toArray());
        $this->assertSame(1, Bookmark::query()->count());
        Event::assertNotDispatched(BookmarkCreated::class);
        Event::assertDispatchedTimes(BookmarkUpdated::class, 1);
    }

    public function test_a_unique_violation_on_insert_replaces_the_metadata_of_the_winning_row(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite lets one connection write at a time.');
        }

        $user = User::create();
        $post = Post::create();
        $attempts = new stdClass;
        $attempts->count = 0;

        // Another request commits the pair between this call's read and its insert.
        Bookmark::creating(function () use ($attempts, $user, $post) {
            if ($attempts->count++ === 0) {
                $this->insertFromAnotherConnection($user, $post, '{"winner":true}');
            }
        });
        Event::fake([BookmarkCreated::class, BookmarkUpdated::class]);
        $commits = $this->countOutermostCommits();

        $bookmark = $user->bookmark($post, ['loser' => true]);

        $this->assertSame(1, $attempts->count);
        $this->assertSame(['loser' => true], $bookmark->meta->toArray());
        $this->assertSame(['loser' => true], $user->bookmarkOf($post)?->meta->toArray());
        $this->assertSame(1, Bookmark::query()->count());
        Event::assertNotDispatched(BookmarkCreated::class);
        Event::assertDispatchedTimes(BookmarkUpdated::class, 1);

        // The refused insert's transaction ended, and the row was locked and
        // updated in a new one, so no shared lock was held while waiting.
        $this->assertSame(2, $commits->count);
    }

    public function test_a_toggle_refused_by_the_pair_index_removes_the_row_in_a_new_transaction(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite lets one connection write at a time.');
        }

        $user = User::create();
        $post = Post::create();
        $attempts = new stdClass;
        $attempts->count = 0;

        // Another request commits the pair just before this call's insert.
        Bookmark::creating(function () use ($attempts, $user, $post) {
            if ($attempts->count++ === 0) {
                $this->insertFromAnotherConnection($user, $post, '{"winner":true}');
            }
        });
        Event::fake([BookmarkCreated::class, BookmarkRemoved::class]);
        $commits = $this->countOutermostCommits();

        $this->assertNull($user->toggleBookmark($post));

        $this->assertSame(1, $attempts->count);
        $this->assertSame(0, Bookmark::query()->count());
        $this->assertSame(2, $commits->count);
        Event::assertNotDispatched(BookmarkCreated::class);
        Event::assertDispatchedTimes(BookmarkRemoved::class, 1);
    }

    public function test_a_toggle_refused_inside_the_callers_transaction_removes_the_row_there(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->bookmark($post);
        Event::fake([BookmarkRemoved::class]);
        $commits = $this->countOutermostCommits();

        DB::transaction(function () use ($user, $post) {
            $this->assertNull($user->toggleBookmark($post));
        });

        $this->assertSame(0, Bookmark::query()->count());
        $this->assertSame(1, $commits->count);
        Event::assertDispatchedTimes(BookmarkRemoved::class, 1);
    }

    public function test_a_bookmark_committed_during_the_callers_transaction_is_found_not_thrown(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite lets one connection write at a time.');
        }

        $user = User::create();
        $post = Post::create();

        if ($this->usesSnapshotIsolation()) {
            $this->markTestSkipped('MariaDB snapshot isolation refuses the row instead: see the next test.');
        }

        DB::transaction(function () use ($user, $post) {
            // MySQL (REPEATABLE READ) takes the transaction's snapshot at its first read.
            $this->assertFalse($user->hasBookmarked($post));

            $this->insertFromAnotherConnection($user, $post, '{"from":"other"}');

            $this->assertSame(['from' => 'this'], $user->bookmark($post, ['from' => 'this'])->meta->toArray());
            $this->assertNull($user->toggleBookmark($post));
        });

        $this->assertFalse($user->hasBookmarked($post));
        $this->assertSame(0, Bookmark::query()->count());
    }

    public function test_a_snapshot_conflict_in_the_callers_transaction_is_a_serialization_failure_for_the_caller(): void
    {
        if (! $this->usesSnapshotIsolation()) {
            $this->markTestSkipped('Needs MariaDB 11.6+ with innodb_snapshot_isolation.');
        }

        $user = User::create();
        $post = Post::create();

        try {
            DB::transaction(function () use ($user, $post) {
                $this->assertFalse($user->hasBookmarked($post));
                $this->insertFromAnotherConnection($user, $post, '{"from":"other"}');
                $user->bookmark($post, ['from' => 'this']);
            });
            $this->fail('The snapshot conflict was swallowed.');
        } catch (QueryException $exception) {
            $this->assertSame('40001', $exception->getCode());
            $this->assertSame(1020, $exception->errorInfo[1] ?? null);
        }

        // The caller's transaction ended cleanly, so the connection works and a retry finds the row.
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(['from' => 'this'], $user->bookmark($post, ['from' => 'this'])->meta->toArray());
        $this->assertSame(1, Bookmark::query()->count());
    }

    public function test_a_violation_of_another_unique_index_is_not_swallowed(): void
    {
        Schema::table('bookmarks', function (Blueprint $table) {
            $table->unique(['bookmarker_type', 'bookmarker_id'], 'bookmarks_one_per_bookmarker');
        });

        $user = User::create();
        $user->bookmark(Post::create());

        foreach ([fn () => $user->bookmark(Post::create()), fn () => $user->toggleBookmark(Post::create())] as $write) {
            try {
                $write();
                $this->fail('Another unique index violation was swallowed.');
            } catch (QueryException $exception) {
                $this->assertTrue(BookmarkManager::isUniqueViolation($exception));
            }
        }

        $this->assertSame(1, Bookmark::query()->count());
    }

    public function test_other_database_errors_are_not_swallowed(): void
    {
        $user = User::create();
        $post = Post::create();
        Schema::drop('bookmarks');

        foreach (['bookmark', 'unbookmark', 'hasBookmarked', 'bookmarkOf', 'toggleBookmark'] as $method) {
            try {
                $user->{$method}($post);
                $this->fail("{$method}() hid a missing table.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('bookmarks', $exception->getMessage());
            }
        }
    }

    public function test_an_existing_pair_leaves_the_callers_transaction_usable(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->bookmark($post);

        DB::transaction(function () use ($user, $post) {
            $this->assertSame(['a' => 1], $user->bookmark($post, ['a' => 1])->meta->toArray());
            $this->assertNull($user->toggleBookmark($post));
            $this->assertInstanceOf(Bookmark::class, $user->toggleBookmark($post, ['b' => 2]));
            $this->assertSame(1, Post::query()->count());
        });

        $this->assertSame(['b' => 2], $user->bookmarkOf($post)?->meta->toArray());
    }

    public function test_a_rolled_back_transaction_rolls_the_bookmark_back(): void
    {
        $user = User::create();
        $post = Post::create();
        $user->bookmark($post, ['a' => 1]);

        DB::beginTransaction();
        $user->bookmark($post, ['a' => 2]);
        $user->bookmark(Post::create());
        DB::rollBack();

        $this->assertSame(['a' => 1], $user->bookmarkOf($post)?->meta->toArray());
        $this->assertSame(1, Bookmark::query()->count());
    }

    public function test_a_deadlock_outside_a_transaction_is_retried_with_one_event(): void
    {
        $attempts = $this->deadlockOnCreating(1);
        Event::fake([BookmarkCreated::class]);

        User::create()->bookmark(Post::create());

        $this->assertSame(2, $attempts->count);
        $this->assertSame(1, Bookmark::query()->count());
        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
    }

    public function test_a_deadlock_that_keeps_happening_is_thrown(): void
    {
        $attempts = $this->deadlockOnCreating(PHP_INT_MAX);
        $user = User::create();
        $post = Post::create();

        try {
            $user->bookmark($post);
            $this->fail('The deadlock was swallowed.');
        } catch (PDOException $exception) {
            // Laravel 8.x+ rethrows it as DeadlockException.
            $this->assertStringContainsString('Deadlock found', $exception->getMessage());
        }

        $this->assertSame(5, $attempts->count);
        $this->assertSame(0, Bookmark::query()->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_deadlock_inside_a_transaction_is_left_to_the_caller(): void
    {
        $attempts = $this->deadlockOnCreating(1);
        $user = User::create();
        $post = Post::create();

        DB::beginTransaction();

        try {
            $user->bookmark($post);
            $this->fail('The deadlock was retried inside the caller\'s transaction.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('Deadlock found', $exception->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(1, $attempts->count);
    }

    public function test_a_snapshot_conflict_outside_a_transaction_is_retried_with_one_event(): void
    {
        $attempts = $this->snapshotConflictOnCreating(1);
        Event::fake([BookmarkCreated::class]);

        User::create()->bookmark(Post::create());

        $this->assertSame(2, $attempts->count);
        $this->assertSame(1, Bookmark::query()->count());
        $this->assertSame(0, DB::transactionLevel());
        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
    }

    public function test_a_snapshot_conflict_that_keeps_happening_is_thrown_as_a_serialization_failure(): void
    {
        $attempts = $this->snapshotConflictOnCreating(PHP_INT_MAX);

        try {
            User::create()->bookmark(Post::create());
            $this->fail('The snapshot conflict was swallowed.');
        } catch (QueryException $exception) {
            $this->assertSame('40001', $exception->getCode());
            $this->assertSame(1020, $exception->errorInfo[1] ?? null);
            $this->assertStringContainsString('Record has changed since last read', $exception->getMessage());
        }

        $this->assertSame(5, $attempts->count);
        $this->assertSame(0, Bookmark::query()->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_snapshot_conflict_inside_a_transaction_is_left_to_the_caller(): void
    {
        $attempts = $this->snapshotConflictOnCreating(1);
        $user = User::create();

        DB::beginTransaction();

        try {
            $user->bookmark(Post::create());
            $this->fail('The snapshot conflict was retried inside the caller\'s transaction.');
        } catch (QueryException $exception) {
            $this->assertSame('40001', $exception->getCode());
            $this->assertSame(1, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(1, $attempts->count);
    }

    public function test_only_error_1020_becomes_a_serialization_failure(): void
    {
        $other = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
        $other->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
        $exception = new QueryException('select 1', [], $other);

        $this->assertSame($exception, BookmarkManager::asSerializationFailure($exception));
    }

    public function test_a_lock_wait_timeout_outside_a_transaction_is_retried(): void
    {
        $attempts = $this->failOnCreating(2, 'HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction');
        Event::fake([BookmarkCreated::class]);

        User::create()->bookmark(Post::create());

        $this->assertSame(3, $attempts->count);
        $this->assertSame(1, Bookmark::query()->count());
        Event::assertDispatchedTimes(BookmarkCreated::class, 1);
    }

    public function test_an_error_is_retried_from_the_driver_error_never_from_the_message(): void
    {
        // The message reads like a deadlock (a stored value can put that text in
        // the bindings), but the driver reports another error: not retried.
        $attempts = $this->failOnCreating(1, '23000', 1048, 'Deadlock found when trying to get lock; try restarting transaction');

        try {
            User::create()->bookmark(Post::create());
            $this->fail('The error was swallowed.');
        } catch (QueryException $exception) {
            $this->assertSame(1048, $exception->errorInfo[1] ?? null);
        }

        $this->assertSame(1, $attempts->count);
        $this->assertSame(0, Bookmark::query()->count());
    }

    /**
     * @return array<string, array{0: string, 1: int|string|null, 2: bool}>
     */
    public function concurrencyErrors(): array
    {
        return [
            'serialization failure' => ['40001', 1213, true],
            'postgresql deadlock' => ['40P01', 7, true],
            'mysql deadlock, another sqlstate' => ['HY000', 1213, true],
            'lock wait timeout' => ['HY000', 1205, true],
            'mariadb snapshot conflict' => ['HY000', 1020, true],
            'mariadb snapshot conflict, string code' => ['HY000', '1020', true],
            'sqlite busy' => ['HY000', 5, true],
            'sqlite locked' => ['HY000', 6, true],
            'duplicate entry' => ['23000', 1062, false],
            'missing table' => ['42S02', 1146, false],
            'no driver code' => ['HY000', null, false],
        ];
    }

    /**
     * @dataProvider concurrencyErrors
     *
     * @param  int|string|null  $code
     */
    public function test_concurrency_errors_are_recognized_from_error_info($sqlState, $code, bool $expected): void
    {
        $pdo = new PDOException('SQLSTATE['.$sqlState.']: Deadlock found when trying to get lock');
        $pdo->errorInfo = [$sqlState, $code, 'driver message'];
        $exception = new QueryException('select 1', [], $pdo);

        $this->assertSame($expected, BookmarkManager::isConcurrencyError($exception));
        $this->assertSame($expected, BookmarkManager::isConcurrencyError(new PDOException('wrapped', 0, $exception)));
    }

    public function test_an_exception_without_a_query_exception_is_no_concurrency_error(): void
    {
        $this->assertFalse(BookmarkManager::isConcurrencyError(new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock')));
    }

    public function test_a_pair_that_keeps_vanishing_after_a_unique_violation_is_thrown_not_looped(): void
    {
        $attempts = $this->violateOnCreating(
            'UNIQUE constraint failed: bookmarks.bookmarkable_type, bookmarks.bookmarkable_id, bookmarks.bookmarker_type, bookmarks.bookmarker_id'
        );

        try {
            User::create()->bookmark(Post::create());
            $this->fail('A pair that kept vanishing was reported as bookmarked.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('deleted while it was being written, 5 times in a row', $exception->getMessage());
        }

        // Five runs. Outside SQLite, every other one is a locking read that
        // misses the pair and ends its transaction instead of inserting.
        $this->assertSame(DB::connection()->getDriverName() === 'sqlite' ? 5 : 3, $attempts->count);
        $this->assertSame(0, Bookmark::query()->count());
    }

    public function test_a_toggle_whose_pair_vanished_reports_no_bookmark(): void
    {
        $this->violateOnCreating('duplicate key value violates unique constraint "bookmarks_unique_pair"', '23505');

        $this->assertNull(User::create()->toggleBookmark(Post::create()));
        $this->assertSame(0, Bookmark::query()->count());
    }

    public function test_another_unique_violation_is_thrown_at_once(): void
    {
        $attempts = $this->violateOnCreating('duplicate key value violates unique constraint "bookmarks_other_unique"', '23505');

        foreach ([fn () => User::create()->bookmark(Post::create()), fn () => User::create()->toggleBookmark(Post::create())] as $write) {
            try {
                $write();
                $this->fail('Another unique index violation was swallowed.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('bookmarks_other_unique', $exception->getMessage());
            }
        }

        $this->assertSame(2, $attempts->count);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: bool}>
     */
    public function pairViolations(): array
    {
        return [
            'mysql 5.7 and mariadb pair' => ['23000', "Duplicate entry 'x' for key 'bookmarks_unique_pair'", 1062, true],
            'mysql pair' => ['23000', "Duplicate entry 'x' for key 'bookmarks.bookmarks_unique_pair'", 1062, true],
            'mysql other' => ['23000', "Duplicate entry 'x' for key 'bookmarks.bookmarks_slug_unique'", 1062, false],
            'mysql, a value quoting the index' => ['23000', "Duplicate entry 'x' for key 'bookmarks_unique_pair'-1' for key 'bookmarks.bookmarks_slug_unique'", 1062, false],
            'mysql, a longer index name' => ['23000', "Duplicate entry 'x' for key 'old_bookmarks_unique_pair'", 1062, false],
            'pgsql pair' => ['23505', "ERROR:  duplicate key value violates unique constraint \"bookmarks_unique_pair\"\nDETAIL:  Key (bookmarkable_type)=(x) already exists.", 7, true],
            'pgsql other' => ['23505', 'ERROR:  duplicate key value violates unique constraint "bookmarks_slug_unique"', 7, false],
            'pgsql, a value quoting the index' => ['23505', "ERROR:  duplicate key value violates unique constraint \"bookmarks_slug_unique\"\nDETAIL:  Key (slug)=(constraint \"bookmarks_unique_pair\") already exists.", 7, false],
            'sqlsrv pair' => ['23000', "[Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Cannot insert duplicate key row in object 'dbo.bookmarks' with unique index 'bookmarks_unique_pair'. The duplicate key value is (x).", 2601, true],
            'sqlsrv, a value quoting the index' => ['23000', "[Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Cannot insert duplicate key row in object 'dbo.bookmarks' with unique index 'bookmarks_slug_unique'. The duplicate key value is (with unique index 'bookmarks_unique_pair'.).", 2601, false],
            'sqlite pair' => ['23000', 'UNIQUE constraint failed: bookmarks.bookmarkable_type, bookmarks.bookmarkable_id, bookmarks.bookmarker_type, bookmarks.bookmarker_id', 19, true],
            'sqlite pair, extended code' => ['23000', 'UNIQUE constraint failed: bookmarks.bookmarkable_type, bookmarks.bookmarkable_id, bookmarks.bookmarker_type, bookmarks.bookmarker_id', 2067, true],
            'sqlite other' => ['23000', 'UNIQUE constraint failed: bookmarks.slug', 19, false],
            'not unique' => ['23000', 'NOT NULL constraint failed: bookmarks.meta', 19, false],
            'not unique, naming the index' => ['23000', "Column 'bookmarks_unique_pair' cannot be null", 1048, false],
        ];
    }

    /**
     * @dataProvider pairViolations
     */
    public function test_only_the_pair_index_is_recognized(string $sqlState, string $message, int $code, bool $pair): void
    {
        $pdo = new PDOException('SQLSTATE['.$sqlState.']: '.$message);
        $pdo->errorInfo = [$sqlState, $code, $message];

        $this->assertSame($pair, BookmarkManager::isPairViolation(new QueryException('insert ...', [], $pdo), new Bookmark));
    }

    public function test_bindings_never_make_another_error_a_pair_violation(): void
    {
        // Laravel appends the statement with its bindings to the message.
        $pdo = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'meta' cannot be null");
        $pdo->errorInfo = ['23000', 1048, "Column 'meta' cannot be null"];
        $exception = new QueryException('insert into "bookmarks" values (?)', [
            "UNIQUE constraint failed: bookmarks.bookmarkable_type, bookmarks.bookmarkable_id, bookmarks.bookmarker_type, bookmarks.bookmarker_id' for key 'bookmarks_unique_pair'",
        ], $pdo);

        $this->assertStringContainsString('bookmarks_unique_pair', $exception->getMessage());
        $this->assertFalse(BookmarkManager::isUniqueViolation($exception));
        $this->assertFalse(BookmarkManager::isPairViolation($exception, new Bookmark));
    }

    public function test_bindings_never_make_another_error_a_snapshot_conflict(): void
    {
        $pdo = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
        $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
        $exception = new QueryException('select 1', ["1020 Record has changed since last read in table 'bookmarks'"], $pdo);

        $this->assertSame($exception, BookmarkManager::asSerializationFailure($exception));
    }

    public function test_a_stored_type_quoting_the_pair_index_never_hides_another_unique_index(): void
    {
        // A type that holds both the text SQLite names the pair's index with and
        // the index name itself: classified from the message, the violation of
        // another index would read as the pair's own, and be retried as a vanished row.
        $type = "UNIQUE constraint failed: bookmarks.bookmarkable_type, bookmarks.bookmarkable_id, bookmarks.bookmarker_type, bookmarks.bookmarker_id' for key 'bookmarks_unique_pair";
        Relation::morphMap([$type => User::class]);

        Schema::table('bookmarks', function (Blueprint $table) {
            $table->unique(['bookmarker_type', 'bookmarker_id'], 'bookmarks_one_per_bookmarker');
        });

        $user = User::create();
        $user->bookmark(Post::create());

        foreach ([fn () => $user->bookmark(Post::create()), fn () => $user->toggleBookmark(Post::create())] as $write) {
            try {
                $write();
                $this->fail('Another unique index violation was swallowed.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('bookmarks_unique_pair', $exception->getMessage());
                $this->assertTrue(BookmarkManager::isUniqueViolation($exception));
                $this->assertFalse(BookmarkManager::isPairViolation($exception, new Bookmark));
            }
        }

        $this->assertSame(1, Bookmark::query()->count());
        $this->assertSame($type, Bookmark::query()->value('bookmarker_type'));
    }

    /**
     * Make every insert of a bookmark fail with the unique violation.
     */
    private function violateOnCreating(string $message, string $sqlState = '23000'): stdClass
    {
        $attempts = new stdClass;
        $attempts->count = 0;

        Bookmark::creating(function () use ($attempts, $message, $sqlState) {
            $attempts->count++;
            $pdo = new PDOException('SQLSTATE['.$sqlState.']: Integrity constraint violation: '.$message);
            $pdo->errorInfo = [$sqlState, $sqlState === '23505' ? 7 : 19, $sqlState === '23505' ? 'ERROR:  '.$message : $message];

            throw new QueryException('insert into "bookmarks" ...', [], $pdo);
        });

        return $attempts;
    }

    /**
     * Make the first $times inserts of a bookmark fail with the driver error.
     *
     * @param  int|string  $code
     */
    private function failOnCreating(int $times, string $sqlState, $code, string $message): stdClass
    {
        $attempts = new stdClass;
        $attempts->count = 0;

        Bookmark::creating(function () use ($attempts, $times, $sqlState, $code, $message) {
            if (++$attempts->count > $times) {
                return;
            }

            $pdo = new PDOException('SQLSTATE['.$sqlState.']: General error: '.$code.' '.$message);
            $pdo->errorInfo = [$sqlState, $code, $message];

            throw new QueryException('insert into `bookmarks` ...', [], $pdo);
        });

        return $attempts;
    }

    /**
     * Count the commits of outermost transactions on the default connection.
     */
    private function countOutermostCommits(): stdClass
    {
        $commits = new stdClass;
        $commits->count = 0;

        $dispatcher = DB::connection()->getEventDispatcher();
        $this->assertNotNull($dispatcher);

        $dispatcher->listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($commits) {
            if ($event->connection->transactionLevel() === 0) {
                $commits->count++;
            }
        });

        return $commits;
    }

    private function insertFromAnotherConnection(User $user, Post $post, string $meta): void
    {
        // A second, independent connection to the same database, as another request would have.
        $this->app['config']->set('database.connections.other', $this->app['config']->get('database.connections.testing'));
        DB::connection('other')->table('bookmarks')->insert([
            'bookmarker_type' => User::class,
            'bookmarker_id' => (string) $user->getKey(),
            'bookmarkable_type' => Post::class,
            'bookmarkable_id' => (string) $post->getKey(),
            'meta' => $meta,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
        DB::disconnect('other');
    }

    /**
     * Make the first $times inserts of a bookmark fail as MariaDB's snapshot
     * isolation does (error 1020), which Laravel 6 does not know.
     */
    private function snapshotConflictOnCreating(int $times): stdClass
    {
        $attempts = new stdClass;
        $attempts->count = 0;

        Bookmark::creating(function () use ($attempts, $times) {
            if (++$attempts->count > $times) {
                return;
            }

            $message = 'SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table \'bookmarks\'; try restarting transaction';
            $pdo = new PDOException($message);
            $pdo->errorInfo = ['HY000', 1020, 'Record has changed since last read in table \'bookmarks\'; try restarting transaction'];

            throw new QueryException('select * from `bookmarks` ... for update', [], $pdo);
        });

        return $attempts;
    }

    /**
     * Whether the database is MariaDB with snapshot isolation on (11.6+ default).
     */
    private function usesSnapshotIsolation(): bool
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return false;
        }

        try {
            $row = DB::selectOne('select @@innodb_snapshot_isolation as enabled');
        } catch (QueryException) {
            return false;
        }

        return is_object($row) && (int) $row->enabled === 1;
    }

    /**
     * Make the first $times inserts of a bookmark fail as MySQL's deadlock victim.
     */
    private function deadlockOnCreating(int $times): stdClass
    {
        $attempts = new stdClass;
        $attempts->count = 0;

        Bookmark::creating(function () use ($attempts, $times) {
            if (++$attempts->count > $times) {
                return;
            }

            $message = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';
            $pdo = new PDOException($message);
            $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

            throw new QueryException('insert into `bookmarks` ...', [], $pdo);
        });

        return $attempts;
    }
}
