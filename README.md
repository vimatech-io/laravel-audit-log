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

## Why Laravel Audit Log?

Most activity-log packages are built for timelines, not for audit:

- No tenant column, so filtering by workspace goes through JSON.
- One "causer" only, while real apps have customers and staff on different guards, plus impersonation.
- Entries can be updated or deleted like any other row.

## Features

| Feature | Supported |
|---|---|
| Polymorphic tenant, actor, impersonator and subject, with the actor guard | Yes |
| Immutable rows, at the model level and with database triggers (PostgreSQL, MySQL/MariaDB, SQLite) | Yes |
| Explicit `Audit::record()` and fluent builder | Yes |
| Automatic diff for Eloquent models (`Auditable`), hidden attributes kept out | Yes |
| Request context middleware (actor, request id, ip, user agent) | Yes |
| Query scopes | Yes |
| Retention policy contract and `audit-log:prune` | Yes |
| UI, exports, dashboards | No |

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

Publish the config to rename the table, use a dedicated connection, list guards, require a tenant or choose a retention policy:

```bash
php artisan vendor:publish --tag=audit-log-config
```

MySQL and MariaDB may need an extra privilege to create the trigger: see [Database setup](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/database.md).

## Quick start

Add `SetAuditContext` to the route groups where actions happen. It must run after the session starts, so do not use `$middleware->append()`: the actor would be missing and nothing would warn you.

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->web(append: [\Vimatech\AuditLog\Http\Middleware\SetAuditContext::class]);
    $middleware->api(append: [\Vimatech\AuditLog\Http\Middleware\SetAuditContext::class]);
    $middleware->appendToGroup('admin', \Vimatech\AuditLog\Http\Middleware\SetAuditContext::class);
})
```

Record one entry, then read it back for one tenant. The middleware fills the actor, the request id, the ip and the user agent.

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

In jobs and commands, set the context by hand:

```php
app(AuditContext::class)->inTenant($workspace)->actingAs($admin, 'admin')->because('Nightly reconciliation');
```

Must know:

- Reading is not scoped for you: always call `forTenant()` or `forCurrentTenant()`, or a tenant-facing query returns every tenant's entries.
- Writes that skip model events leave no entry: `saveQuietly()`, `withoutEvents()` and query-builder `update()` or `delete()`.
- `Auditable` logs every attribute except `$hidden`, `$auditExclude` and a short default list: an email or an `encrypted` attribute is stored.

## Documentation

- [Recording](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/recording.md): the plain call, the request context, jobs, commands and tests.
- [Tenants](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/tenants.md): how an entry gets its tenant, and entries with none.
- [Auditable models](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/auditable-models.md): automatic diffs, binary values and sensitive attributes.
- [Reading](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/reading.md): query scopes and scoping every read.
- [Immutability](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/immutability.md): triggers, what stays reachable, restricted accounts and transactions.
- [Retention](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/retention.md): policies, `audit-log:prune` and the trace it leaves.
- [Events](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/events.md): `AuditEntryRecorded` and when it fires.
- [Database setup](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/database.md): PostgreSQL, MySQL, MariaDB and SQLite requirements.
- [Configuration](https://github.com/vimatech-io/laravel-audit-log/blob/main/docs/configuration.md): every config key.

## Testing

```bash
composer check   # pint --test, phpstan, pest
```

## Changelog

See [CHANGELOG](https://github.com/vimatech-io/laravel-audit-log/blob/main/CHANGELOG.md). Upgrade notes for each version are listed there.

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
