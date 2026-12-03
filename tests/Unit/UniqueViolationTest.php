<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Tests\Unit;

use Illuminate\Database\QueryException;
use PDOException;
use Pharaonic\Laravel\Bookmarks\Support\BookmarkManager;
use PHPUnit\Framework\TestCase;

class UniqueViolationTest extends TestCase
{
    /**
     * PDO's errorInfo: SQLSTATE, driver code, and the driver's own text.
     *
     * @return array<string, array{0: string, 1: int|null, 2: string, 3: bool}>
     */
    public function errors(): array
    {
        return [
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
        ];
    }

    /**
     * @dataProvider errors
     */
    public function test_only_unique_violations_are_recognized(string $sqlState, ?int $driverCode, string $message, bool $unique): void
    {
        $this->assertSame($unique, BookmarkManager::isUniqueViolation($this->exception($sqlState, $driverCode, $message)));
    }

    public function test_bindings_never_make_an_error_a_unique_violation(): void
    {
        // Laravel appends the statement with its bindings to the message.
        $exception = $this->exception('23000', 19, 'NOT NULL constraint failed: bookmarks.meta', ['UNIQUE constraint failed: bookmarks.meta']);

        $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        $this->assertFalse(BookmarkManager::isUniqueViolation($exception));
    }

    public function test_the_driver_text_is_read_from_the_pdo_message_without_its_text_in_error_info(): void
    {
        $pdo = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: bookmarks.meta', 23000);
        $exception = new QueryException('insert into "bookmarks" values (?)', ['UNIQUE constraint failed: bookmarks.meta'], $pdo);
        $exception->errorInfo = ['23000', 19];

        $this->assertFalse(BookmarkManager::isUniqueViolation($exception));

        $pdo = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: bookmarks.meta', 23000);
        $exception = new QueryException('insert into "bookmarks" values (?)', [], $pdo);
        $exception->errorInfo = ['23000', 19];

        $this->assertTrue(BookmarkManager::isUniqueViolation($exception));
    }

    /**
     * @param  array<int, string>  $bindings
     */
    private function exception(string $sqlState, ?int $driverCode, string $message, array $bindings = []): QueryException
    {
        $pdo = new PDOException('SQLSTATE['.$sqlState.']: '.$message);
        $pdo->errorInfo = [$sqlState, $driverCode, $message];

        return new QueryException('insert into "bookmarks" values (?)', $bindings, $pdo);
    }
}
