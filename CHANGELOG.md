# Changelog

All notable changes to `vimatech/laravel-audit-log` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `audit-log.trust_request_id_header`: set it to `false` to stop `SetAuditContext` from taking the request id from the client's `X-Request-Id` header, and generate a UUID for every request instead. The default, `true`, keeps the current behaviour. A client can send any value in that header, including the id of someone else's request, so leave it on only behind a proxy that sets or overwrites it.
- `audit-log.pruning_connection`: the connection `audit-log:prune` reads and deletes through. Null, the default, keeps the previous behaviour of using `audit-log.connection`. It lets the application's account hold `INSERT` and `SELECT` only, while a separate account holds `DELETE` for retention. The `audit_log.pruned` entry is still written through `audit-log.connection`.

### Changed

- `composer.json`: the package `homepage` now points to `https://vimatech.io/open-source/`, and the author entry carries a `homepage` (`https://adelzemzemi.com/`). Packagist metadata only, no code change.
- `composer.json` requires `laravel/framework` instead of separate `illuminate/*` components. The package uses helpers such as `config()`, `app()`, `event()`, `config_path()` and `database_path()`, which only the framework ships. A Laravel application already has it, so nothing changes there; a project with only `illuminate/*` components could install the package and then fail at runtime, and is now refused at install.

### Removed

- Laravel 11 support. Laravel 11 stopped receiving security fixes on 12 March 2026, and advisories published for the framework on 9 December 2026 cover every 11.x release with no fix to come: Composer 2.11 refuses to install any of them unless advisory blocking is turned off. An application on Laravel 11 resolves to the last release that declared it.

### Fixed

- README: the transactions section now states what happens when the entry cannot be written: the exception always reaches the caller, a business write in the same transaction is rolled back with it, on either connection, and a business write made outside a transaction is kept unaudited. Tests cover each case.
- A value that is not valid UTF-8 in `before`, `after` or the metadata, such as a binary attribute of an `Auditable` model, is now recorded as `{"binary": {"bytes": …, "sha256": …}}`. It used to make the entry fail to encode (`JsonEncodingException`) after the business row was written, so the change went unaudited. A binary value read back from PostgreSQL, which arrives as a stream, is read for that purpose and rewound.
- `audit-log:prune` records its `audit_log.pruned` entry even when it fails partway. Each chunk commits on its own, and the entry used to be written only once every chunk had succeeded: a prune failing midway removed entries and left no trace of it. The entry now carries a `completed` flag, `false` when the command failed, and the command still fails afterwards.
- `audit-log:prune --chunk` accepts a size above the engines' bound-parameter limits. It bound one id per entry in the delete, so a chunk above 32766 failed on SQLite and above 65535 on PostgreSQL, MySQL and MariaDB. It now deletes up to the last id of the chunk.
- Each console command (run by `php artisan` or `Artisan::call()`) and each scheduled task run in-process by `schedule:run` now starts from an empty `AuditContext`, and the caller's context is restored when it ends, including when it throws. Two `$schedule->call()` closures in one `schedule:run`, or two `Artisan::call()` commands in one process, used to share the context, so the second one recorded the tenant and reason the first one had set. A sub-command run with `$this->call()` still shares its parent's context. `AuditContext::suspend()` and `resume()` are the methods behind it.
- `SetAuditContext` cleans the two values the client controls, `X-Request-Id` and the user agent, before recording them: invalid UTF-8 is replaced, control characters are removed, and the request id is cut to 64 characters, the user agent to 1,024. A user agent or request id containing invalid UTF-8 used to make the entry insert fail on PostgreSQL, MySQL and MariaDB after the business change was already written, returning an error to the client and leaving the change unaudited. A NUL byte was silently cut by PostgreSQL, and terminal escape sequences were stored as sent. The request id header was already cut to 64 characters; a request id set by hand through `AuditContext::fromRequest()` still raises `AuditValueTooLong` when longer.
- The migration drops the entries table again when the append-only trigger cannot be installed. On MySQL and MariaDB, which commit DDL statement by statement, a refused trigger (error 1419 without the `SUPER` privilege, for example) left the table in place, and running `migrate` again after granting the privilege failed with "table already exists". An application that already published the migration keeps its own copy: republish it, or drop the table by hand before retrying.
- README: the `Auditable` section did not say that mass writes through the query builder (`update()`, `delete()`, `insert()`, `upsert()`, `increment()`, raw statements) fire no model event and are therefore never recorded. It does now, with what to do instead.
- README: the transactions section said the rollback behaviour on the default and on a dedicated connection was "confirmed directly", but no test opened a transaction. Both cases are now tested, and the sentence describes what the tests show. The claim that a dedicated connection survives "a crash mid-commit" is gone, since nothing exercises it.
- README: the retention section said the delete path opens "for the pruning database session alone". The trigger only checks a session setting that any session can set itself (`SET audit_log.pruning = 'on'` on PostgreSQL, `SET @audit_log_pruning = 'on'` on MySQL and MariaDB), so it guards against accidental deletes, not deliberate ones. The README now says so, and names the `DELETE` privilege as the actual control. Its advice to give the application an account that can only insert and select also contradicted `audit-log:prune`, which needed `DELETE` on that same connection until `audit-log.pruning_connection` existed.
- PostgreSQL: `AppendOnlyTrigger::whilePruning()` called inside a transaction the caller had already opened left the delete gate open until that outer transaction ended, because `SET LOCAL` outlives the savepoint it runs in. The gate now closes when the callback returns. A callback that swallows a failed statement, leaving the PostgreSQL transaction aborted, now makes `whilePruning()` raise instead of returning as if its work had been kept.
- The migration now works on a connection with a table `prefix`. `AppendOnlyTrigger` targeted the bare table name while the schema builder created the prefixed one, so the migration failed on every driver after the table was created. `install()`, `remove()` and `whilePruning()` now take the unprefixed name and apply the connection's prefix themselves: a caller that passes an already prefixed name gets the prefix twice.
- The `Auditable` trait now honours `$visible`. A model that allowlists its serializable attributes with `$visible` had every other attribute written to `before` and `after`, phone numbers and tokens included. **What is logged changes for such models**: from this version, only the attributes listed in `$visible` are recorded, minus `$hidden`, `$auditExclude` and `audit-log.always_exclude`, and an update that touches only attributes outside the list records nothing. Models without `$visible` are unaffected. Entries already written are not modified.
- `SetAuditContext` no longer erases the tenant, impersonator and reason that a middleware which ran earlier in the same request set on `AuditContext`. It still clears what a previous request left behind. `AuditContext::forgetPreviousRequest()` is the new method that makes that distinction.
- `AuditEntryRecorded` is dispatched once the entry is committed on its own connection, instead of right after the insert. A listener used to receive entries that a rollback then erased: forwarding them elsewhere exported actions that never happened, and a queued listener failed with `ModelNotFoundException`. An entry rolled back, savepoint included, is no longer announced. An entry on a dedicated `audit-log.connection` survives the business transaction, so it is announced as soon as it is written, unless a transaction is open on that dedicated connection itself, in which case it waits for that one. Listeners that relied on running inside the transaction (to abort it by throwing, for example) now run after the commit.
- A subject implementing `ProvidesAuditTenant` whose `auditTenant()` returns null now falls back to the tenant on `AuditContext`, as the documented cascade always said. It used to record no tenant, or, with `audit-log.require_tenant` on, throw `AuditEntryHasNoTenant` although the context carried one: through the `Auditable` trait that exception came after the business row was already written.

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

[Unreleased]: https://github.com/vimatech-io/laravel-audit-log/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/vimatech-io/laravel-audit-log/releases/tag/v1.0.0
