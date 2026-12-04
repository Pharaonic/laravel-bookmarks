<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Pharaonic\Laravel\Bookmarks\Support\BookmarkManager;

/**
 * A query exception whose PDO errorInfo holds the SQLSTATE, the driver code and the driver's own text.
 *
 * @param  array<int, string>  $bindings
 */
function bookmarkQueryException(string $sqlState, ?int $driverCode, string $message, array $bindings = []): QueryException
{
    $pdo = new PDOException('SQLSTATE['.$sqlState.']: '.$message);
    $pdo->errorInfo = [$sqlState, $driverCode, $message];

    return new QueryException('testing', 'insert into "bookmarks" values (?)', $bindings, $pdo);
}

test('only unique violations are recognized', function (string $sqlState, ?int $driverCode, string $message, bool $unique) {
    $this->assertSame($unique, BookmarkManager::isUniqueViolation(bookmarkQueryException($sqlState, $driverCode, $message)));
})->with([
    'mysql duplicate entry' => ['23000', 1062, "Duplicate entry 'x' for key 'bookmarks_unique_pair'", true],
    'mysql not null' => ['23000', 1048, "Column 'bookmarker_id' cannot be null", false],
    'mysql foreign key' => ['23000', 1452, 'Cannot add or update a child row', false],
    'mysql gone away' => ['HY000', 2006, 'MySQL server has gone away', false],
    'pgsql unique violation' => ['23505', 7, 'ERROR:  duplicate key value violates unique constraint "bookmarks_unique_pair"', true],
    'pgsql not null' => ['23502', 7, 'ERROR:  null value in column "bookmarker_id"', false],
    'sqlite unique' => ['23000', 19, 'UNIQUE constraint failed: bookmarks.bookmarkable_type, bookmarks.bookmarkable_id', true],
    'sqlite unique, extended code' => ['23000', 2067, 'UNIQUE constraint failed: bookmarks.bookmarkable_type, bookmarks.bookmarkable_id', true],
    'sqlite not null' => ['23000', 19, 'NOT NULL constraint failed: bookmarks.bookmarker_id', false],
    'sqlite check quoting the unique text' => ['23000', 19, "CHECK constraint failed: x = 'UNIQUE constraint failed: '", false],
    'sqlite locked' => ['HY000', 5, 'database is locked', false],
    'unique code with another sqlstate' => ['HY000', 1062, "Duplicate entry 'x' for key 'bookmarks_unique_pair'", false],
    'sqlsrv duplicate key' => ['23000', 2627, "[Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Violation of UNIQUE KEY constraint 'bookmarks_unique_pair'.", true],
    'sqlsrv unique index' => ['23000', 2601, "[Microsoft][ODBC Driver 18 for SQL Server][SQL Server]Cannot insert duplicate key row in object 'dbo.bookmarks' with unique index 'bookmarks_unique_pair'.", true],
]);

test('bindings never make an error a unique violation', function () {
    // Laravel appends the statement with its bindings to the message.
    $exception = bookmarkQueryException('23000', 19, 'NOT NULL constraint failed: bookmarks.meta', ['UNIQUE constraint failed: bookmarks.meta']);

    $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
    $this->assertFalse(BookmarkManager::isUniqueViolation($exception));
});

test('the driver text is read from the pdo message without its text in error info', function () {
    $pdo = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: bookmarks.meta', 23000);
    $exception = new QueryException('testing', 'insert into "bookmarks" values (?)', ['UNIQUE constraint failed: bookmarks.meta'], $pdo);
    $exception->errorInfo = ['23000', 19];

    $this->assertFalse(BookmarkManager::isUniqueViolation($exception));

    $pdo = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: bookmarks.meta', 23000);
    $exception = new QueryException('testing', 'insert into "bookmarks" values (?)', [], $pdo);
    $exception->errorInfo = ['23000', 19];

    $this->assertTrue(BookmarkManager::isUniqueViolation($exception));
});
