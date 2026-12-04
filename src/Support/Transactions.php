<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Support;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;

/**
 * Callbacks run once the outermost transaction commits, or once the level they
 * were registered at rolls back. Laravel's own after-commit support starts at 8.19.
 *
 * A transaction that began without a TransactionBeginning event does not
 * count as one: the transaction RefreshDatabase opens around a test (and
 * never commits) begins with the connection's event dispatcher unset, so a
 * test's own outermost transaction is the outermost one, as in Laravel's own
 * after-commit handling, and Event::fake() sees the events.
 *
 * Laravel lowers the transaction level without an event when a commit fails, so
 * an entry above the level a transaction ends at is treated as rolled back
 * before anything else runs: it never reaches a later, unrelated commit.
 *
 * @internal
 */
final class Transactions
{
    /**
     * @var array<string, array<int, array{level: int, commit: Closure|null, rollback: Closure|null}>>
     */
    private array $pending = [];

    /**
     * The levels of the open transactions that began with an event, by connection.
     *
     * @var array<string, array<int, int>>
     */
    private array $observed = [];

    /**
     * Run the callback after the transaction commits, or now when none is open.
     */
    public function afterCommit(ConnectionInterface $connection, Closure $callback): void
    {
        $name = self::name($connection);
        $level = $connection->transactionLevel();

        if ($level <= $this->unobserved($name, $level)) {
            $this->discardAbove($name, $level);
            $callback();

            return;
        }

        $this->push($connection, $callback, null);
    }

    /**
     * Run the callback if the current transaction level rolls back.
     */
    public function afterRollback(ConnectionInterface $connection, Closure $callback): void
    {
        $level = $connection->transactionLevel();

        if ($level > $this->unobserved(self::name($connection), $level)) {
            $this->push($connection, null, $callback);
        }
    }

    /**
     * A transaction beginning at a level means the earlier ones at that level or above have ended.
     */
    public function began(TransactionBeginning $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();

        $this->forgetAbove($name, $level - 1);
        $this->observed[$name][] = $level;
        $this->discardAbove($name, $level - 1);
    }

    public function committed(TransactionCommitted $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();

        // The transaction that committed was at $level + 1; anything above it ended unnoticed.
        $this->forgetAbove($name, $level);
        $this->discardAbove($name, $level + 1);

        if (! isset($this->pending[$name])) {
            return;
        }

        if ($level > $this->unobserved($name, $level)) {
            foreach ($this->pending[$name] as $index => $entry) {
                $this->pending[$name][$index]['level'] = min($entry['level'], $level);
            }

            return;
        }

        $entries = $this->pending[$name];
        unset($this->pending[$name]);

        foreach ($entries as $entry) {
            if ($entry['commit'] !== null) {
                ($entry['commit'])();
            }
        }
    }

    public function rolledBack(TransactionRolledBack $event): void
    {
        $name = (string) $event->connectionName;
        $level = $event->connection->transactionLevel();

        $this->forgetAbove($name, $level);

        if (! isset($this->pending[$name])) {
            return;
        }

        $this->discardAbove($name, $level);
    }

    /**
     * How many of the open levels, up to $level, began without an event: the
     * ones a test's RefreshDatabase opened. A level that began with an event
     * and ended unnoticed (a failed commit, a reconnection) is above $level,
     * so it is not counted.
     */
    private function unobserved(string $name, int $level): int
    {
        $observed = 0;

        foreach ($this->observed[$name] ?? [] as $began) {
            if ($began <= $level) {
                $observed++;
            }
        }

        return max(0, $level - $observed);
    }

    /**
     * Forget the observed levels above a level: those transactions ended.
     */
    private function forgetAbove(string $name, int $level): void
    {
        if (! isset($this->observed[$name])) {
            return;
        }

        $kept = array_values(array_filter($this->observed[$name], static fn (int $began): bool => $began <= $level));

        if ($kept === []) {
            unset($this->observed[$name]);
        } else {
            $this->observed[$name] = $kept;
        }
    }

    /**
     * Drop the entries registered above a level, running their rollback callbacks.
     */
    private function discardAbove(string $name, int $level): void
    {
        if (! isset($this->pending[$name])) {
            return;
        }

        $kept = [];
        $discarded = [];

        foreach ($this->pending[$name] as $entry) {
            if ($entry['level'] > $level) {
                $discarded[] = $entry;
            } else {
                $kept[] = $entry;
            }
        }

        if ($kept === []) {
            unset($this->pending[$name]);
        } else {
            $this->pending[$name] = $kept;
        }

        foreach ($discarded as $entry) {
            if ($entry['rollback'] !== null) {
                ($entry['rollback'])();
            }
        }
    }

    private function push(ConnectionInterface $connection, ?Closure $commit, ?Closure $rollback): void
    {
        $name = self::name($connection);
        $this->discardAbove($name, $connection->transactionLevel());

        $this->pending[$name][] = [
            'level' => $connection->transactionLevel(),
            'commit' => $commit,
            'rollback' => $rollback,
        ];
    }

    private static function name(ConnectionInterface $connection): string
    {
        return $connection instanceof \Illuminate\Database\Connection ? (string) $connection->getName() : '';
    }
}
