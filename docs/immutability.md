# Immutability

How entries are protected from change, what stays reachable, and how connections and transactions affect the log.

An entry cannot be changed or deleted by accident. The model refuses it, and a database trigger refuses a raw statement.

- Updating or deleting an entry through a model throws `AuditEntryIsImmutable`.
- So does every query builder method that writes without loading a row: `update()`, `delete()`, `forceDelete()`, `truncate()`, `upsert()`, `increment()`, `decrement()`, `incrementEach()` and `decrementEach()`.
- A raw statement that bypasses Eloquent hits a database trigger and fails with `audit log is append-only`.

The triggers are not optional. The migration installs them, and refuses to run on a driver that cannot carry them, rather than leave a log that only looks append-only. Supported drivers: PostgreSQL, MySQL, MariaDB and SQLite.

## What remains reachable

| Path | PostgreSQL | MySQL / MariaDB | SQLite |
|---|---|---|---|
| `UPDATE`, `DELETE` | blocked | blocked | blocked |
| `TRUNCATE` | blocked, statement-level trigger | **not blockable**, it is a drop and recreate no trigger observes | n/a, compiled to `DELETE` and blocked |
| `REPLACE`, `INSERT OR REPLACE` | n/a | blocked by the delete trigger, **passes** while the pruning variable is set | **passes** unless `PRAGMA recursive_triggers = ON` |
| `DROP TABLE`, renaming, disabling the trigger | privileges | privileges | **no privileges**: anyone who can write the file can do it |

The bold cells are properties of the engine, not choices of this package:

- **MySQL and MariaDB:** `TRUNCATE` needs the `DROP` privilege, so withhold it from the application account. `REPLACE` rewrites an existing entry once a session has set `@audit_log_pruning` (see [Retention](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/retention.md)). That is one more reason to keep `DELETE` away from the application account.
- **SQLite:** `REPLACE` skips delete triggers unless recursive triggers are enabled on the connection, and Laravel does not enable them. SQLite also has no accounts, so protecting the file is the only protection.

## Append-only, not tamper-proof

The log is append-only, not tamper-proof. An account that can insert can add an entry with any action, actor, tenant and `occurred_at`. A forged, backdated entry looks like any other, because nothing chains the entries cryptographically.

On any engine, an account that can drop the table or the trigger can defeat the log. So can an account allowed to `DELETE` from it (see [Retention](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/retention.md)).

## Use a restricted account

Give the application an account that can insert and select, and nothing more, on a dedicated connection (`audit-log.connection`). Give `audit-log:prune` its own account through `audit-log.pruning_connection`:

```php
// config/audit-log.php
'connection' => 'audit',              // INSERT, SELECT on the entries table
'pruning_connection' => 'audit_prune', // SELECT, DELETE, used by audit-log:prune alone
```

- On PostgreSQL the application account also needs `USAGE` on the table's id sequence.
- SQLite has no accounts, so a separate pruning connection protects nothing there.
- The pruning connection must reach the same database as `audit-log.connection`, with the same table prefix. The command deletes from the table it finds there and records its `audit_log.pruned` entry through the other connection.

## Transactions

A dedicated connection changes more than privileges: it changes what a rollback does to the entry.

- **Default connection:** `Audit::record()` runs inside the transaction your business logic already opened. If a `DB::transaction()` later throws, the entry rolls back with it, and the log matches the database.
- **Dedicated connection:** the insert runs in its own session and transaction, so it survives a rollback of the business transaction. The log then says an action happened, even though from the application's point of view it never did.

Neither is wrong, and they are not interchangeable. Use the default connection when the log must match the data. Use a dedicated one when the log must survive whatever happens to the business transaction. `AuditEntryRecorded` follows the same rule: see [Events](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/events.md).

## When the entry cannot be written

The package never swallows the failure: the exception reaches the caller, on any connection. What happens to the business write depends only on whether it shares a transaction with the entry.

- **Inside a `DB::transaction()`:** the exception rolls it back, on the default and on a dedicated connection alike. Neither the change nor its entry exist.
- **Outside a transaction:** the business row was already committed when the `Auditable` event fired. The change stays, unaudited, and the request fails.

If a change without its entry is not acceptable, wrap the writes you need audited in a transaction.
