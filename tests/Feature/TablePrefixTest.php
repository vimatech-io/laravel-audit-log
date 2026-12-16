<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vimatech\AuditLog\Facades\Audit;
use Vimatech\AuditLog\Models\AuditEntry;
use Vimatech\AuditLog\Support\AppendOnlyTrigger;

beforeEach(function (): void {
    // PostgreSQL index names are schema-wide, and the suite's unprefixed table already holds them.
    Schema::connection('testing')->dropIfExists((new AuditEntry)->getTable());

    /** @var array<string, mixed> $testing */
    $testing = config('database.connections.testing');
    config()->set('database.connections.prefixed', [...$testing, 'prefix' => 'app_']);
    config()->set('audit-log.connection', 'prefixed');

    $this->migration = require __DIR__.'/../../database/migrations/create_audit_log_entries_table.php';
    $this->migration->up();
});

it('protects the prefixed table the migration created', function (): void {
    $entry = Audit::record('kept');
    $table = (new AuditEntry)->getTable();

    expect(fn () => DB::connection('prefixed')->table($table)->where('id', $entry->id)->delete())
        ->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::connection('prefixed')->table($table)->where('id', $entry->id)->update(['action' => 'tampered']))
        ->toThrow(QueryException::class, 'append-only');
});

it('opens the pruning gate on the prefixed table', function (): void {
    Audit::record('old');
    $table = (new AuditEntry)->getTable();

    $removed = AppendOnlyTrigger::whilePruning($table, fn (): int => DB::connection('prefixed')->table($table)->delete());

    expect($removed)->toBe(1)
        ->and(fn () => DB::connection('prefixed')->table($table)->delete())->not->toThrow(Throwable::class);

    Audit::record('recent');

    expect(fn () => DB::connection('prefixed')->table($table)->delete())->toThrow(QueryException::class, 'append-only');
});

it('rolls the prefixed table back', function (): void {
    $this->migration->down();

    expect(Schema::connection('prefixed')->hasTable((new AuditEntry)->getTable()))->toBeFalse();
});
