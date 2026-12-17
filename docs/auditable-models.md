# Automatic diffs

What the `Auditable` trait records, what it leaves out, and what it cannot see.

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

## Binary values

Values are recorded as stored in the database (raw attributes, before casting). A value that is not valid UTF-8, such as a binary column, cannot go into JSON. It is recorded as `{"binary": {"bytes": 1024, "sha256": "…"}}`. The entry shows that it changed, without carrying the bytes.

The same applies to binary values you pass yourself in `from()`, `to()` or `withMetadata()`. Only strings and nested arrays are inspected. An object in the metadata is encoded as is, and fails if it carries invalid UTF-8. A stream (how PostgreSQL returns a `bytea` column) is read entirely into memory to compute the digest.

## Writes that are not recorded

Only writes made through a model instance are recorded, because only they fire model events.

- `saveQuietly()`, `deleteQuietly()` and anything inside `Model::withoutEvents()` fire none, so they leave no entry.
- A mass write on the query builder changes the table without a single entry: `Lease::query()->where(...)->update([...])`, `->delete()`, `insert()`, `upsert()`, `increment()` or a raw statement.

Load the models and save or delete them one by one, or record the mass operation yourself with `Audit::record()`.

## Sensitive attributes

`always_exclude` is the only exclusion applied by default: five columns. `$hidden` is read when the entry is written, so an attribute made visible at runtime with `makeVisible()` is logged.

Anything else is written to `before` and `after` as recorded: an email, a national ID, an `encrypted` attribute. To keep it out, list it in `$hidden` or `$auditExclude`, or leave it out of a `$visible` allowlist.

- An `encrypted` attribute is stored as ciphertext, but it is stored. Anyone who can read the table can decrypt it with `Crypt::decryptString()`.
- A `hashed` attribute other than `password` is logged as its hash. A short input, such as a PIN, can be brute-forced offline.
