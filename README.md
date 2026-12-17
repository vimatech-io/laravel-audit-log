<a href="https://vimatech.io/open-source">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://vimatech.io/packages/header/laravel-audit-log/dark.webp">
    <img alt="Laravel Audit Log" src="https://vimatech.io/packages/header/laravel-audit-log/light.webp">
  </picture>
</a>

# Append-only, tenant-aware audit log for Laravel

[![CI](https://github.com/vimatech-io/laravel-audit-log/actions/workflows/ci.yml/badge.svg)](https://github.com/vimatech-io/laravel-audit-log/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/vimatech/laravel-audit-log)](https://packagist.org/packages/vimatech/laravel-audit-log)
[![Total Downloads](https://img.shields.io/packagist/dt/vimatech/laravel-audit-log)](https://packagist.org/packages/vimatech/laravel-audit-log)
[![License](https://img.shields.io/packagist/l/vimatech/laravel-audit-log)](https://packagist.org/packages/vimatech/laravel-audit-log)

It tells you **who did what, to which record, in which tenant, and what changed**. Nobody can edit that answer afterwards.

## Why not an activity log?

Most activity-log packages are built for timelines, not for audit:

- No tenant column, so filtering by workspace goes through JSON.
- One "causer" only, while real apps have customers and staff on different guards, plus impersonation.
- Entries can be updated or deleted like any other row.

Laravel Audit Log fixes those three points and stops there.

## Features

| Feature | Supported |
|---|---|
| Polymorphic tenant, actor, impersonator, subject | Yes |
| Actor guard recorded (`web`, `admin`, …) | Yes |
| Immutable rows at the model level | Yes |
| Immutable rows at the database level (PostgreSQL, MySQL/MariaDB, SQLite triggers) | Yes |
| Explicit `Audit::record()` and fluent builder | Yes |
| Automatic diff for Eloquent models (`Auditable`) | Yes |
| Hidden, non-visible and excluded attributes kept out of the log | Yes |
| Request context middleware (actor, request id, ip, user agent) | Yes |
| Query scopes | Yes |
| Retention policy contract, `audit-log:prune` | Yes |
| UI, exports, dashboards | No, deliberately |
| Cryptographic chaining of entries | No, not yet |

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13
- PostgreSQL 11 or later, MySQL, MariaDB or SQLite

## Installation

```bash
composer require vimatech/laravel-audit-log
php artisan vendor:publish --tag=audit-log-migrations
php artisan migrate
```

Publish the config to rename the table, use a dedicated connection, swap the model, list guards, require a tenant on every entry or choose a retention policy:

```bash
php artisan vendor:publish --tag=audit-log-config
```

### Register the middleware

Add `SetAuditContext` to the route groups where actions happen:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->web(append: [\Vimatech\AuditLog\Http\Middleware\SetAuditContext::class]);
    $middleware->api(append: [\Vimatech\AuditLog\Http\Middleware\SetAuditContext::class]);
    $middleware->appendToGroup('admin', \Vimatech\AuditLog\Http\Middleware\SetAuditContext::class);
})
```

It must run after the session starts. `$middleware->append()` puts it on the global stack, which runs before `StartSession`. A session guard returns no user at that point, so every entry is recorded with no actor, and nothing warns you.

### On PostgreSQL

Use version 11 or later. The trigger uses `EXECUTE FUNCTION`. On PostgreSQL 10 and earlier the migration fails with a syntax error.

### On MySQL and MariaDB

If binary logging is on (the default on most managed hosts), creating the trigger needs the `SUPER` privilege. Do one of these before you migrate:

- Grant `SUPER` to the account that runs the migration.
- Set `log_bin_trust_function_creators = 1` on the server.

Without either, the migration fails with MySQL error 1419. It never skips the trigger silently.

### On SQLite

No extra privilege is needed.

## Upgrading

Coming from 1.0? Version 1.1.0 changes some calls and behaviours, and you must republish the migration. Read the [1.1.0 entry](https://github.com/vimatech-io/laravel-audit-log/blob/main/CHANGELOG.md) before you upgrade.

## Quick start

Record one entry, then read it back for one tenant. The middleware from Installation fills the actor, the request id, the ip and the user agent.

```php
use Vimatech\AuditLog\Facades\Audit;
use Vimatech\AuditLog\Models\AuditEntry;

Audit::action('quota.overridden')
    ->on($workspace)                       // the subject
    ->inTenant($workspace)
    ->from(['properties' => 5])
    ->to(['properties' => 12])
    ->because('Pilot customer')
    ->record();

$entries = AuditEntry::query()
    ->forTenant($workspace)
    ->latestFirst()
    ->paginate();
```

## Recording

### The plain call and the fluent builder

```php
Audit::record('workspace.suspended', $workspace, reason: 'Chargeback');
```

The fluent builder from the quick start does the same, and lets you add `from()`, `to()` and `withMetadata()`.

### What the middleware fills

The middleware fills the actor, the actor guard, the request id, the ip and the user agent on the request-scoped `AuditContext`. It never resolves the tenant, the impersonator or the reason, because only your application knows them. Set them in your tenancy and impersonation layers. In jobs and commands, set the whole context by hand:

```php
app(AuditContext::class)->inTenant($workspace)->actingAs($admin, 'admin')->because('Nightly reconciliation');
```

Your tenancy and impersonation layers can run before or after `SetAuditContext`. The middleware sets the actor and the request data, and keeps whatever the current request already put on the context.

### The request id header

The request id is the incoming `X-Request-Id` header when there is one, as sent. A client can put any value there, another request's id included. So `request_id` proves nothing unless a proxy you control sets that header.

Set `audit-log.trust_request_id_header` to `false` to ignore the header and generate a UUID for every request.

### Cleaning of client values

The middleware cleans the two values the client controls, the `X-Request-Id` header and the user agent, so a header can never make the audit write fail. It does three things:

- It replaces invalid UTF-8 bytes.
- It removes control and invisible formatting characters (NUL, terminal escapes, bidirectional overrides, zero-width characters, line and paragraph separators).
- It cuts the request id to 64 characters and the user agent to 1,024 (`AuditEntry::USER_AGENT_LENGTH`).

A request id you set yourself through `AuditContext::fromRequest()` is not cut. Above 64 characters it raises `AuditValueTooLong`.

### Context under workers

The context is cleared when the application terminates and between two queued jobs. Nothing leaks into the next request or job under Octane, FrankenPHP or a queue worker.

If a runtime ever skipped that, the middleware still clears what a previous request left behind. In that case only, anything set before the middleware in the new request is cleared too. When you control the order, set the tenant and the impersonator after `SetAuditContext`.

### Commands and scheduled tasks

Set the context inside the command or the task, not before calling it. Each command, started by `php artisan` or `Artisan::call()`, starts with an empty context. So does each task that `schedule:run` runs in-process (a `$schedule->call()` closure, for example). The caller's context comes back when it ends, even if it throws.

A sub-command started with `$this->call()` shares its parent's context.

### In your tests

Laravel fires the console events this relies on only outside unit tests. In your own tests, `Artisan::call()` inherits the caller's context. Use `Illuminate\Foundation\Testing\WithConsoleEvents` to restore the production behaviour.

## Tenant resolution

The tenant comes from three sources, in this order: the one passed to the call, the subject's own if it implements `ProvidesAuditTenant`, then the one on `AuditContext`.

```php
final class Lease extends Model implements ProvidesAuditTenant
{
    public function auditTenant(): ?Model
    {
        return $this->workspace;
    }
}
```

The context covers entries with no subject, such as `user.logged_in` or `export.generated`. Without it they would get an empty `tenant_id` and never show up in a `forTenant()` query.

### An action with no tenant

If an action really belongs to no tenant, say so. That is different from forgetting:

```php
Audit::action('backup.completed')->withoutTenant()->record();
Audit::action('lease.exported')->on($lease)->withoutTenant()->record();  // not the lease's tenant
```

`withoutReason()` does the same for the reason when the context carries one. In the fluent builder, `inTenant()` and `because()` take a value, never null.

### When auditTenant() returns null

The entry falls back to the tenant on `AuditContext`. So a record that belongs to no tenant, edited by someone working inside tenant A, is recorded under tenant A. Its `before` and `after` appear in tenant A's `forTenant()` view.

To keep such a record out of every tenant's view, record its changes with `withoutTenant()` instead of using the trait.

### Requiring a tenant

Set `audit-log.require_tenant` to refuse any entry where no source produced a tenant. It is off by default, because a null tenant is a true record of an action that had none, and not every app is multi-tenant. Turn it on to catch the call site that forgot. The deliberate exceptions call `withoutTenant()`.

## Automatic diffs

```php
use Vimatech\AuditLog\Concerns\Auditable;

final class Lease extends Model implements ProvidesAuditTenant
{
    use Auditable;

    protected $hidden = ['tenant_phone'];          // never logged
    protected array $auditExclude = ['workspace_id']; // never logged either
}
```

The trait records `lease.created`, `lease.updated` (changed attributes only, with `before` and `after`) and `lease.deleted`. Models using `SoftDeletes` also get `lease.restored` and `lease.force_deleted`. A force delete never produces a duplicate `lease.deleted`.

Timestamps, `password`, `remember_token`, hidden attributes and `$auditExclude` never reach the log. If a model lists its serializable attributes in `$visible`, only those are recorded, minus the exclusions above. Keys are sorted, so two identical changes produce identical diffs.

### Binary values

Values are recorded as stored in the database (raw attributes, before casting). A value that is not valid UTF-8, such as a binary column, cannot go into JSON. It is recorded as `{"binary": {"bytes": 1024, "sha256": "…"}}`. The entry shows that it changed, without carrying the bytes.

The same applies to binary values you pass yourself in `from()`, `to()` or `withMetadata()`. Only strings and nested arrays are inspected. An object in the metadata is encoded as is, and fails if it carries invalid UTF-8. A stream (how PostgreSQL returns a `bytea` column) is read entirely into memory to compute the digest.

### Writes that are not recorded

Only writes made through a model instance are recorded, because only they fire model events.

- `saveQuietly()`, `deleteQuietly()` and anything inside `Model::withoutEvents()` fire none, so they leave no entry.
- A mass write on the query builder changes the table without a single entry: `Lease::query()->where(...)->update([...])`, `->delete()`, `insert()`, `upsert()`, `increment()` or a raw statement.

Load the models and save or delete them one by one, or record the mass operation yourself with `Audit::record()`.

## Reading

```php
AuditEntry::query()
    ->forTenant($workspace)
    ->forSubject($lease)
    ->byActor($user)
    ->forAction(['lease.updated', 'lease.deleted'])
    ->between($from, $until)
    ->latestFirst()
    ->paginate();
```

### Scope every query

**Reading is not isolated for you.** `AuditEntry` has no global scope and no policy, so `AuditEntry::query()->latestFirst()->paginate()` in a tenant-facing controller returns every tenant's entries. Scope the query yourself, and authorize it like any other resource:

```php
AuditEntry::query()->forTenant($workspace)->latestFirst()->paginate();
AuditEntry::query()->forCurrentTenant()->latestFirst()->paginate();   // the tenant on AuditContext
```

`forCurrentTenant()` throws when the context has no tenant, instead of returning everything.

There is no global scope on purpose. It would filter on ambient state, so the same query would answer differently depending on who asked. An audit log that quietly hides rows is worse than one that shows too many.

## Immutability

An entry cannot be changed or deleted by accident. The model refuses it, and a database trigger refuses a raw statement.

- Updating or deleting an entry through a model throws `AuditEntryIsImmutable`.
- So does every query builder method that writes without loading a row: `update()`, `delete()`, `forceDelete()`, `truncate()`, `upsert()`, `increment()`, `decrement()`, `incrementEach()` and `decrementEach()`.
- A raw statement that bypasses Eloquent hits a database trigger and fails with `audit log is append-only`.

The triggers are not optional. The migration installs them, and refuses to run on a driver that cannot carry them, rather than leave a log that only looks append-only. Supported drivers: PostgreSQL, MySQL, MariaDB and SQLite.

### What remains reachable

| Path | PostgreSQL | MySQL / MariaDB | SQLite |
|---|---|---|---|
| `UPDATE`, `DELETE` | blocked | blocked | blocked |
| `TRUNCATE` | blocked, statement-level trigger | **not blockable**, it is a drop and recreate no trigger observes | n/a, compiled to `DELETE` and blocked |
| `REPLACE`, `INSERT OR REPLACE` | n/a | blocked by the delete trigger, **passes** while the pruning variable is set | **passes** unless `PRAGMA recursive_triggers = ON` |
| `DROP TABLE`, renaming, disabling the trigger | privileges | privileges | **no privileges**: anyone who can write the file can do it |

The bold cells are properties of the engine, not choices of this package:

- **MySQL and MariaDB:** `TRUNCATE` needs the `DROP` privilege, so withhold it from the application account. `REPLACE` rewrites an existing entry once a session has set `@audit_log_pruning` (see Retention). That is one more reason to keep `DELETE` away from the application account.
- **SQLite:** `REPLACE` skips delete triggers unless recursive triggers are enabled on the connection, and Laravel does not enable them. SQLite also has no accounts, so protecting the file is the only protection.

### Append-only, not tamper-proof

The log is append-only, not tamper-proof. An account that can insert can add an entry with any action, actor, tenant and `occurred_at`. A forged, backdated entry looks like any other, because nothing chains the entries cryptographically yet.

On any engine, an account that can drop the table or the trigger can defeat the log. So can an account allowed to `DELETE` from it (see Retention).

### Use a restricted account

Give the application an account that can insert and select, and nothing more, on a dedicated connection (`audit-log.connection`). Give `audit-log:prune` its own account through `audit-log.pruning_connection`:

```php
// config/audit-log.php
'connection' => 'audit',              // INSERT, SELECT on the entries table
'pruning_connection' => 'audit_prune', // SELECT, DELETE, used by audit-log:prune alone
```

- On PostgreSQL the application account also needs `USAGE` on the table's id sequence.
- SQLite has no accounts, so a separate pruning connection protects nothing there.
- The pruning connection must reach the same database as `audit-log.connection`, with the same table prefix. The command deletes from the table it finds there and records its `audit_log.pruned` entry through the other connection.

### Transactions

A dedicated connection changes more than privileges: it changes what a rollback does to the entry.

- **Default connection:** `Audit::record()` runs inside the transaction your business logic already opened. If a `DB::transaction()` later throws, the entry rolls back with it, and the log matches the database.
- **Dedicated connection:** the insert runs in its own session and transaction, so it survives a rollback of the business transaction. The log then says an action happened, even though from the application's point of view it never did.

Neither is wrong, and they are not interchangeable. Use the default connection when the log must match the data. Use a dedicated one when the log must survive whatever happens to the business transaction. The tests cover both: `Audit::record()` inside a `DB::transaction()` that then throws leaves no entry on the default connection and keeps it on a dedicated one. `AuditEntryRecorded` follows the same rule (see Events).

### When the entry cannot be written

The package never swallows the failure: the exception reaches the caller, on any connection. What happens to the business write depends only on whether it shares a transaction with the entry.

- **Inside a `DB::transaction()`:** the exception rolls it back, on the default and on a dedicated connection alike. Neither the change nor its entry exist.
- **Outside a transaction:** the business row was already committed when the `Auditable` event fired. The change stays, unaudited, and the request fails.

If a change without its entry is not acceptable, wrap the writes you need audited in a transaction.

## Retention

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

### Your own policy

A policy only says where the cutoff is:

```php
public function cutoff(): ?DateTimeInterface;   // null keeps everything
```

The command does the deleting, so no policy has to reach past the trigger.

### The trace a prune leaves

Deleting is the one operation the log allows, and it leaves a trace. Every prune that reaches the deletion records an `audit_log.pruned` entry with the policy, the range, the number of entries removed and whether it ran to the end (`completed`). That is how a retention pass differs from an attempt to erase evidence.

### A prune that fails partway

Each chunk commits on its own, so a prune that fails partway (a lost connection, say) has already removed some entries. It still records that number with `completed: false` before the command fails. A prune whose first chunk fails records `removed: 0` and `completed: false`.

### How the delete path opens

Only the pruning session can open the delete path, never the server as a whole. PostgreSQL gates the trigger on a `SET LOCAL` setting, MySQL and MariaDB on a session variable. Neither outlives the connection, so a killed process leaves nothing open, and other connections stay refused throughout.

SQLite has no session state a trigger can read, so the trigger is dropped and recreated inside a transaction. DDL is transactional on SQLite, so a crash rolls back to a protected table, and the write lock keeps other connections out meanwhile.

### The gate is not a security boundary

That gate protects against accidents: a stray `DELETE`, an ORM call, a script on the wrong table. It does not stop a session that opens it on purpose. Any session can run `SET audit_log.pruning = 'on'` on PostgreSQL, or `SET @audit_log_pruning = 'on'` on MySQL and MariaDB, then delete entries without leaving an `audit_log.pruned` entry.

The `DELETE` privilege is what stops that: an account without it is refused whatever the setting says. Keep `DELETE` on the account behind `audit-log.pruning_connection`, and treat its credentials as able to erase the log.

## Events

`Vimatech\AuditLog\Events\AuditEntryRecorded` is dispatched once an entry is committed, whichever path wrote it: `Audit::record()`, the fluent builder, the `Auditable` trait, or the `audit_log.pruned` entry of `audit-log:prune`. It carries the `AuditEntry`:

```php
use Vimatech\AuditLog\Events\AuditEntryRecorded;

Event::listen(function (AuditEntryRecorded $event): void {
    // $event->entry
});
```

A listener that throws does so after the commit. It cannot abort the transaction that recorded the entry.

### Inside a transaction

If the entry is written inside a transaction on its own connection, the event waits for the commit. An entry that is rolled back, savepoint included, is never announced. So a listener never forwards an action that did not happen, and a queued listener never looks up a row that does not exist.

### On a dedicated connection

The entry is not part of the business transaction. Unless a transaction is open on that dedicated connection itself, the event fires as soon as the entry is written. It stays announced if the business transaction rolls back later, just as the entry stays in the table.

## Configuration

```php
// config/audit-log.php

return [
    'models' => [
        'entry' => \Vimatech\AuditLog\Models\AuditEntry::class,
    ],

    'tables' => [
        'entries' => 'audit_log_entries',
    ],

    // Database connection holding the entries table. Null means the default
    // connection. The migration and the append-only triggers follow this value.
    'connection' => null,

    // Database connection `audit-log:prune` deletes through. Null means the
    // connection above. Point it at an account allowed to DELETE on the entries
    // table, and leave the application's own account with INSERT and SELECT.
    'pruning_connection' => null,

    // Refuse to record an entry when no tenant could be resolved, from the argument,
    // from the subject's ProvidesAuditTenant, or from AuditContext. Off by default:
    // a null tenant is a faithful record of an action that had none, and not every
    // application is multi-tenant. Turn it on to catch the call site that forgot,
    // and mark the genuinely tenant-less ones with ->withoutTenant().
    'require_tenant' => false,

    // Guards inspected by the SetAuditContext middleware to resolve the acting user.
    // The first authenticated guard wins. Null means the default guard only.
    'guards' => null,

    // Use the X-Request-Id header as the entry's request id. The client can send
    // any value, including another request's id. Keep it on only when a proxy you
    // control sets or overwrites that header; turn it off to generate a fresh id
    // for every request.
    'trust_request_id_header' => true,

    // Request metadata captured with each entry. Turn either off to stop writing
    // that column, for example if the ip address is itself sensitive in your
    // jurisdiction.
    'capture' => [
        'ip' => true,
        'user_agent' => true,
    ],

    // Attributes never written to `before` / `after` by the Auditable trait, in
    // addition to the model's own $hidden attributes and $auditExclude.
    'always_exclude' => ['created_at', 'updated_at', 'deleted_at', 'password', 'remember_token'],

    // Retention policy resolved when running `audit-log:prune`. The default keeps
    // every entry. A policy carrying a value, such as KeepFor::days(730), cannot be
    // named here and still survive `config:cache`: bind RetentionPolicy in a service
    // provider instead.
    'retention' => \Vimatech\AuditLog\Retention\KeepForever::class,
];
```

### Sensitive attributes

`always_exclude` is the only exclusion applied by default: five columns. `$hidden` is read when the entry is written, so an attribute made visible at runtime with `makeVisible()` is logged.

Anything else is written to `before` and `after` as recorded: an email, a national ID, an `encrypted` attribute. To keep it out, list it in `$hidden` or `$auditExclude`, or leave it out of a `$visible` allowlist.

- An `encrypted` attribute is stored as ciphertext, but it is stored. Anyone who can read the table can decrypt it with `Crypt::decryptString()`.
- A `hashed` attribute other than `password` is logged as its hash. A short input, such as a PIN, can be brute-forced offline.

## Testing

```bash
composer check   # pint --test, phpstan, pest
```

## Changelog

See [CHANGELOG](https://github.com/vimatech-io/laravel-audit-log/blob/main/CHANGELOG.md).

## Contributing

Contributions are welcome. Run `composer test`, `composer analyse` and `composer format` before you open a pull request. See [CONTRIBUTING](https://github.com/vimatech-io/laravel-audit-log/blob/main/CONTRIBUTING.md).

## Security

Do not open a public issue for a vulnerability. Follow the [security policy](https://github.com/vimatech-io/laravel-audit-log/blob/main/SECURITY.md).

## License

MIT. See the [license file](https://github.com/vimatech-io/laravel-audit-log/blob/main/LICENSE).

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-audit-log), Senior Laravel Consultant for SaaS.
