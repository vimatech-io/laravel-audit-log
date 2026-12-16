<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vimatech\AuditLog\Contracts\RetentionPolicy;
use Vimatech\AuditLog\Facades\Audit;
use Vimatech\AuditLog\Models\AuditEntry;
use Vimatech\AuditLog\Retention\KeepFor;

beforeEach(function (): void {
    /** @var array<string, mixed> $testing */
    $testing = config('database.connections.testing');

    if ($testing['driver'] === 'sqlite') {
        $this->file = tempnam(sys_get_temp_dir(), 'audit-log-');
        $testing = [...$testing, 'database' => $this->file];
        config()->set('database.connections.audit', $testing);
        config()->set('audit-log.connection', 'audit');

        (require __DIR__.'/../../database/migrations/create_audit_log_entries_table.php')->up();
    }

    config()->set('database.connections.pruner', $testing);
});

afterEach(function (): void {
    if (isset($this->file)) {
        config()->set('audit-log.connection', null);
        DB::purge('audit');
        DB::purge('pruner');
        unlink($this->file);
    }
});

it('deletes through the pruning connection, and records the prune through the entries connection', function (): void {
    config()->set('audit-log.pruning_connection', 'pruner');

    Carbon::setTestNow('2020-01-01 10:00:00');
    Audit::record('ancient');
    Carbon::setTestNow();
    Audit::record('recent');

    app()->instance(RetentionPolicy::class, KeepFor::days(30));

    $deletes = [];
    Event::listen(function (QueryExecuted $query) use (&$deletes): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'delete')) {
            $deletes[] = $query->connectionName;
        }
    });

    $this->artisan('audit-log:prune')->assertSuccessful();

    $pruned = AuditEntry::query()->forAction('audit_log.pruned')->sole();

    expect($deletes)->toBe(['pruner'])
        ->and(AuditEntry::query()->forAction('ancient')->count())->toBe(0)
        ->and(AuditEntry::query()->forAction('recent')->count())->toBe(1)
        ->and($pruned->getConnectionName())->toBe(config('audit-log.connection') ?? 'testing')
        ->and($pruned->metadata['removed'])->toBe(1);
});
