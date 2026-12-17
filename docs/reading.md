# Reading

How to query entries and why you must scope every read.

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

## Scope every query

**Reading is not isolated for you.** `AuditEntry` has no global scope and no policy, so `AuditEntry::query()->latestFirst()->paginate()` in a tenant-facing controller returns every tenant's entries. Scope the query yourself, and authorize it like any other resource:

```php
AuditEntry::query()->forTenant($workspace)->latestFirst()->paginate();
AuditEntry::query()->forCurrentTenant()->latestFirst()->paginate();   // the tenant on AuditContext
```

`forCurrentTenant()` throws when the context has no tenant, instead of returning everything.

There is no global scope on purpose. It would filter on ambient state, so the same query would answer differently depending on who asked. An audit log that quietly hides rows is worse than one that shows too many.
