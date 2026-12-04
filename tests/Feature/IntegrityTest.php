<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkRemoved;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkUpdated;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;
use Pharaonic\Laravel\Bookmarks\Support\BookmarkManager;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\Post;
use Pharaonic\Laravel\Bookmarks\Tests\Fixtures\User;

test('a bookmark another connection wrote gets the new metadata', function () {
    $this->useSharedDatabase();
    $user = User::create();
    $post = Post::create();
    insertBookmarkFromAnotherConnection($user, $post, '{"from":"other"}');

    Event::fake([BookmarkCreated::class, BookmarkUpdated::class]);

    $bookmark = $user->bookmark($post, ['from' => 'this']);

    $this->assertSame(['from' => 'this'], $bookmark->meta->toArray());
    $this->assertSame(1, Bookmark::query()->count());
    Event::assertNotDispatched(BookmarkCreated::class);
    Event::assertDispatchedTimes(BookmarkUpdated::class, 1);
});

test('a unique violation on insert replaces the metadata of the winning row', function () {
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
            insertBookmarkFromAnotherConnection($user, $post, '{"winner":true}');
        }
    });
    Event::fake([BookmarkCreated::class, BookmarkUpdated::class]);
    $commits = countOutermostBookmarkCommits();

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
});

test('a toggle refused by the pair index removes the row in a new transaction', function () {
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
            insertBookmarkFromAnotherConnection($user, $post, '{"winner":true}');
        }
    });
    Event::fake([BookmarkCreated::class, BookmarkRemoved::class]);
    $commits = countOutermostBookmarkCommits();

    $this->assertNull($user->toggleBookmark($post));

    $this->assertSame(1, $attempts->count);
    $this->assertSame(0, Bookmark::query()->count());
    $this->assertSame(2, $commits->count);
    Event::assertNotDispatched(BookmarkCreated::class);
    Event::assertDispatchedTimes(BookmarkRemoved::class, 1);
});

test('a toggle refused inside the callers transaction removes the row there', function () {
    $user = User::create();
    $post = Post::create();
    $user->bookmark($post);
    Event::fake([BookmarkRemoved::class]);
    $commits = countOutermostBookmarkCommits();

    DB::transaction(function () use ($user, $post) {
        $this->assertNull($user->toggleBookmark($post));
    });

    $this->assertSame(0, Bookmark::query()->count());
    $this->assertSame(1, $commits->count);
    Event::assertDispatchedTimes(BookmarkRemoved::class, 1);
});

test('a bookmark committed during the callers transaction is found not thrown', function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('SQLite lets one connection write at a time.');
    }

    $user = User::create();
    $post = Post::create();

    if (bookmarksUseSnapshotIsolation()) {
        $this->markTestSkipped('MariaDB snapshot isolation refuses the row instead: see the next test.');
    }

    DB::transaction(function () use ($user, $post) {
        // MySQL (REPEATABLE READ) takes the transaction's snapshot at its first read.
        $this->assertFalse($user->hasBookmarked($post));

        insertBookmarkFromAnotherConnection($user, $post, '{"from":"other"}');

        $this->assertSame(['from' => 'this'], $user->bookmark($post, ['from' => 'this'])->meta->toArray());
        $this->assertNull($user->toggleBookmark($post));
    });

    $this->assertFalse($user->hasBookmarked($post));
    $this->assertSame(0, Bookmark::query()->count());
});

test('a snapshot conflict in the callers transaction is a serialization failure for the caller', function () {
    if (! bookmarksUseSnapshotIsolation()) {
        $this->markTestSkipped('Needs MariaDB 11.6+ with innodb_snapshot_isolation.');
    }

    $user = User::create();
    $post = Post::create();

    try {
        DB::transaction(function () use ($user, $post) {
            $this->assertFalse($user->hasBookmarked($post));
            insertBookmarkFromAnotherConnection($user, $post, '{"from":"other"}');
            $user->bookmark($post, ['from' => 'this']);
        });
        $this->fail('The snapshot conflict was swallowed.');
    } catch (PDOException $exception) {
        $failure = serializationFailureOf($exception);
        $this->assertSame('40001', $failure->getCode());
        $this->assertSame(1020, $failure->errorInfo[1] ?? null);
    }

    // The caller's transaction ended cleanly, so the connection works and a retry finds the row.
    $this->assertSame(0, DB::transactionLevel());
    $this->assertSame(['from' => 'this'], $user->bookmark($post, ['from' => 'this'])->meta->toArray());
    $this->assertSame(1, Bookmark::query()->count());
});

test('a violation of another unique index is not swallowed', function () {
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
});

test('other database errors are not swallowed', function () {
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
});

test('an existing pair leaves the callers transaction usable', function () {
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
});

test('a rolled back transaction rolls the bookmark back', function () {
    $user = User::create();
    $post = Post::create();
    $user->bookmark($post, ['a' => 1]);

    DB::beginTransaction();
    $user->bookmark($post, ['a' => 2]);
    $user->bookmark(Post::create());
    DB::rollBack();

    $this->assertSame(['a' => 1], $user->bookmarkOf($post)?->meta->toArray());
    $this->assertSame(1, Bookmark::query()->count());
});

test('a deadlock outside a transaction is retried with one event', function () {
    $attempts = deadlockBookmarkInserts(1);
    Event::fake([BookmarkCreated::class]);

    User::create()->bookmark(Post::create());

    $this->assertSame(2, $attempts->count);
    $this->assertSame(1, Bookmark::query()->count());
    Event::assertDispatchedTimes(BookmarkCreated::class, 1);
});

test('a deadlock that keeps happening is thrown', function () {
    $attempts = deadlockBookmarkInserts(PHP_INT_MAX);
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
});

test('a deadlock inside a transaction is left to the caller', function () {
    $attempts = deadlockBookmarkInserts(1);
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
});

test('a snapshot conflict outside a transaction is retried with one event', function () {
    $attempts = snapshotConflictBookmarkInserts(1);
    Event::fake([BookmarkCreated::class]);

    User::create()->bookmark(Post::create());

    $this->assertSame(2, $attempts->count);
    $this->assertSame(1, Bookmark::query()->count());
    $this->assertSame(0, DB::transactionLevel());
    Event::assertDispatchedTimes(BookmarkCreated::class, 1);
});

test('a snapshot conflict that keeps happening is thrown as a serialization failure', function () {
    $attempts = snapshotConflictBookmarkInserts(PHP_INT_MAX);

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
});

test('a snapshot conflict inside a transaction is left to the caller', function () {
    $attempts = snapshotConflictBookmarkInserts(1);
    $user = User::create();

    DB::beginTransaction();

    try {
        $user->bookmark(Post::create());
        $this->fail('The snapshot conflict was retried inside the caller\'s transaction.');
    } catch (PDOException $exception) {
        $this->assertSame('40001', serializationFailureOf($exception)->getCode());
        $this->assertSame(1, DB::transactionLevel());
    } finally {
        DB::rollBack();
    }

    $this->assertSame(1, $attempts->count);
});

test('only error 1020 becomes a serialization failure', function () {
    $other = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
    $other->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
    $exception = new QueryException('testing', 'select 1', [], $other);

    $this->assertSame($exception, BookmarkManager::asSerializationFailure($exception));
});

test('a lock wait timeout outside a transaction is retried', function () {
    $attempts = failBookmarkInsertsWithDriverError(2, 'HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction');
    Event::fake([BookmarkCreated::class]);

    User::create()->bookmark(Post::create());

    $this->assertSame(3, $attempts->count);
    $this->assertSame(1, Bookmark::query()->count());
    Event::assertDispatchedTimes(BookmarkCreated::class, 1);
});

test('an error is retried from the driver error never from the message', function () {
    // The message reads like a deadlock (a stored value can put that text in
    // the bindings), but the driver reports another error: not retried.
    $attempts = failBookmarkInsertsWithDriverError(1, '23000', 1048, 'Deadlock found when trying to get lock; try restarting transaction');

    try {
        User::create()->bookmark(Post::create());
        $this->fail('The error was swallowed.');
    } catch (PDOException $exception) {
        // Laravel 9+ wraps it in a DeadlockException when it leaves the
        // savepoint, because it matches the message; the package does not.
        $query = $exception instanceof QueryException ? $exception : $exception->getPrevious();
        $this->assertInstanceOf(QueryException::class, $query);
        $this->assertSame(1048, $query->errorInfo[1] ?? null);
    }

    $this->assertSame(1, $attempts->count);
    $this->assertSame(0, Bookmark::query()->count());
});

test('concurrency errors are recognized from error info', function (string $sqlState, $code, bool $expected) {
    $pdo = new PDOException('SQLSTATE['.$sqlState.']: Deadlock found when trying to get lock');
    $pdo->errorInfo = [$sqlState, $code, 'driver message'];
    $exception = new QueryException('testing', 'select 1', [], $pdo);

    $this->assertSame($expected, BookmarkManager::isConcurrencyError($exception));
    $this->assertSame($expected, BookmarkManager::isConcurrencyError(new PDOException('wrapped', 0, $exception)));
})->with([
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
]);

test('an exception without a query exception is no concurrency error', function () {
    $this->assertFalse(BookmarkManager::isConcurrencyError(new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock')));
});

test('a pair that keeps vanishing after a unique violation is thrown not looped', function () {
    $attempts = failBookmarkInsertsWith(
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
});

test('a toggle whose pair vanished reports no bookmark', function () {
    failBookmarkInsertsWith('duplicate key value violates unique constraint "bookmarks_unique_pair"', '23505');

    $this->assertNull(User::create()->toggleBookmark(Post::create()));
    $this->assertSame(0, Bookmark::query()->count());
});

test('another unique violation is thrown at once', function () {
    $attempts = failBookmarkInsertsWith('duplicate key value violates unique constraint "bookmarks_other_unique"', '23505');

    foreach ([fn () => User::create()->bookmark(Post::create()), fn () => User::create()->toggleBookmark(Post::create())] as $write) {
        try {
            $write();
            $this->fail('Another unique index violation was swallowed.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('bookmarks_other_unique', $exception->getMessage());
        }
    }

    $this->assertSame(2, $attempts->count);
});

test('only the pair index is recognized', function (string $sqlState, string $message, int $code, bool $pair) {
    $pdo = new PDOException('SQLSTATE['.$sqlState.']: '.$message);
    $pdo->errorInfo = [$sqlState, $code, $message];

    $this->assertSame($pair, BookmarkManager::isPairViolation(new QueryException('testing', 'insert ...', [], $pdo), new Bookmark));
})->with([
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
]);

test('bindings never make another error a pair violation', function () {
    // Laravel appends the statement with its bindings to the message.
    $pdo = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'meta' cannot be null");
    $pdo->errorInfo = ['23000', 1048, "Column 'meta' cannot be null"];
    $exception = new QueryException('testing', 'insert into "bookmarks" values (?)', [
        "UNIQUE constraint failed: bookmarks.bookmarkable_type, bookmarks.bookmarkable_id, bookmarks.bookmarker_type, bookmarks.bookmarker_id' for key 'bookmarks_unique_pair'",
    ], $pdo);

    $this->assertStringContainsString('bookmarks_unique_pair', $exception->getMessage());
    $this->assertFalse(BookmarkManager::isUniqueViolation($exception));
    $this->assertFalse(BookmarkManager::isPairViolation($exception, new Bookmark));
});

test('bindings never make another error a snapshot conflict', function () {
    $pdo = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
    $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
    $exception = new QueryException('testing', 'select 1', ["1020 Record has changed since last read in table 'bookmarks'"], $pdo);

    $this->assertSame($exception, BookmarkManager::asSerializationFailure($exception));
});

test('a stored type quoting the pair index never hides another unique index', function () {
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
});

/**
 * Make every insert of a bookmark fail with the unique violation.
 */
function failBookmarkInsertsWith(string $message, string $sqlState = '23000'): stdClass
{
    $attempts = new stdClass;
    $attempts->count = 0;

    Bookmark::creating(function () use ($attempts, $message, $sqlState) {
        $attempts->count++;
        $pdo = new PDOException('SQLSTATE['.$sqlState.']: Integrity constraint violation: '.$message);
        $pdo->errorInfo = [$sqlState, $sqlState === '23505' ? 7 : 19, $sqlState === '23505' ? 'ERROR:  '.$message : $message];

        throw new QueryException('testing', 'insert into "bookmarks" ...', [], $pdo);
    });

    return $attempts;
}

/**
 * Make the first $times inserts of a bookmark fail with the driver error.
 *
 * @param  int|string  $code
 */
function failBookmarkInsertsWithDriverError(int $times, string $sqlState, $code, string $message): stdClass
{
    $attempts = new stdClass;
    $attempts->count = 0;

    Bookmark::creating(function () use ($attempts, $times, $sqlState, $code, $message) {
        if (++$attempts->count > $times) {
            return;
        }

        $pdo = new PDOException('SQLSTATE['.$sqlState.']: General error: '.$code.' '.$message);
        $pdo->errorInfo = [$sqlState, $code, $message];

        throw new QueryException('testing', 'insert into `bookmarks` ...', [], $pdo);
    });

    return $attempts;
}

/**
 * Count the commits of outermost transactions on the default connection.
 */
function countOutermostBookmarkCommits(): stdClass
{
    $commits = new stdClass;
    $commits->count = 0;

    $dispatcher = DB::connection()->getEventDispatcher();
    expect($dispatcher)->not->toBeNull();

    $dispatcher->listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($commits) {
        if ($event->connection->transactionLevel() === 0) {
            $commits->count++;
        }
    });

    return $commits;
}

function insertBookmarkFromAnotherConnection(User $user, Post $post, string $meta): void
{
    // A second, independent connection to the same database, as another request would have.
    config()->set('database.connections.other', config('database.connections.testing'));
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
 * isolation does (error 1020).
 */
function snapshotConflictBookmarkInserts(int $times): stdClass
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

        throw new QueryException('testing', 'select * from `bookmarks` ... for update', [], $pdo);
    });

    return $attempts;
}

/**
 * The serialization failure the package threw, as it reached the caller:
 * Laravel may wrap it when it ends the caller's transaction.
 */
function serializationFailureOf(PDOException $exception): QueryException
{
    $failure = $exception instanceof QueryException ? $exception : $exception->getPrevious();

    if (! $failure instanceof QueryException) {
        throw $exception;
    }

    return $failure;
}

/**
 * Whether the database is MariaDB with snapshot isolation on (11.6+ default).
 */
function bookmarksUseSnapshotIsolation(): bool
{
    if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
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
function deadlockBookmarkInserts(int $times): stdClass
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

        throw new QueryException('testing', 'insert into `bookmarks` ...', [], $pdo);
    });

    return $attempts;
}
