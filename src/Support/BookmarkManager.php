<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Support;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use PDO;
use PDOException;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkCreated;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkRemoved;
use Pharaonic\Laravel\Bookmarks\Events\BookmarkUpdated;
use Pharaonic\Laravel\Bookmarks\Models\Bookmark;
use Pharaonic\Laravel\Bookmarks\Relations\BookmarksMorphMany;
use RuntimeException;
use stdClass;
use Stringable;
use UnexpectedValueException;

/**
 * The one place that reads and writes bookmarks, shared by CanBookmark and HasBookmarks.
 *
 * Every write runs in a transaction on the bookmark model's connection. Outside
 * a caller's transaction, it runs again in a new one, after a short jittered
 * pause, when the database reports a deadlock, a lock wait timeout, a snapshot
 * conflict (MariaDB error 1020) or a busy or locked SQLite file, recognized
 * from the driver's error (see isConcurrencyError()), and when the pair's
 * unique index refused its insert (see write()): ATTEMPTS runs at most, one
 * budget for all of them. Laravel is not asked to retry (no attempts are passed
 * to transaction()): which errors it retries differs between its lines, and it
 * matches them in the message, which holds the bindings. Inside a caller's
 * transaction, the error goes to the caller, because the database already
 * rolled the caller's transaction back. Events are dispatched once the
 * outermost transaction on that connection commits, and dropped when it
 * rolls back.
 *
 * @internal
 */
final class BookmarkManager
{
    /**
     * The longest morph type the bookmarks table stores.
     */
    public const TYPE_LENGTH = 191;

    /**
     * The longest key the bookmarks table stores.
     */
    public const KEY_LENGTH = 64;

    /**
     * How many times a write runs, at most, when concurrent requests keep
     * getting in its way: one budget shared by every retried database error
     * and every new transaction after a refused insert. Also how many times
     * a write reads again, inside one transaction, a pair that vanishes under it.
     */
    private const ATTEMPTS = 5;

    /**
     * The configured bookmark model class.
     *
     * @return class-string<Bookmark>
     *
     * @throws UnexpectedValueException when pharaonic.bookmarks.model is not Bookmark or a subclass
     */
    public static function modelClass(): string
    {
        $class = Config::get('pharaonic.bookmarks.model');

        if ($class === null || $class === '') {
            return Bookmark::class;
        }

        if (! is_string($class) || ! is_a($class, Bookmark::class, true)) {
            throw new UnexpectedValueException(MessageTranslator::get('invalid_model_setting', [
                'expected' => Bookmark::class,
                'given' => is_string($class) ? $class : get_debug_type($class),
            ]));
        }

        return $class;
    }

    /**
     * A new instance of the configured bookmark model.
     */
    public static function newModel(): Bookmark
    {
        $class = self::modelClass();

        return new $class;
    }

    /**
     * Bookmark the bookmarkable, replacing the metadata when it is given.
     *
     * Null keeps the metadata of an existing bookmark, and a new one starts
     * with {}. Metadata equal to what is stored writes nothing.
     *
     * @param  array<mixed>|stdClass|\Pharaonic\Laravel\Bookmarks\ValueObjects\BookmarkMeta|null  $meta
     */
    public static function bookmark(Model $bookmarker, Model $bookmarkable, mixed $meta): Bookmark
    {
        $meta = $meta === null ? null : MetaNormalizer::normalize($meta);
        $pair = self::pair($bookmarker, $bookmarkable);

        $connection = self::newModel()->getConnection();

        // MariaDB 11.6+ (innodb_snapshot_isolation) refuses a locking read of a
        // row that changed after the transaction's snapshot, and a plain read
        // takes that snapshot. So on MariaDB, outside a caller's transaction,
        // the first read runs before the transaction, and the write inside it
        // only inserts or reads with a lock.
        $exists = $connection->transactionLevel() === 0 && self::isMariaDb($connection)
            ? self::find($pair) !== null
            : null;
        $owned = self::ownsTransaction($connection);
        $runs = 0;

        do {
            /** @var array{0: Bookmark, 1: class-string<BookmarkCreated|BookmarkUpdated>|null}|null $result */
            $result = self::transaction($connection, $runs, static function () use ($pair, $meta, $owned, &$exists): ?array {
                $result = self::write($pair, $meta, $exists, $owned);

                if (is_bool($result)) {
                    // The write ended its transaction early (see write()), and
                    // says whether the next one should expect the pair.
                    $exists = $result;

                    return null;
                }

                return $result;
            });
        } while ($result === null && $runs < self::ATTEMPTS);

        if ($result === null) {
            throw self::vanished();
        }

        [$bookmark, $event] = $result;

        if ($event !== null) {
            self::dispatch($connection, new $event($bookmark, $bookmarker, $bookmarkable));
        }

        return $bookmark;
    }

    /**
     * Remove the bookmark. True when this call deleted it.
     */
    public static function unbookmark(Model $bookmarker, Model $bookmarkable): bool
    {
        $bookmark = self::find(self::pair($bookmarker, $bookmarkable));

        if ($bookmark === null) {
            return false;
        }

        $connection = $bookmark->getConnection();
        $runs = 0;
        $deleted = (bool) self::transaction($connection, $runs, static function () use ($bookmark): bool {
            return self::delete($bookmark);
        });

        if ($deleted) {
            self::dispatch($connection, new BookmarkRemoved($bookmark, $bookmarker, $bookmarkable));
        }

        return $deleted;
    }

    /**
     * Bookmark the bookmarkable with the metadata, or remove the bookmark when
     * it exists. Returns the new bookmark, or null when the pair has none now.
     *
     * The insert comes first, so the unique index rather than a read decides
     * which branch runs. When the pair's index refuses it in the package's own
     * transaction, the row is removed in a new one, as write() explains.
     *
     * @param  array<mixed>|stdClass|\Pharaonic\Laravel\Bookmarks\ValueObjects\BookmarkMeta|null  $meta
     */
    public static function toggle(Model $bookmarker, Model $bookmarkable, mixed $meta): ?Bookmark
    {
        $meta = $meta === null ? new stdClass : MetaNormalizer::normalize($meta);
        $pair = self::pair($bookmarker, $bookmarkable);

        $connection = self::newModel()->getConnection();
        $owned = self::ownsTransaction($connection);
        $runs = 0;
        $refused = false;

        do {
            /** @var array{0: Bookmark|null, 1: class-string<BookmarkCreated|BookmarkRemoved>|null}|null $result */
            $result = self::transaction($connection, $runs, static function () use ($pair, $meta, $owned, &$runs, &$refused): ?array {
                if ($refused) {
                    // The new transaction after the refusal: its first read locks the row.
                    $bookmark = self::find($pair, true);
                } else {
                    // On the last run there is no new transaction to come: the row is read here and then.
                    $end = $owned && $runs < self::ATTEMPTS;
                    [$bookmark, $created] = self::insert($pair, $meta, ! $end);

                    if ($created) {
                        return [$bookmark, BookmarkCreated::class];
                    }

                    if ($bookmark === null && $end) {
                        $refused = true;

                        return null;
                    }
                }

                if ($bookmark === null) {
                    // Refused, and a concurrent call already deleted the row.
                    return [null, null];
                }

                // Refused because the pair had a bookmark: remove it, unless a
                // concurrent call already did. Either way the pair has none now.
                return self::delete($bookmark) ? [$bookmark, BookmarkRemoved::class] : [null, null];
            });
        } while ($result === null);

        [$bookmark, $event] = $result;

        if ($bookmark !== null && $event !== null) {
            self::dispatch($connection, new $event($bookmark, $bookmarker, $bookmarkable));
        }

        return $event === BookmarkCreated::class ? $bookmark : null;
    }

    /**
     * The pair's bookmark, or null. Null when either model is unsaved.
     */
    public static function of(Model $bookmarker, Model $bookmarkable): ?Bookmark
    {
        if (! self::isPersisted($bookmarker) || ! self::isPersisted($bookmarkable)) {
            return null;
        }

        return self::find(self::pair($bookmarker, $bookmarkable));
    }

    /**
     * Whether the bookmarker bookmarked the bookmarkable. False when either one is unsaved.
     */
    public static function has(Model $bookmarker, Model $bookmarkable): bool
    {
        if (! self::isPersisted($bookmarker) || ! self::isPersisted($bookmarkable)) {
            return false;
        }

        return self::unscoped()->where(self::pair($bookmarker, $bookmarkable))->exists();
    }

    /**
     * The bookmarks kept (bookmarker) or received (bookmarkable) by the model.
     *
     * @template TDeclaringModel of Model
     *
     * @param  TDeclaringModel  $parent
     * @return MorphMany<Bookmark, TDeclaringModel>
     */
    public static function relation(Model $parent, string $side): MorphMany
    {
        $bookmark = self::newModel();
        $table = $bookmark->getTable();

        return new BookmarksMorphMany(
            $bookmark->newQuery(),
            $parent,
            $table.'.'.$side.'_type',
            $table.'.'.$side.'_id',
            $parent->getKeyName()
        );
    }

    /**
     * Limit a bookmarks query to one bookmarker or bookmarkable. An unsaved model matches nothing.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function constrain(Builder $query, string $side, Model $model): void
    {
        if (! self::isPersisted($model)) {
            $query->whereRaw('0 = 1');

            return;
        }

        [$type, $key] = self::endpoint($model, $side);

        $query->where($query->qualifyColumn($side.'_type'), $type);
        $query->where($query->qualifyColumn($side.'_id'), $key);
    }

    /**
     * Add an is_bookmarked column to a bookmarkables query: whether the
     * bookmarker bookmarked each row, from one EXISTS subquery.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  TModel  $bookmarkable
     */
    public static function selectBookmarkedBy(Builder $query, Model $bookmarkable, Model $bookmarker): void
    {
        $relation = self::relation($bookmarkable, 'bookmarkable');

        $exists = $relation->getRelationExistenceQuery(
            $relation->getRelated()->newQueryWithoutRelationships(), $query, [new Expression('1')]
        );

        self::constrain($exists, 'bookmarker', $bookmarker);

        $base = $query->getQuery();

        if ($base->columns === null) {
            $query->select([$bookmarkable->qualifyColumn('*')]);
        }

        // The subquery's SQL and a wrapped alias; its values stay bindings. Laravel 13 types raw SQL as a literal string.
        /** @var literal-string&non-falsy-string $sql */
        $sql = 'exists('.$exists->toSql().') as '.$base->getGrammar()->wrap('is_bookmarked');

        $query->selectRaw($sql, $exists->getBindings());
    }

    /**
     * Delete the bookmarks of a model that is being deleted, unless it is only soft deleted.
     */
    public static function cleanUp(Model $model, string $side): void
    {
        if (! (bool) Config::get('pharaonic.bookmarks.cleanup_on_delete', true)) {
            return;
        }

        if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
            return;
        }

        $key = self::key($model);

        if ($key === null) {
            return;
        }

        self::unscoped()->toBase()
            ->where($side.'_type', $model->getMorphClass())
            ->where($side.'_id', $key)
            ->delete();
    }

    /**
     * Whether the database refused a row because of a unique index.
     *
     * Decided from the SQLSTATE, the driver's error code and the driver's own
     * text, never from the exception message, which also holds the statement's
     * bindings: a key or type a user sent could otherwise make another error
     * look like this one.
     */
    public static function isUniqueViolation(QueryException $exception): bool
    {
        [$sqlState, $driverCode, $driverMessage] = self::driverError($exception);

        return match ($sqlState) {
            // PostgreSQL: unique_violation.
            '23505' => true,
            // MySQL and MariaDB: ER_DUP_ENTRY, ER_DUP_ENTRY_WITH_KEY_NAME.
            // SQL Server: duplicate key in a unique index or constraint.
            // SQLite: SQLITE_CONSTRAINT (19, or SQLITE_CONSTRAINT_UNIQUE 2067 with
            // extended codes), which covers every constraint, so its own text decides.
            '23000' => in_array($driverCode, [1062, 1586, 2601, 2627], true)
                || (in_array($driverCode, [19, 2067], true) && str_starts_with($driverMessage, 'UNIQUE constraint failed: ')),
            default => false,
        };
    }

    /**
     * Whether the database refused a row because of the pair's own unique
     * index, {table}_unique_pair, rather than any other index on the table,
     * read from the driver's error text where the database names the index,
     * never from the values it quotes.
     *
     * MySQL and MariaDB end the text with the key name; PostgreSQL names the
     * constraint on its first line, before the DETAIL line that quotes the
     * values; SQL Server names it before "The duplicate key value is"; SQLite
     * lists the index's columns and nothing else. A server whose messages are
     * translated is not recognized here: the write falls back to a locking read.
     */
    public static function isPairViolation(QueryException $exception, Bookmark $bookmark): bool
    {
        if (! self::isUniqueViolation($exception)) {
            return false;
        }

        [$sqlState, $driverCode, $driverMessage] = self::driverError($exception);
        $table = $bookmark->getTable();
        $index = preg_quote($table.'_unique_pair', '/');

        if (in_array($driverCode, [1062, 1586], true)) {
            return preg_match("/ for key '(?:[^'.]+\\.)?".$index."'\\z/", $driverMessage) === 1;
        }

        if ($sqlState === '23505') {
            return preg_match('/\\AERROR:\\s+duplicate key value violates unique constraint "'.$index.'"(?:\\R|\\z)/', $driverMessage) === 1;
        }

        if (in_array($driverCode, [2601, 2627], true)) {
            return preg_match("/\\A(?:\\[[^\\]]*\\])*(?:Violation of UNIQUE KEY constraint '".$index."'\\.|Cannot insert duplicate key row in object '[^']*' with unique index '".$index."'\\.)/", $driverMessage) === 1;
        }

        $qualified = $bookmark->getConnection()->getTablePrefix().$table.'.';
        $columns = implode(', ', array_map(static function (string $column) use ($qualified): string {
            return $qualified.$column;
        }, ['bookmarkable_type', 'bookmarkable_id', 'bookmarker_type', 'bookmarker_id']));

        return $driverMessage === 'UNIQUE constraint failed: '.$columns;
    }

    /**
     * The SQLSTATE, the driver's error code and the driver's own error text,
     * without the statement and bindings Laravel appends to the message.
     *
     * @return array{0: string, 1: int|string|null, 2: string}
     */
    private static function driverError(QueryException $exception): array
    {
        $errorInfo = is_array($exception->errorInfo) ? $exception->errorInfo : [];
        $sqlState = isset($errorInfo[0]) && is_string($errorInfo[0]) ? $errorInfo[0] : (string) $exception->getCode();
        $driverCode = isset($errorInfo[1]) && (is_int($errorInfo[1]) || is_string($errorInfo[1])) ? $errorInfo[1] : null;

        if (isset($errorInfo[2]) && is_string($errorInfo[2])) {
            return [$sqlState, $driverCode, $errorInfo[2]];
        }

        // No errorInfo: the driver's message, without PDO's "SQLSTATE[...]: ...: code " prefix.
        $previous = $exception->getPrevious();
        $message = $previous instanceof PDOException ? $previous->getMessage() : '';

        return [$sqlState, $driverCode, (string) preg_replace('/\\ASQLSTATE\\[\\w+\\]: [^:]*: (?:\\d+ )?/', '', $message)];
    }

    /**
     * Create, replace, or keep the pair's bookmark, inside the write's transaction.
     *
     * When the write owns its transaction ($owned), it never waits for a lock
     * while it holds one that another writer of the pair may wait for: when
     * the pair's unique index refuses the insert, it returns true, and when a
     * locking read misses the pair, false. bookmark() then commits the empty
     * transaction and runs the write again in a new one, whose first statement
     * is a locking read (true) or the insert (false). On MySQL and MariaDB the
     * refused insert leaves a shared lock on the row that won, and a locking
     * read that misses leaves a gap lock: several calls that each then ask for
     * the exclusive lock, or insert into the gap, deadlock one another. Inside
     * a caller's transaction no lock can be let go, so the write goes on there
     * and then, as on SQLite, where the refused insert already holds the
     * database's write lock.
     *
     * @param  array{bookmarker_type: string, bookmarker_id: string, bookmarkable_type: string, bookmarkable_id: string}  $pair
     * @param  bool|null  $exists  whether the pair most likely exists: a read before the transaction found it, or an earlier run met it; null when unknown
     * @return array{0: Bookmark, 1: class-string<BookmarkCreated|BookmarkUpdated>|null}|bool the bookmark and the event, or whether the next transaction should expect the pair
     */
    private static function write(array $pair, ?stdClass $meta, ?bool $exists, bool $owned): array|bool
    {
        // A SQLite transaction that reads first cannot wait for another writer
        // when it then writes: SQLite fails it at once ("database is locked").
        // Inserting first takes the write lock before anything else. The same
        // goes for a pair a read before the transaction did not find.
        $insertFirst = $exists === false || self::newModel()->getConnection()->getDriverName() === 'sqlite';

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            // The first read may come from the transaction's snapshot. After a
            // miss, a locking read returns the row as it is committed now. A
            // pair found before the transaction is read with a lock at once.
            $locked = $attempt > 1 || $exists === true;
            $bookmark = $insertFirst && $attempt === 1 ? null : self::find($pair, $locked);

            if ($bookmark === null && $locked && $owned) {
                return false;
            }

            if ($bookmark === null) {
                [$bookmark, $created] = self::insert($pair, $meta ?? new stdClass, ! $owned);

                if ($bookmark === null) {
                    // Refused by the pair's index: end the transaction (see above).
                    if ($owned) {
                        return true;
                    }

                    // Refused, then deleted before it could be read: try again.
                    continue;
                }

                if ($created) {
                    return [$bookmark, BookmarkCreated::class];
                }

                $locked = true;
            }

            if ($meta === null) {
                return [$bookmark, null];
            }

            // Lock the row before comparing, so a concurrent delete cannot
            // turn the update into a write that changed nothing.
            if (! $locked) {
                $bookmark = self::find($pair, true);

                if ($bookmark === null) {
                    if ($owned) {
                        return false;
                    }

                    continue;
                }
            }

            if (self::holds($bookmark, $meta)) {
                return [$bookmark, null];
            }

            $bookmark->setAttribute('meta', $meta);

            if (! $bookmark->save()) {
                throw self::cancelled('updated');
            }

            return [$bookmark, $bookmark->wasChanged() ? BookmarkUpdated::class : null];
        }

        throw self::vanished();
    }

    /**
     * Insert the pair's bookmark. When a unique index refuses it, returns the
     * row that holds the pair instead, read with a lock: null when the pair's
     * own index refused it and a concurrent call deleted that row in the meantime.
     * Without $read, a refusal by the pair's own index returns null at once,
     * and the row is not read.
     *
     * @param  array{bookmarker_type: string, bookmarker_id: string, bookmarkable_type: string, bookmarkable_id: string}  $pair
     * @return array{0: Bookmark|null, 1: bool} the bookmark, and whether this call created it
     *
     * @throws QueryException when the insert fails for any other reason, such as another unique index
     */
    private static function insert(array $pair, stdClass $meta, bool $read = true): array
    {
        $bookmark = self::newModel();
        $bookmark->forceFill($pair);
        $bookmark->setAttribute('meta', $meta);
        $connection = $bookmark->getConnection();

        try {
            // Inside a transaction, a savepoint keeps a refused insert from
            // aborting the transaction (PostgreSQL aborts it otherwise).
            $saved = $connection->transactionLevel() > 0
                ? $connection->transaction(static function () use ($bookmark): bool {
                    return $bookmark->save();
                })
                : $bookmark->save();
        } catch (QueryException $exception) {
            if (! self::isUniqueViolation($exception)) {
                throw $exception;
            }

            if (! $read && self::isPairViolation($exception, $bookmark)) {
                return [null, false];
            }

            $existing = self::find($pair, true);

            if ($existing !== null) {
                return [$existing, false];
            }

            // Refused by the pair's index, then deleted before it could be
            // read: the caller tries again. Any other index is not ours to swallow.
            if (self::isPairViolation($exception, $bookmark)) {
                return [null, false];
            }

            throw $exception;
        }

        if (! $saved) {
            throw self::cancelled('created');
        }

        return [$bookmark, true];
    }

    /**
     * Delete the bookmark's row. True when this call deleted it.
     *
     * A query-builder delete, so Eloquent's deleting and deleted model events do not run.
     */
    private static function delete(Bookmark $bookmark): bool
    {
        $deleted = self::unscoped($bookmark)->toBase()
            ->where($bookmark->getKeyName(), $bookmark->getKey())
            ->delete() > 0;

        if ($deleted) {
            $bookmark->exists = false;
        }

        return $deleted;
    }

    /**
     * Whether the bookmark already holds this metadata. A stored value that is
     * not a JSON object holds nothing, so new metadata replaces it.
     */
    private static function holds(Bookmark $bookmark, stdClass $meta): bool
    {
        try {
            $stored = $bookmark->getAttribute('meta');
        } catch (UnexpectedValueException) {
            return false;
        }

        return $stored !== null && MetaNormalizer::equals(MetaNormalizer::normalize($stored), $meta);
    }

    /**
     * The pair's bookmark, read from the write connection so a lagging replica
     * cannot hide a row the statement before just wrote or kept.
     *
     * With $lock, inside a transaction, the read locks the row for update: on
     * MySQL (REPEATABLE READ) a plain read returns the transaction's snapshot,
     * which misses a row another request committed since; a locking read returns
     * it, and keeps it from being deleted before this transaction ends.
     *
     * @param  array{bookmarker_type: string, bookmarker_id: string, bookmarkable_type: string, bookmarkable_id: string}  $pair
     */
    private static function find(array $pair, bool $lock = false): ?Bookmark
    {
        $query = self::unscoped()->where($pair);
        $query->getQuery()->useWritePdo();

        if ($lock && $query->getQuery()->getConnection()->transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $bookmark = $query->first();

        return $bookmark instanceof Bookmark ? $bookmark : null;
    }

    /**
     * A query on the bookmarks table without the model's global scopes, which
     * must not hide the row that holds a pair.
     *
     * @return Builder<Bookmark>
     */
    private static function unscoped(?Bookmark $bookmark = null): Builder
    {
        $bookmark = $bookmark ?? self::newModel();

        return (new Builder($bookmark->getConnection()->query()))->setModel($bookmark);
    }

    /**
     * @param  'created'|'updated'  $action
     */
    private static function cancelled(string $action): RuntimeException
    {
        return new RuntimeException(MessageTranslator::get('save_cancelled_'.$action));
    }

    /**
     * Run a write in a transaction on the connection, and again in a new one
     * while it fails with a concurrency error (see isConcurrencyError()), no
     * caller's transaction is open, and fewer than ATTEMPTS runs were counted
     * in $runs. $runs counts every run, and is shared with the caller's own
     * new transactions. Every run after a failed one waits a short, growing,
     * jittered pause, so racing writers stop colliding.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws PDOException when the error is not retried
     */
    private static function transaction(Connection $connection, int &$runs, Closure $callback): mixed
    {
        while (true) {
            $runs++;

            try {
                return $connection->transaction(static function () use ($callback) {
                    try {
                        return $callback();
                    } catch (QueryException $exception) {
                        throw self::asSerializationFailure($exception);
                    } catch (DeadlockException $exception) {
                        // Laravel 12.x releases that recognize error 1020 wrap it when it
                        // leaves a savepoint: rethrow it as the same serialization failure.
                        $previous = $exception->getPrevious();

                        if ($previous instanceof QueryException) {
                            $failure = self::asSerializationFailure($previous);

                            if ($failure !== $previous) {
                                throw $failure;
                            }
                        }

                        throw $exception;
                    }
                });
            } catch (PDOException $exception) {
                if ($runs >= self::ATTEMPTS || $connection->transactionLevel() > 0 || ! self::isConcurrencyError($exception)) {
                    throw $exception;
                }
            }

            usleep(random_int(5000, 20000) * $runs);
        }
    }

    /**
     * Whether the database refused a statement because of a concurrent
     * transaction, so the whole transaction may run again: a deadlock or
     * serialization failure (SQLSTATE 40001 or 40P01, MySQL and MariaDB 1213),
     * a lock wait timeout (1205), MariaDB's snapshot conflict (1020), or a busy
     * or locked SQLite database (5, 6). Read from errorInfo only, never from the
     * message, which quotes the bindings. An exception that wraps a
     * QueryException, such as Laravel's DeadlockException, is read through it.
     */
    public static function isConcurrencyError(PDOException $exception): bool
    {
        $query = $exception instanceof QueryException ? $exception : $exception->getPrevious();

        if (! $query instanceof QueryException) {
            return false;
        }

        [$sqlState, $driverCode] = self::driverError($query);
        $code = is_int($driverCode) || (is_string($driverCode) && ctype_digit($driverCode)) ? (int) $driverCode : null;

        if ($sqlState === '40001' || $sqlState === '40P01') {
            return true;
        }

        if (in_array($code, [1020, 1205, 1213], true)) {
            return true;
        }

        // SQLite: SQLITE_BUSY and SQLITE_LOCKED. No other driver reports these codes.
        return $sqlState === 'HY000' && in_array($code, [5, 6], true);
    }

    /**
     * Whether a write opens the outermost transaction itself, so it may end
     * that transaction after a refused insert and go on in a new one (see
     * write()). Not on SQLite, where the refused insert already holds the
     * database's write lock, so reading the row there and then cannot deadlock.
     */
    private static function ownsTransaction(Connection $connection): bool
    {
        return $connection->transactionLevel() === 0 && $connection->getDriverName() !== 'sqlite';
    }

    private static function vanished(): RuntimeException
    {
        return new RuntimeException(MessageTranslator::get('deleted_while_writing', ['attempts' => self::ATTEMPTS]));
    }

    /**
     * MariaDB 11.6+ (innodb_snapshot_isolation) refuses a locking read of a row
     * that changed after the transaction's snapshot with error 1020, and rolls
     * the whole transaction back. Early Laravel 12 releases do not know that
     * error, so they would roll back to a savepoint that no longer exists, and
     * never retry; later ones recognize it from its message, with SQLSTATE HY000.
     * Rethrown with SQLSTATE 40001 (serialization failure), Laravel treats it
     * like a deadlock and hands it to a caller's transaction; the package runs
     * its own transaction again (see transaction()). The driver error stays in
     * errorInfo.
     */
    public static function asSerializationFailure(QueryException $exception): QueryException
    {
        $errorInfo = is_array($exception->errorInfo) ? $exception->errorInfo : [];

        // ER_CHECKREAD, decided from the driver's code, never from the message.
        if (($errorInfo[0] ?? null) !== 'HY000' || ($errorInfo[1] ?? null) !== 1020) {
            return $exception;
        }

        // The driver's own message: the exception's message also holds the
        // statement and its bindings, which the new exception appends again.
        $previous = $exception->getPrevious();
        $message = $previous instanceof PDOException ? $previous->getMessage() : self::driverError($exception)[2];

        $failure = new class($message, $exception, $errorInfo) extends PDOException
        {
            /**
             * @param  array<mixed>  $errorInfo
             */
            public function __construct(string $message, QueryException $previous, array $errorInfo)
            {
                parent::__construct($message, 0, $previous);

                $this->code = '40001';
                $this->errorInfo = $errorInfo;
            }
        };

        return new QueryException($exception->connectionName, $exception->getSql(), $exception->getBindings(), $failure);
    }

    /**
     * Dispatch a package event once the outermost transaction on the connection
     * commits (now, when none is open), unless events are off for this change.
     */
    private static function dispatch(Connection $connection, object $event): void
    {
        if (! EventSwitch::enabled()) {
            return;
        }

        $dispatch = static function () use ($event): void {
            Event::dispatch($event);
        };

        Container::getInstance()->make(Transactions::class)->afterCommit($connection, $dispatch);
    }

    /**
     * The four columns that identify the bookmark of a pair.
     *
     * @return array{bookmarker_type: string, bookmarker_id: string, bookmarkable_type: string, bookmarkable_id: string}
     */
    private static function pair(Model $bookmarker, Model $bookmarkable): array
    {
        [$bookmarkerType, $bookmarkerId] = self::endpoint($bookmarker, 'bookmarker');
        [$bookmarkableType, $bookmarkableId] = self::endpoint($bookmarkable, 'bookmarkable');

        return [
            'bookmarker_type' => $bookmarkerType,
            'bookmarker_id' => $bookmarkerId,
            'bookmarkable_type' => $bookmarkableType,
            'bookmarkable_id' => $bookmarkableId,
        ];
    }

    /**
     * The morph type and key the bookmarks table stores for the model.
     *
     * @return array{0: string, 1: string}
     *
     * @throws InvalidArgumentException when the model is unsaved, or its type or key does not fit
     */
    private static function endpoint(Model $model, string $side): array
    {
        if (! $model->exists) {
            throw new InvalidArgumentException(MessageTranslator::get('unsaved_model', [
                'side' => self::side($side), 'model' => get_class($model),
            ]));
        }

        $key = self::key($model);

        if ($key === null) {
            throw new InvalidArgumentException(MessageTranslator::get('missing_key', [
                'side' => self::side($side), 'model' => get_class($model),
            ]));
        }

        if (mb_strlen($key) > self::KEY_LENGTH) {
            throw new InvalidArgumentException(MessageTranslator::get('key_too_long', [
                'side' => self::side($side), 'model' => get_class($model),
                'length' => mb_strlen($key), 'max' => self::KEY_LENGTH,
            ]));
        }

        $type = $model->getMorphClass();

        if (mb_strlen($type) > self::TYPE_LENGTH) {
            throw new InvalidArgumentException(MessageTranslator::get('type_too_long', [
                'side' => self::side($side), 'model' => get_class($model),
                'length' => mb_strlen($type), 'max' => self::TYPE_LENGTH,
            ]));
        }

        return [$type, $key];
    }

    /**
     * Whether the connection talks to MariaDB: through the `mariadb` driver, or
     * through the `mysql` driver, which still connects to a MariaDB server.
     */
    private static function isMariaDb(Connection $connection): bool
    {
        $driver = $connection->getDriverName();

        if ($driver === 'mariadb') {
            return true;
        }

        if ($driver !== 'mysql') {
            return false;
        }

        $version = $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);

        return is_string($version) && stripos($version, 'mariadb') !== false;
    }

    /**
     * The translated name of a side, for messages.
     */
    private static function side(string $side): string
    {
        return MessageTranslator::get('side_'.$side);
    }

    /**
     * Whether the model is saved and has a usable key.
     */
    private static function isPersisted(Model $model): bool
    {
        return $model->exists && self::key($model) !== null;
    }

    /**
     * The model key as the string the bookmarks table stores, or null when it has none.
     */
    private static function key(Model $model): ?string
    {
        return self::keyToString($model->getKey());
    }

    /**
     * A key as the string the bookmarks table stores, or null when it is not a usable key.
     */
    public static function keyToString(mixed $key): ?string
    {
        if (! is_int($key) && ! is_string($key) && ! $key instanceof Stringable) {
            return null;
        }

        $key = (string) $key;

        return $key === '' ? null : $key;
    }
}
