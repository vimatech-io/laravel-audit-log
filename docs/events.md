# Events

The `AuditEntryRecorded` event and when it fires.

`Vimatech\AuditLog\Events\AuditEntryRecorded` is dispatched once an entry is committed, whichever path wrote it: `Audit::record()`, the fluent builder, the `Auditable` trait, or the `audit_log.pruned` entry of `audit-log:prune`. It carries the `AuditEntry`:

```php
use Vimatech\AuditLog\Events\AuditEntryRecorded;

Event::listen(function (AuditEntryRecorded $event): void {
    // $event->entry
});
```

A listener that throws does so after the commit. It cannot abort the transaction that recorded the entry.

## Inside a transaction

If the entry is written inside a transaction on its own connection, the event waits for the commit. An entry that is rolled back, savepoint included, is never announced. So a listener never forwards an action that did not happen, and a queued listener never looks up a row that does not exist.

## On a dedicated connection

The entry is not part of the business transaction. Unless a transaction is open on that dedicated connection itself, the event fires as soon as the entry is written. It stays announced if the business transaction rolls back later, just as the entry stays in the table.
