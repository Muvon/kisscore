# Database (Plugin\Data\DB)

MySQL database layer with connection pooling, parameter binding, and transaction support.

## Configuration

```yaml
# app/config/app.yml.tpl
mysql:
  shard:
    0: 'mysql:host=127.0.0.1;user=root;password=;dbname=myapp'
```

Multiple shards for horizontal scaling:

```yaml
mysql:
  shard:
    0: 'mysql:host=db1;user=app;password=secret;dbname=myapp'
    1: 'mysql:host=db2;user=app;password=secret;dbname=myapp'
```

## Queries

```php
use Plugin\Data\DB;

// SELECT — returns array of rows
$users = DB::query('SELECT * FROM users WHERE status = :status', [
    'status' => 'active',
]);

// INSERT — returns insert_id
$id = DB::query('INSERT INTO users (name, email) VALUES (:name, :email)', [
    'name' => 'John',
    'email' => 'john@example.com',
]);

// UPDATE — returns affected_rows
$affected = DB::query('UPDATE users SET status = :status WHERE id = :id', [
    'status' => 'inactive',
    'id' => 123,
]);

// DELETE
DB::query('DELETE FROM users WHERE id = :id', ['id' => 123]);
```

## Parameter Binding

Parameters use `:name` placeholders. Array values auto-expand for IN clauses:

```php
// Single value
DB::query('SELECT * FROM users WHERE id = :id', ['id' => 5]);

// Array expands to: WHERE id IN (1, 2, 3)
DB::query('SELECT * FROM users WHERE id IN (:ids)', ['ids' => [1, 2, 3]]);
```

## Transactions

```php
$result = DB::transaction(static function (): Result {
    $debited = DB::query('UPDATE accounts SET balance = balance - :amount WHERE id = :from AND balance >= :amount', [
        'amount' => 100, 'from' => 1,
    ]);
    if ($debited !== 1) {
        return err('e_debit_failed');
    }
    $credited = DB::query('UPDATE accounts SET balance = balance + :amount WHERE id = :to', [
        'amount' => 100, 'to' => 2,
    ]);
    return $credited === 1 ? ok() : err('e_account_not_found');
});

return $result;
```

A successful Result commits. A Result with a truthy `err` rolls back and is returned unchanged, including its context. An exception triggers rollback and is rethrown; if rollback itself fails, the connection is discarded.

Nested calls in the same coroutine share one transaction, not savepoints. The first nested failure forces rollback even if ignored or caught. If no exception escapes the outer callback, the transaction returns that failed Result or rethrows that exception. Only the outer call's rollback callback runs, once per rollback attempt.

MySQL deadlock error `1213` rolls back the whole InnoDB transaction. Lock wait timeout `1205` can do the same when `innodb_rollback_on_timeout` is enabled, so the framework treats both as fatal to the current shard-0 transaction. Even if the callback catches the exception, later shard-0 queries throw the original exception without sending SQL. If the callback returns, the outer transaction rethrows that same exception instead of committing. The framework does not retry either error.

Transactions apply to shard 0 only. Unlike the previous behavior, returning an error no longer throws `ResultError`; consume or return the Result instead of catching that exception. PHP 8.5 warns if the Result is discarded without an explicit `(void)` cast.

## Sharding

Query a specific shard:

```php
DB::query('SELECT * FROM orders WHERE id = :id', ['id' => 42], $shard_id);
```

## Connection Management

Connections are pooled per-shard and auto-reconnect on failure. `DB::ping()` tests the connection.

`DB::disconnect()` closes every connection and drops the pool. If called during a transaction, it makes
`DB::inTransaction()` false immediately, but shard-0 queries and new transactions stay blocked until the outer
call exits. An earlier deadlock or timeout exception is preserved; otherwise the guard throws a disconnect
exception. Call it before forking, outside a transaction — a child that
inherits a live mysqli socket shares it with the parent and corrupts the wire protocol for both:

```php
$rows = SomeModel::getList();  // opens a connection
DB::disconnect();              // close it before we fork
for ($i = 0; $i < $workers; $i++) {
  (new Process(fn() => /* child opens its own connection on first query */))->start();
}
```
