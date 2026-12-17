# Recording

How to record entries and what the request context fills in.

## The plain call and the fluent builder

```php
Audit::record('workspace.suspended', $workspace, reason: 'Chargeback');
```

The fluent builder from the quick start does the same, and lets you add `from()`, `to()` and `withMetadata()`.

## What the middleware fills

The middleware fills the actor, the actor guard, the request id, the ip and the user agent on the request-scoped `AuditContext`. It never resolves the tenant, the impersonator or the reason, because only your application knows them. Set them in your tenancy and impersonation layers. In jobs and commands, set the whole context by hand:

```php
app(AuditContext::class)->inTenant($workspace)->actingAs($admin, 'admin')->because('Nightly reconciliation');
```

Your tenancy and impersonation layers can run before or after `SetAuditContext`. The middleware sets the actor and the request data, and keeps whatever the current request already put on the context.

## The request id header

The request id is the incoming `X-Request-Id` header when there is one, as sent. A client can put any value there, another request's id included. So `request_id` proves nothing unless a proxy you control sets that header.

Set `audit-log.trust_request_id_header` to `false` to ignore the header and generate a UUID for every request.

## Cleaning of client values

The middleware cleans the two values the client controls, the `X-Request-Id` header and the user agent, so a header can never make the audit write fail. It does three things:

- It replaces invalid UTF-8 bytes.
- It removes control and invisible formatting characters (NUL, terminal escapes, bidirectional overrides, zero-width characters, line and paragraph separators).
- It cuts the request id to 64 characters and the user agent to 1,024 (`AuditEntry::USER_AGENT_LENGTH`).

A request id you set yourself through `AuditContext::fromRequest()` is not cut. Above 64 characters it raises `AuditValueTooLong`.

## Context under workers

The context is cleared when the application terminates and between two queued jobs. Nothing leaks into the next request or job under Octane, FrankenPHP or a queue worker.

In a runtime that skips that cleanup, the middleware still clears what a previous request left behind. In that case only, anything set before the middleware in the new request is cleared too. When you control the order, set the tenant and the impersonator after `SetAuditContext`.

## Commands and scheduled tasks

Set the context inside the command or the task, not before calling it. Each command, started by `php artisan` or `Artisan::call()`, starts with an empty context. So does each task that `schedule:run` runs in-process (a `$schedule->call()` closure, for example). The caller's context comes back when it ends, even if it throws.

A sub-command started with `$this->call()` shares its parent's context.

## In your tests

Laravel fires the console events this relies on only outside unit tests. In your own tests, `Artisan::call()` inherits the caller's context. Use `Illuminate\Foundation\Testing\WithConsoleEvents` to restore the production behaviour.
