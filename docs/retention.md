# Retention

How to remove old entries with `audit-log:prune` and what a prune leaves behind.

By default the log keeps everything. To remove old entries, choose a policy and schedule `audit-log:prune`.

`KeepFor` removes entries past an age:

```php
use Vimatech\AuditLog\Contracts\RetentionPolicy;
use Vimatech\AuditLog\Retention\KeepFor;

$this->app->bind(RetentionPolicy::class, fn () => KeepFor::years(2));
```

Run a dry run first:

```bash
php artisan audit-log:prune --dry-run     # how many, over which range, by which policy
php artisan audit-log:prune --chunk=500   # entries per statement, 1000 by default
```

`--chunk` takes any size. The command deletes up to an id instead of binding one value per entry, so no engine's placeholder limit applies.

## Your own policy

A policy only says where the cutoff is:

```php
public function cutoff(): ?DateTimeInterface;   // null keeps everything
```

The command does the deleting, so no policy has to reach past the trigger.

## The trace a prune leaves

Deleting is the one operation the log allows, and it leaves a trace. Every prune that reaches the deletion records an `audit_log.pruned` entry with the policy, the range, the number of entries removed and whether it ran to the end (`completed`). That is how a retention pass differs from an attempt to erase evidence.

## A prune that fails partway

Each chunk commits on its own, so a prune that fails partway (a lost connection, say) has already removed some entries. It still records that number with `completed: false` before the command fails. A prune whose first chunk fails records `removed: 0` and `completed: false`.

## How the delete path opens

Only the pruning session can open the delete path, never the server as a whole. PostgreSQL gates the trigger on a `SET LOCAL` setting, MySQL and MariaDB on a session variable. Neither outlives the connection, so a killed process leaves nothing open, and other connections stay refused throughout.

SQLite has no session state a trigger can read, so the trigger is dropped and recreated inside a transaction. DDL is transactional on SQLite, so a crash rolls back to a protected table, and the write lock keeps other connections out meanwhile.

## The gate is not a security boundary

That gate protects against accidents: a stray `DELETE`, an ORM call, a script on the wrong table. It does not stop a session that opens it on purpose. Any session can run `SET audit_log.pruning = 'on'` on PostgreSQL, or `SET @audit_log_pruning = 'on'` on MySQL and MariaDB, then delete entries without leaving an `audit_log.pruned` entry.

The `DELETE` privilege is what stops that: an account without it is refused whatever the setting says. Keep `DELETE` on the account behind `audit-log.pruning_connection`, and treat its credentials as able to erase the log.
