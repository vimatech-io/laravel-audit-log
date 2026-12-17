# Tenant resolution

How an entry gets its tenant, and what to do when there is none.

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

## An action with no tenant

If an action really belongs to no tenant, say so. That is different from forgetting:

```php
Audit::action('backup.completed')->withoutTenant()->record();
Audit::action('lease.exported')->on($lease)->withoutTenant()->record();  // not the lease's tenant
```

`withoutReason()` does the same for the reason when the context carries one. In the fluent builder, `inTenant()` and `because()` take a value, never null.

## When auditTenant() returns null

The entry falls back to the tenant on `AuditContext`. So a record that belongs to no tenant, edited by someone working inside tenant A, is recorded under tenant A. Its `before` and `after` appear in tenant A's `forTenant()` view.

To keep such a record out of every tenant's view, record its changes with `withoutTenant()` instead of using the trait.

## Requiring a tenant

Set `audit-log.require_tenant` to refuse any entry where no source produced a tenant. It is off by default, because a null tenant is a true record of an action that had none, and not every app is multi-tenant. Turn it on to catch the call site that forgot. The deliberate exceptions call `withoutTenant()`.
