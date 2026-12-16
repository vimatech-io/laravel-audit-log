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

It answers **who did what, to which record, in which tenant, and what changed**, and it guarantees that answer cannot be edited afterwards.

## Why not an activity log?

Most activity-log packages are built for timelines, not for audit:

- They have no first-class tenant column, so filtering by workspace goes through JSON.
- They know a single "causer", while real apps have customers *and* staff on different guards, plus impersonation.
- Their entries can be updated or deleted like any other row.

Laravel Audit Log is the small backend layer that fixes those three points and stops there.

## Requirements

- PHP 8.3 or later.
- Laravel 12 or 13.
- PostgreSQL 11 or later, if you use PostgreSQL. The append-only trigger is installed with `EXECUTE FUNCTION`, valid since PostgreSQL 11. On PostgreSQL 10 and earlier the migration fails outright with a syntax error.
- MySQL or MariaDB with binary logging on, the default in most managed environments: creating the append-only trigger needs the `SUPER` privilege. Grant it to the account that runs the migration, or set `log_bin_trust_function_creators = 1` on the server beforehand. Without either, the migration fails with MySQL error 1419, not a silent skip.
- SQLite needs no extra privilege.

## Feature Matrix

| Feature | Supported |
|---|---|
| Polymorphic tenant, actor, impersonator, subject | ✅ |
| Actor guard recorded (`web`, `admin`, …) | ✅ |
| Immutable rows at the model level | ✅ |
| Immutable rows at the database level (PostgreSQL, MySQL/MariaDB, SQLite triggers) | ✅ |
| Explicit `Audit::record()` and fluent builder | ✅ |
| Automatic diff for Eloquent models (`Auditable`) | ✅ |
| Hidden, non-visible and excluded attributes kept out of the log | ✅ |
| Request context middleware (actor, request id, ip, user agent) | ✅ |
| Query scopes | ✅ |
| Retention policy contract, `audit-log:prune` | ✅ |
| UI, exports, dashboards | ❌ deliberately |
| Cryptographic chaining of entries | ❌ not yet |

## Installation

```bash
composer require vimatech/laravel-audit-log
php artisan vendor:publish --tag=audit-log-migrations
php artisan migrate
```

Publish the config if you need to rename the table, use a dedicated database connection, swap the model, list guards, require a tenant on every entry or choose a retention policy:

```bash
php artisan vendor:publish --tag=audit-log-config
```

Register the middleware on the route groups where actions happen:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->web(append: [\Vimatech\AuditLog\Http\Middleware\SetAuditContext::class]);
    $middleware->api(append: [\Vimatech\AuditLog\Http\Middleware\SetAuditContext::class]);
    $middleware->appendToGroup('admin', \Vimatech\AuditLog\Http\Middleware\SetAuditContext::class);
})
```

It has to run after the session has started. `$middleware->append()` puts it on the global stack instead, which runs before `StartSession`, and a session guard asked for a user at that point returns none: every entry is then recorded with no actor, and nothing reports it.

## Recording

```php
use Vimatech\AuditLog\Facades\Audit;

Audit::action('quota.overridden')
    ->on($workspace)                       // subject
    ->from(['properties' => 5])
    ->to(['properties' => 12])
    ->because('Pilot customer, ticket SUP-42')
    ->record();

// or the plain call
Audit::record('workspace.suspended', $workspace, reason: 'Chargeback');
```

The middleware fills the actor, the actor guard, the request id, the ip and the user agent on the request-scoped `AuditContext`. The request id is the incoming `X-Request-Id` header when there is one, as sent: a client can put any value there, another request's id included, so an entry's `request_id` proves nothing unless a proxy you control sets that header. Set `audit-log.trust_request_id_header` to `false` to ignore it and generate a UUID for every request instead. Both values the client controls, the `X-Request-Id` header and the user agent, are cleaned before they reach the context, so a header can never make the audit write fail: invalid UTF-8 bytes are replaced, control and invisible formatting characters (NUL, terminal escapes, bidirectional overrides, zero-width characters, line and paragraph separators) are removed, and the result is cut to 64 characters for the request id and 1,024 for the user agent (`AuditEntry::USER_AGENT_LENGTH`). A request id you set yourself through `AuditContext::fromRequest()` is not cut: longer than 64 characters, it raises `AuditValueTooLong`. The tenant, the impersonator and the reason are never resolved for you, because only your application knows where they come from: set them yourself, in your tenancy and impersonation layers, and set the whole context by hand in jobs and commands.

```php
app(AuditContext::class)->inTenant($workspace)->actingAs($admin, 'admin')->because('Nightly reconciliation');
```

Your tenancy and impersonation layers may run before or after `SetAuditContext`: the middleware sets the actor and the request data, and keeps whatever the current request already put on the context. The context is cleared when the application terminates and between two queued jobs, so nothing carries over to the next request or the next job under Octane, FrankenPHP or a queue worker. If a runtime ever skipped that, the middleware still clears what a previous request left behind before filling the context. In that case only, anything set before the middleware in the new request is cleared with it, so prefer setting the tenant and the impersonator after `SetAuditContext` when you control the order.

Commands and scheduled tasks get the same isolation inside one process. Each command, whether started by `php artisan` or by `Artisan::call()`, and each task that `schedule:run` runs in-process (a `$schedule->call()` closure, for example) starts from an empty context, and the caller's context is given back when it ends, even if it throws. Set the context inside the command or the task, not before calling it. A sub-command started with `$this->call()` from inside a command is part of that command and shares its context. Laravel only fires the console events this relies on outside unit tests: in your own test suite `Artisan::call()` inherits the caller's context unless the test uses `Illuminate\Foundation\Testing\WithConsoleEvents`, which restores the production behaviour.

### Tenant resolution

Three sources, in order: the tenant passed to the call, then the subject's own if it implements `ProvidesAuditTenant`, then the one on `AuditContext`.

```php
final class Lease extends Model implements ProvidesAuditTenant
{
    public function auditTenant(): ?Model
    {
        return $this->workspace;
    }
}
```

The context is what covers the entries that have no subject, `user.logged_in` or `export.generated`, which would otherwise land with an empty `tenant_id` and never appear in a `forTenant()` query.

An action that genuinely belongs to no tenant says so, and that is different from not having thought about it:

```php
Audit::action('backup.completed')->withoutTenant()->record();
Audit::action('lease.exported')->on($lease)->withoutTenant()->record();  // not the lease's tenant
```

`withoutReason()` does the same for the reason, against a context that carries one. In the fluent builder, `inTenant()` and `because()` take a value, never null: null used to mean "fall back", so there was no way to say "none".

A subject that returns `null` from `auditTenant()` does not end the cascade: the entry falls back to the tenant on `AuditContext`. A record that belongs to no tenant, edited by someone working inside tenant A, is therefore recorded under tenant A, and its `before` and `after` show up in tenant A's `forTenant()` view. If such a record must stay out of every tenant's view, record its changes with `withoutTenant()` explicitly rather than relying on the trait.

Set `audit-log.require_tenant` to refuse any entry where none of the three sources produced a tenant. It is off by default: a null tenant is a faithful record of an action that had none, and not every application is multi-tenant. Turned on, it catches the call site that forgot, and the deliberate exceptions are the ones that called `withoutTenant()`.

### Automatic diffs

```php
use Vimatech\AuditLog\Concerns\Auditable;

final class Lease extends Model implements ProvidesAuditTenant
{
    use Auditable;

    protected $hidden = ['tenant_phone'];          // never logged
    protected array $auditExclude = ['workspace_id']; // never logged either
}
```

`lease.created`, `lease.updated` (changed attributes only, with `before` and `after`) and `lease.deleted` are recorded. Models using `SoftDeletes` also get `lease.restored` and `lease.force_deleted`, and a force delete never produces a duplicate `lease.deleted`. Timestamps, `password`, `remember_token`, hidden attributes and `$auditExclude` never reach the log. A model that lists its serializable attributes in `$visible` instead has only those recorded, minus the exclusions above. Keys are sorted so two identical changes produce identical diffs.

Values are recorded as stored in the database (raw attributes, before casting). A value that is not valid UTF-8, a binary column for example, cannot go into JSON: it is recorded as `{"binary": {"bytes": 1024, "sha256": "…"}}`, so the entry shows that it changed and what it was without carrying the bytes. The same applies to binary values you pass yourself in `from()`, `to()` or `withMetadata()`. Only strings and nested arrays are inspected: an object in the metadata is encoded as it is, and fails like before if it carries invalid UTF-8. A stream (how PostgreSQL returns a `bytea` column) is read entirely into memory to compute the digest.

Only writes made through a model instance are recorded, because they are the only ones that fire model events. `saveQuietly()`, `deleteQuietly()` and anything run inside `Model::withoutEvents()` fire none, so they leave no entry either. A mass write on the query builder, `Lease::query()->where(...)->update([...])` or `->delete()`, and `insert()`, `upsert()`, `increment()` or a raw statement, change the table without a single entry. Load the models and save or delete them one by one, or record the mass operation yourself with `Audit::record()`.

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

**Reading is not isolated for you.** There is no global scope and no policy on `AuditEntry`, so `AuditEntry::query()->latestFirst()->paginate()` in a tenant-facing controller returns every tenant's entries. Scope the query yourself, and authorize it like any other resource:

```php
AuditEntry::query()->forTenant($workspace)->latestFirst()->paginate();
AuditEntry::query()->forCurrentTenant()->latestFirst()->paginate();   // the tenant on AuditContext
```

`forCurrentTenant()` throws when the context carries no tenant rather than returning everything. That is the whole reason there is no global scope here: one would filter on ambient state, so the same query would answer differently depending on who asked, and an audit log that quietly hides rows is worse than one that shows too many. The choice is left where it is visible.

## Immutability

Every write path the package owns is closed. Updating or deleting an entry through a model throws `AuditEntryIsImmutable`, and so does every query builder method that writes without loading a row, which no model event would have seen: `update()`, `delete()`, `forceDelete()`, `truncate()`, `upsert()`, `increment()`, `decrement()`, `incrementEach()` and `decrementEach()`. A raw statement that goes around Eloquent entirely hits a database trigger and fails with `audit log is append-only`.

The triggers are not optional: the migration installs them and refuses to run on a driver that cannot carry them, rather than leaving a log that only looks append-only. The supported drivers are PostgreSQL, MySQL, MariaDB and SQLite.

What remains reachable, per engine:

| Path | PostgreSQL | MySQL / MariaDB | SQLite |
|---|---|---|---|
| `UPDATE`, `DELETE` | blocked | blocked | blocked |
| `TRUNCATE` | blocked, statement-level trigger | **not blockable**, it is a drop and recreate no trigger observes | n/a, compiled to `DELETE` and blocked |
| `REPLACE`, `INSERT OR REPLACE` | n/a | blocked by the delete trigger, **passes** while the pruning variable is set | **passes** unless `PRAGMA recursive_triggers = ON` |
| `DROP TABLE`, renaming, disabling the trigger | privileges | privileges | **no privileges**: anyone who can write the file can do it |

The holes in bold are properties of the engine, not choices. On MySQL, `TRUNCATE` needs the `DROP` privilege: withhold it from the application account. On SQLite, `REPLACE` skips delete triggers unless recursive triggers are enabled on the connection, which Laravel does not do for you, and it has no accounts at all: protecting the file is the only protection. On MySQL and MariaDB, `REPLACE` rewrites an existing entry once a session has set `@audit_log_pruning` (see Retention), which is one more reason to keep `DELETE` away from the application account.

The log is append-only, not tamper-proof. An account that can insert can add an entry with any action, any actor, any tenant and any `occurred_at`, so a forged entry backdated among real ones looks like any other: nothing chains the entries cryptographically yet. Whatever the engine, an account that can drop the table or the trigger can defeat the log, and so can an account that may `DELETE` from it (see Retention below). Give the application an account that can insert and select, and nothing more, on a dedicated connection with `audit-log.connection`, and give `audit-log:prune` its own account through `audit-log.pruning_connection`:

```php
// config/audit-log.php
'connection' => 'audit',              // INSERT, SELECT on the entries table
'pruning_connection' => 'audit_prune', // SELECT, DELETE, used by audit-log:prune alone
```

On PostgreSQL the application account also needs `USAGE` on the table's id sequence. SQLite has no accounts, so there a separate pruning connection separates nothing. The pruning connection must reach the same database as `audit-log.connection` and use the same table prefix: the command deletes from the table it finds there, and records its `audit_log.pruned` entry through the other one.

### Transactions

A dedicated connection changes more than privileges: it changes what a rollback does to the entry. On the default connection, `Audit::record()` runs inside whatever transaction the business logic already opened, so a `DB::transaction()` that later throws rolls the audit entry back with it: the log then agrees with what is actually in the database. On a dedicated connection, the insert happens on a separate database session with its own transaction, so it survives a rollback of the business transaction: the log then asserts that an action was taken even though, from the application's point of view, it never happened.

Neither behavior is wrong, but they are not interchangeable. Choose the default connection when the log must agree with the data, and the dedicated connection when the log must survive whatever happens to the business transaction. The test suite covers both: `Audit::record()` inside a `DB::transaction()` that then throws leaves no entry on the default connection, and leaves the entry in place on a dedicated connection. The same holds for `AuditEntryRecorded` (see Events).

When the entry cannot be written, the package never swallows the failure: the exception reaches the caller, whatever the connection. What happens to the business write depends only on whether it shares a transaction with the entry. Inside a `DB::transaction()`, the exception rolls it back, on the default connection and on a dedicated one alike, so neither the change nor its entry exist. Outside a transaction, the business row was already committed when the `Auditable` event fired: the change stays, unaudited, and the request fails. Wrap the writes you need audited in a transaction if a change without its entry is not acceptable.

## Retention

The default policy keeps everything. `KeepFor` removes entries past an age:

```php
use Vimatech\AuditLog\Contracts\RetentionPolicy;
use Vimatech\AuditLog\Retention\KeepFor;

$this->app->bind(RetentionPolicy::class, fn () => KeepFor::years(2));
```

A policy only answers where the boundary is:

```php
public function cutoff(): ?DateTimeInterface;   // null keeps everything
```

The command owns the deletion, so no policy has to reach past the trigger. Schedule `audit-log:prune`, and look before you leap:

```bash
php artisan audit-log:prune --dry-run     # how many, over which range, by which policy
php artisan audit-log:prune --chunk=500   # entries per statement, 1000 by default
```

Deleting is the one operation the log allows, and it leaves its own trace: every prune that reaches the deletion records an `audit_log.pruned` entry carrying the policy, the range, the number of entries removed and whether it ran to the end (`completed`). Each chunk is committed on its own, so a prune that fails partway, a lost connection for example, has already removed some entries: it still records that number with `completed: false` before the command fails, and a prune whose first chunk fails records `removed: 0`, `completed: false`. A retention pass and an attempt to erase evidence are otherwise indistinguishable. `--chunk` takes any size: the command deletes up to an id rather than binding one value per entry, so no engine's placeholder limit applies.

The delete path opens for the pruning database session alone, never for the server: PostgreSQL gates the trigger on a `SET LOCAL` setting, MySQL and MariaDB on a session variable. Neither survives the connection, so a killed process leaves nothing open and a concurrent connection is refused throughout. SQLite has no session state a trigger can read, so there the trigger is dropped and recreated inside a transaction: DDL is transactional on SQLite, so a crash rolls back to a protected table, and the write lock keeps every other connection out meanwhile.

That gate protects against accidents: a stray `DELETE`, an ORM call, a script that forgot what table it was on. It does not stop a session that chooses to open it. Any session can run `SET audit_log.pruning = 'on'` on PostgreSQL or `SET @audit_log_pruning = 'on'` on MySQL and MariaDB, then delete entries without leaving an `audit_log.pruned` entry. What stops that is the `DELETE` privilege: an account that does not hold it is refused whatever the setting says. Keep `DELETE` on the account behind `audit-log.pruning_connection`, and treat its credentials as able to erase the log.

## Events

`Vimatech\AuditLog\Events\AuditEntryRecorded` is dispatched once an entry is committed, whichever path wrote it: `Audit::record()`, the fluent builder, the `Auditable` trait, or `audit-log:prune`'s own `audit_log.pruned` entry. It carries the `AuditEntry` instance:

```php
use Vimatech\AuditLog\Events\AuditEntryRecorded;

Event::listen(function (AuditEntryRecorded $event): void {
    // $event->entry
});
```

When the entry is written inside a transaction on its own connection, the event waits for that transaction to commit, and an entry that is rolled back, including by a savepoint, is never announced. A listener therefore never forwards an action that did not happen, and a queued listener never looks up a row that does not exist. On a dedicated connection the entry is not part of the business transaction: unless a transaction is open on that dedicated connection itself, it is announced as soon as it is written, and stays announced if the business transaction later rolls back, exactly as the entry itself stays in the table. A listener that throws now does so after the commit: it can no longer abort the transaction that recorded the entry.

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

`always_exclude` is the only exclusion applied by default, five columns. `$hidden` is read when the entry is written, so an attribute made visible at runtime with `makeVisible()` is logged. Anything else, an email, a national ID, an attribute cast as `encrypted`, is written to `before` and `after` as recorded unless the model also lists it in `$hidden` or `$auditExclude`, or leaves it out of a `$visible` allowlist. An `encrypted` attribute is stored ciphertext rather than plaintext, but it is stored: decrypting it is one `Crypt::decryptString()` away for anyone who can read the table. A `hashed` attribute other than `password` is logged as its hash, which can be brute-forced offline when the input is short, such as a PIN.

## Testing

```bash
composer check   # pint --test, phpstan, pest
```

## Contributing

Contributions are welcome.

Please ensure:
- Tests pass (`composer test`)
- PHPStan passes (`composer analyse`)
- Code style is formatted with Pint (`composer format`)

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review our [Security Policy](SECURITY.md) for reporting vulnerabilities.

## License

The MIT License (MIT). Please see [License File](LICENSE) for more information.

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-audit-log), Laravel SaaS architect.
