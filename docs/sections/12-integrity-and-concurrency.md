## Integrity and Concurrency

### The unique index

The `bookmarks_unique_pair` index on (`bookmarkable_type`, `bookmarkable_id`, `bookmarker_type`, `bookmarker_id`) is what keeps a pair to one row. When `bookmark()` tries to insert a pair that already has a row, the index refuses the insert, and the call reads that row and continues with it: it replaces the metadata you passed, or returns the row unchanged. Outside your own transaction, on MySQL, MariaDB and PostgreSQL, the call first ends the transaction the refused insert ran in and reads the row in a new one: on MySQL and MariaDB the refused insert keeps a shared lock on the row, and several calls that each held one while asking for the row's exclusive lock would deadlock one another.

Only a refusal by that index, or a unique violation while the pair's row exists, counts as "already bookmarked". Every other database error is thrown: a missing table, a lost connection, or a unique index of your own that refused the row. The package tells these apart from the SQLSTATE, the driver's error code and the driver's own error text, never from the exception message, which also holds the values of the statement: a key or morph type that quotes an index name cannot change the result.

### Transactions and retries

Each write runs in a transaction on the bookmark model's connection. Inside it, the insert runs in a savepoint, so a refused insert doesn't abort the transaction on PostgreSQL, and a row is locked (`FOR UPDATE`) before its metadata is compared and replaced, so a concurrent delete cannot slip in between. On MySQL, whose transactions read from a snapshot, that locking read also finds a row another request committed after your transaction started. On MariaDB the package looks the pair up before its transaction and then only inserts or reads with a lock, because MariaDB 11.6+ refuses a locking read of a row that changed after the transaction's snapshot.

When the database rolls a statement back to break a deadlock, a lock wait times out, MariaDB refuses a locking read because the row changed after the transaction's snapshot (error 1020, MariaDB 11.6+ with `innodb_snapshot_isolation`), or SQLite reports that the database is busy or locked, the package runs its transaction again after a short, growing, random pause, so the call still returns its normal result. One call runs at most five transactions, retries and new transactions after a refused insert together. Under heavy contention on one pair, such as many requests bookmarking, unbookmarking and toggling it at the same moment, all five can fail: the call then throws the last database error (or the `RuntimeException` below when the row kept disappearing), nothing it did is kept, and you can retry it. The error is recognized from the driver's SQLSTATE and error code, never from the exception message, which quotes your values. Inside your own transaction the database has already rolled your whole transaction back, so the error reaches you; run your transaction with retries:

```php
DB::transaction(function () use ($user, $post) {
    $user->bookmark($post, ['note' => 'Read later']);
    // ...
}, 3);
```

MariaDB's error 1020 reaches you as a `QueryException` with the code `40001` (serialization failure), so Laravel's retries treat it like a deadlock; `$exception->errorInfo[1]` is still `1020`. Laravel may wrap it in its `DeadlockException` when it ends your transaction; the `QueryException` is then `getPrevious()`.

### Concurrent writes of the same pair

| Situation | Result |
| --- | --- |
| Two requests bookmark a new pair at once | One row. One call creates it (`BookmarkCreated`), the other replaces its metadata (`BookmarkUpdated`) when it differs. Both return the row. |
| Two requests replace the metadata at once, with different objects | The last write wins, whole: the row holds one call's object, never a merge of both. |
| A bookmark and an unbookmark at once | Either the row is gone, or it exists with the metadata of the bookmark call. When the row keeps disappearing, `bookmark()` gives up after five tries with a `RuntimeException` rather than report a bookmark that isn't stored. |
| Two unbookmarks at once | One call deletes the row and returns `true`; the other returns `false`. |

### Toggling under concurrency

`toggleBookmark()` inserts first: when the insert works, the pair is now bookmarked and the call returns the bookmark. When the pair already has a bookmark, the call deletes it (outside your own transaction, in a new transaction, as for `bookmark()` above) and returns `null`. When another call deleted it first, the pair has none either way, and the call returns `null` without an event.

What is guaranteed:

- the table never holds two rows for a pair;
- every call returns the state it left the pair in;
- events are dispatched only for changes the call made.

What is not: two toggles of the same pair at the same moment don't simply cancel out. When a user's intent matters, as in a bookmark button, send the state the user wants and call `bookmark()` or `unbookmark()`.

### Tested databases

The test suite runs on SQLite, MySQL 8.4, MariaDB 11 and PostgreSQL 16, including tests that start several PHP processes, each with its own connection, bookmarking with different metadata, unbookmarking or toggling the same pair at the same moment, and toggling it 10 times each. On SQLite the database file serializes those writes; MySQL, MariaDB and PostgreSQL run them in parallel.
