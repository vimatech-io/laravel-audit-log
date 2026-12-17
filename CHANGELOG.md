# Changelog

All notable changes to `vimatech/laravel-audit-log` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-12-17

### Upgrading from 1.0

Everything below is something an app already running 1.0 will notice. Read the **Behaviour change** items before you upgrade.

- **Behaviour change.** A model that declares `$visible` now records only those attributes in `before` and `after`, minus the usual exclusions. An update that touches only other attributes records nothing.
- **Behaviour change.** A value that is not valid UTF-8 in `before`, `after` or the metadata is recorded as `{"binary": {"bytes": …, "sha256": …}}` instead of its content. This includes legacy text stored in another encoding, such as Latin-1. It used to fail the write loudly. Now it leaves a marker.
- **Behaviour change.** `SetAuditContext` cleans the user agent and the `X-Request-Id` header before recording them: invalid bytes are replaced, control and invisible formatting characters are removed, and the values are cut to 1,024 and 64 characters. A request id read from an entry may no longer match the header byte for byte.
- **Behaviour change.** `SetAuditContext` keeps the tenant, impersonator and reason that an earlier middleware set in the same request. It used to erase them.
- **Behaviour change.** Each console command (run by `php artisan` or `Artisan::call()`) and each scheduled task run in-process starts with an empty `AuditContext`. The caller gets its own context back afterwards. Set the context inside the command or the task, not before calling it.
- **Behaviour change.** `AuditEntryRecorded` is dispatched once the entry's transaction commits. A listener can no longer abort the business transaction by throwing.
- **Behaviour change.** When `auditTenant()` returns `null`, the entry now takes the tenant from `AuditContext`. A record that belongs to no tenant, edited inside tenant A, shows up in tenant A's `forTenant()` view.
- **Behaviour change.** `AppendOnlyTrigger::install()`, `remove()` and `whilePruning()` apply the connection's table prefix themselves. Pass the unprefixed name, or the prefix is applied twice. A table name too long for the trigger names on PostgreSQL, MySQL or MariaDB is now refused.
- The `audit_log.pruned` entry has a new `completed` key in its metadata, and it is now also written when a prune fails partway. If you compare that metadata exactly, allow the new key.
- Before you create the table on a new install, republish the migration: `php artisan vendor:publish --tag=audit-log-migrations`. A failed trigger installation then leaves no table behind and reports its real cause. A table that already exists needs nothing.
- Laravel 11 is no longer supported (see Removed).

### Added

- `audit-log.trust_request_id_header`: set it to `false` and `SetAuditContext` stops reading the request id from the client's `X-Request-Id` header. It generates a UUID for every request instead. The default, `true`, keeps today's behaviour. A client can send any value in that header, including someone else's request id, so leave it on only behind a proxy that sets or overwrites it.
- `audit-log.pruning_connection`: the connection `audit-log:prune` reads and deletes through. The default, `null`, uses `audit-log.connection` as before. Use it to give the application's account `INSERT` and `SELECT` only, and a separate account `DELETE` for retention. The `audit_log.pruned` entry is still written through `audit-log.connection`.

### Changed

- `composer.json` now requires `laravel/framework` instead of separate `illuminate/*` components. The package calls helpers such as `config()`, `app()`, `event()`, `config_path()` and `database_path()`, which only the full framework ships. A Laravel app already has it, so nothing changes there. A project with only `illuminate/*` components used to install the package and fail at runtime. Now it is refused at install.
- `composer.json`: the `homepage` points to `https://vimatech.io/open-source/` and the author entry has a `homepage`. Packagist metadata only.

### Removed

- Laravel 11 support. Laravel 11 stopped receiving security fixes on 12 March 2026. Advisories published on 9 December 2026 cover every 11.x release and no fix is coming, so Composer 2.11 refuses to install any of them unless advisory blocking is off. An app on Laravel 11 resolves to the last release that declared it.

### Fixed

- `Auditable` now honours `$visible`. A model that allowlisted its attributes with `$visible` used to have every other attribute written to `before` and `after`, phone numbers and tokens included. **What gets logged changes for these models.** Only the attributes in `$visible` are recorded, minus `$hidden`, `$auditExclude` and `audit-log.always_exclude`, and an update that touches only other attributes records nothing. Models without `$visible` are unaffected. Entries already written are not modified.
- A value that is not valid UTF-8 in `before`, `after` or the metadata, such as a binary attribute, is now recorded as `{"binary": {"bytes": …, "sha256": …}}`. It used to make the entry fail to encode (`JsonEncodingException`) after the business row was written, so the change went unaudited. A binary value read back from PostgreSQL, which arrives as a stream, is read for this purpose and rewound.
- `SetAuditContext` cleans the two values the client controls, `X-Request-Id` and the user agent. Invalid UTF-8 is replaced. Control and invisible formatting characters (bidirectional overrides, zero-width characters, line and paragraph separators) are removed. The request id is cut to 64 characters and the user agent to 1,024. Before, invalid UTF-8 in either value made the entry insert fail on PostgreSQL, MySQL and MariaDB after the business change was written: the client got an error and the change went unaudited. PostgreSQL silently cut at a NUL byte, and terminal escape sequences were stored as sent. A request id set by hand through `AuditContext::fromRequest()` still raises `AuditValueTooLong` when it is longer than 64 characters.
- `SetAuditContext` no longer erases the tenant, impersonator and reason set by a middleware that ran earlier in the same request. It still clears what a previous request left behind, through the new `AuditContext::forgetPreviousRequest()`.
- Each console command (run by `php artisan` or `Artisan::call()`) and each scheduled task run in-process by `schedule:run` now starts with an empty `AuditContext`. The caller's context is restored when it ends, even if it throws. Before, two `$schedule->call()` closures in one `schedule:run`, or two `Artisan::call()` commands in one process, shared the context, so the second recorded the tenant and reason of the first. A sub-command run with `$this->call()` still shares its parent's context. A foreground scheduled command that exits non-zero, which Laravel 13 reports as finished and then as failed, gives the context back once. The internal methods behind this are `AuditContext::suspendFor()` and `resumeFor()`. Resuming an outer command while an inner one is still suspended throws a `LogicException`.
- `AuditEntryRecorded` is dispatched once the entry is committed on its own connection, not right after the insert. Before, a listener could receive entries that a rollback then erased: it exported actions that never happened, and a queued listener failed with `ModelNotFoundException`. A rolled back entry, savepoint included, is no longer announced. An entry on a dedicated `audit-log.connection` survives the business transaction, so it is announced as soon as it is written, unless a transaction is open on that dedicated connection. In that case it waits for that transaction. A listener that relied on running inside the transaction, to abort it by throwing for example, now runs after the commit.
- A subject whose `auditTenant()` returns `null` now falls back to the tenant on `AuditContext`, as the documented cascade always said. Before, it recorded no tenant. With `audit-log.require_tenant` on, it threw `AuditEntryHasNoTenant` even though the context had one, and through the `Auditable` trait that exception came after the business row was written. As a result, a record that belongs to no tenant on purpose, edited by someone working inside tenant A, is now recorded under tenant A and appears, with its values, in tenant A's `forTenant()` view. How such a model opts out is still an open decision. Until then, record its changes with `withoutTenant()` instead of using the trait.
- `AppendOnlyTrigger` refuses a table name (prefix included) that leaves no room for its trigger and function names, and the message names the limit: 63 characters on PostgreSQL, 64 on MySQL and MariaDB, suffix included. PostgreSQL used to truncate such names silently, and two truncated names could collide.
- The migration now works on a connection with a table `prefix`. `AppendOnlyTrigger` targeted the bare table name while the schema builder created the prefixed one, so the migration failed on every driver after creating the table. `install()`, `remove()` and `whilePruning()` now take the unprefixed name and apply the prefix themselves. A caller that passes an already prefixed name gets the prefix twice.
- The migration drops the entries table again when the append-only trigger cannot be installed. MySQL and MariaDB commit DDL statement by statement, so a refused trigger (error 1419 without the `SUPER` privilege, for example) left the table in place, and running `migrate` again after granting the privilege failed with "table already exists". Where the migration runner holds a transaction (PostgreSQL, SQLite), the rollback removes the table, so the error you see is always the one that made the trigger fail. If you already published the migration, you keep your own copy: republish it, or drop the table by hand before retrying.
- `audit-log:prune` records its `audit_log.pruned` entry even when it fails partway. Each chunk commits on its own, and the entry used to be written only after every chunk succeeded, so a prune that failed midway removed entries and left no trace. The entry now has a `completed` flag, `false` when the command failed, and the command still fails afterwards.
- `audit-log:prune --chunk` accepts a size above the engines' bound-parameter limits. It used to bind one id per entry in the delete, so a chunk above 32766 failed on SQLite and above 65535 on PostgreSQL, MySQL and MariaDB. It now deletes up to the last id of the chunk.
- PostgreSQL: `AppendOnlyTrigger::whilePruning()` called inside a transaction the caller had already opened left the delete gate open until that outer transaction ended, because `SET LOCAL` outlives the savepoint it runs in. The gate now closes when the callback returns. If the callback swallows a failed statement and leaves the PostgreSQL transaction aborted, `whilePruning()` now raises instead of returning as if its work had been kept.

- README: `saveQuietly()`, `deleteQuietly()` and `Model::withoutEvents()` record nothing. An attribute made visible with `makeVisible()` is logged, and a `hashed` attribute other than `password` is logged as its hash. SQLite has no privileges, so whoever can write the file can drop or rename the table. On MySQL and MariaDB, `REPLACE` is blocked by the delete trigger but rewrites an entry while the pruning variable is set. An account allowed to insert can add entries with any actor and any date, since nothing chains the entries yet. Each point was checked on the engines concerned.
- README: the `Auditable` section now says that mass writes through the query builder (`update()`, `delete()`, `insert()`, `upsert()`, `increment()`, raw statements) fire no model event, so they are never recorded. It also says what to do instead.
- README: the transactions section says what happens when the entry cannot be written. The exception always reaches the caller. A business write in the same transaction is rolled back with it, on either connection. A business write made outside a transaction is kept, unaudited. Tests cover each case.
- README: the transactions section claimed the rollback behaviour on the default and dedicated connections was "confirmed directly", but no test opened a transaction. Both cases are now tested, and the text describes what the tests show. The claim that a dedicated connection survives "a crash mid-commit" is gone, because nothing exercises it.
- README: the retention section said the delete path opens "for the pruning database session alone". In fact the trigger only checks a session setting that any session can set itself (`SET audit_log.pruning = 'on'` on PostgreSQL, `SET @audit_log_pruning = 'on'` on MySQL and MariaDB). It guards against accidental deletes, not deliberate ones. The README now says so and names the `DELETE` privilege as the real control. Its advice to give the application an insert and select account also contradicted `audit-log:prune`, which needed `DELETE` on that connection until `audit-log.pruning_connection` existed.

## [1.0.0] - 2026-09-26

First release.

- Append-only `audit_log_entries` table with polymorphic `tenant`, `actor`, `impersonator` and `subject`
- `Audit::record()` and the fluent `Audit::action()->on()->from()->to()->because()->record()` builder, with `withoutTenant()` and `withoutReason()` for entries that genuinely have neither
- Immutability enforced at the model level (`AuditEntryIsImmutable`) and the database level: triggers on PostgreSQL, MySQL/MariaDB and SQLite block `UPDATE` and `DELETE`, and every mutating query builder method (`update`, `delete`, `forceDelete`, `truncate`, `upsert`, `increment`, `decrement`, `incrementEach`, `decrementEach`) is refused too
- Request-scoped `AuditContext`, filled by the `SetAuditContext` middleware (actor, guard, request id, ip, user agent); cleared at the request and job boundary, so nothing carries into the next request or the next queued job under Octane, FrankenPHP or a plain worker loop
- `Auditable` trait recording `created`, `updated`, `deleted`, and, on models using `SoftDeletes`, `restored` and `force_deleted`; diffs compare raw, uncast attribute values and exclude `$hidden`, `$auditExclude` and `audit-log.always_exclude`
- Tenant resolution in three steps: the explicit argument, the subject's `ProvidesAuditTenant`, then `AuditContext`; `audit-log.require_tenant` refuses an entry that resolved none
- Query scopes `forTenant`, `forCurrentTenant`, `forSubject`, `byActor`, `forAction`, `between`, `latestFirst`; `forCurrentTenant()` throws rather than returning every tenant's rows when the context carries none
- `RetentionPolicy` contract (`cutoff(): ?DateTimeInterface`), `KeepForever` and `KeepFor::days()` / `KeepFor::years()`, and `audit-log:prune` with `--dry-run` and `--chunk`; a prune records its own `audit_log.pruned` entry
- `AuditRecorder::persist()` takes one `ResolvedEntry`, whose `TenantDecision` cannot be constructed without settling whether the entry has a tenant; the supported entry points remain `Audit::record()` and `Audit::action()`
- `AuditEntryRecorded` event, dispatched after every write
- `audit-log.connection` to keep the entries table on a dedicated connection, at the cost of the entry no longer sharing the business transaction: it can survive a rollback that the recorded action did not
- `tenant_id`, `actor_id`, `impersonator_id` and `subject_id` are `varchar(64)`, not integers, so a UUID or ULID primary key is recorded as faithfully as a numeric one. Compare them with `$entry->actor->is($model)` or against `$model->getKey()`, never `===` against a bare integer
- `occurred_at` is a `datetime`, not a `timestamp`, so it carries no 2038 ceiling
- A value longer than its column (`action`, `actor_guard`, a polymorphic key, `ip`, `request_id`) raises `AuditValueTooLong` instead of being silently truncated or rejected by the database
- On MySQL with binary logging on, creating the append-only trigger needs the `SUPER` privilege; the package raises a message naming the fix (grant `SUPER`, or set `log_bin_trust_function_creators = 1`) instead of surfacing MySQL error 1419
- PostgreSQL 11 or later is required: the trigger is installed with `EXECUTE FUNCTION`, not accepted on PostgreSQL 10 and earlier

[Unreleased]: https://github.com/vimatech-io/laravel-audit-log/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/vimatech-io/laravel-audit-log/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/vimatech-io/laravel-audit-log/releases/tag/v1.0.0
