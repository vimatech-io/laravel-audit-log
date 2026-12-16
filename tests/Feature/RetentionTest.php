<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Vimatech\AuditLog\Contracts\RetentionPolicy;
use Vimatech\AuditLog\Facades\Audit;
use Vimatech\AuditLog\Models\AuditEntry;
use Vimatech\AuditLog\Retention\KeepFor;

function recordAt(string $moment, string $action): void
{
    Carbon::setTestNow($moment);
    Audit::record($action);
    Carbon::setTestNow();
}

function keepFor(int $days): void
{
    app()->instance(RetentionPolicy::class, KeepFor::days($days));
}

it('counts a year as a year, leap days included', function (): void {
    Carbon::setTestNow('2026-09-25 12:00:00');

    expect(KeepFor::years(1)->cutoff()->toDateString())->toBe('2025-09-25')
        ->and(KeepFor::years(7)->cutoff()->toDateString())->toBe('2019-09-25')
        ->and(KeepFor::days(365)->cutoff()->toDateString())->toBe('2025-09-25');

    Carbon::setTestNow();
});

it('refuses a window that would prune what was just recorded', function (): void {
    expect(fn () => KeepFor::years(0))->toThrow(InvalidArgumentException::class, 'at least 1')
        ->and(fn () => KeepFor::days(0))->toThrow(InvalidArgumentException::class, 'at least 1');
});

it('keeps everything by default', function (): void {
    Audit::record('a');

    $this->artisan('audit-log:prune')
        ->expectsOutputToContain('keeps every entry')
        ->assertSuccessful();

    expect(AuditEntry::query()->count())->toBe(1);
});

it('removes entries older than the cutoff and keeps the rest', function (): void {
    recordAt('2020-01-01 10:00:00', 'ancient');
    recordAt('2020-06-01 10:00:00', 'old');
    Audit::record('recent');

    keepFor(30);

    $this->artisan('audit-log:prune', ['--chunk' => 1])->assertSuccessful();

    expect(AuditEntry::query()->forAction(['ancient', 'old'])->count())->toBe(0)
        ->and(AuditEntry::query()->forAction('recent')->count())->toBe(1);
});

it('records what it pruned, in the log it just pruned', function (): void {
    recordAt('2020-01-01 10:00:00', 'ancient');
    recordAt('2020-06-01 10:00:00', 'old');

    keepFor(30);

    $this->artisan('audit-log:prune')->assertSuccessful();

    $entry = AuditEntry::query()->forAction('audit_log.pruned')->sole();

    expect($entry->metadata)->toMatchArray([
        'policy' => KeepFor::class,
        'removed' => 2,
    ])
        ->and($entry->metadata['from'])->toStartWith('2020-01-01')
        ->and($entry->metadata['until'])->not->toBeEmpty();
});

it('changes nothing on a dry run', function (): void {
    recordAt('2020-01-01 10:00:00', 'ancient');

    keepFor(30);

    $this->artisan('audit-log:prune', ['--dry-run' => true])
        ->expectsOutputToContain('would be removed')
        ->assertSuccessful();

    expect(AuditEntry::query()->forAction('ancient')->count())->toBe(1)
        ->and(AuditEntry::query()->forAction('audit_log.pruned')->count())->toBe(0);
});

it('leaves the log protected once the prune is over', function (): void {
    recordAt('2020-01-01 10:00:00', 'ancient');
    Audit::record('recent');

    keepFor(30);

    $this->artisan('audit-log:prune')->assertSuccessful();

    $table = (new AuditEntry)->getTable();

    expect(fn () => DB::table($table)->where('action', 'recent')->delete())
        ->toThrow(QueryException::class, 'append-only');
});

it('refuses a retention window that would prune what was just recorded', function (): void {
    expect(fn () => KeepFor::days(0))->toThrow(InvalidArgumentException::class, 'at least 1');
});

it('refuses a chunk size below one', function (): void {
    keepFor(30);

    $this->artisan('audit-log:prune', ['--chunk' => 0])->assertFailed();
});

it('prunes and records itself even when the application requires a tenant', function (): void {
    recordAt('2020-01-01 10:00:00', 'ancient');
    keepFor(30);
    config()->set('audit-log.require_tenant', true);

    $this->artisan('audit-log:prune')->assertSuccessful();

    expect(AuditEntry::query()->forAction('ancient')->count())->toBe(0)
        ->and(AuditEntry::query()->forAction('audit_log.pruned')->sole()->tenant_id)->toBeNull();
});

it('records what it removed when it fails partway', function (): void {
    recordAt('2020-01-01 10:00:00', 'ancient');
    recordAt('2020-02-01 10:00:00', 'older');
    recordAt('2020-03-01 10:00:00', 'old');

    keepFor(30);

    $deletes = 0;
    DB::connection()->beforeExecuting(function (string $query) use (&$deletes): void {
        if (str_starts_with(strtolower(ltrim($query)), 'delete') && ++$deletes === 2) {
            throw new RuntimeException('connection lost');
        }
    });

    expect(fn () => Artisan::call('audit-log:prune', ['--chunk' => 1]))->toThrow(RuntimeException::class, 'connection lost');

    $pruned = AuditEntry::query()->forAction('audit_log.pruned')->sole();

    expect(AuditEntry::query()->forAction(['ancient', 'older', 'old'])->orderBy('id')->pluck('action')->all())->toBe(['older', 'old'])
        ->and($pruned->metadata)->toMatchArray(['removed' => 1, 'completed' => false]);
});

it('marks a prune that ran to the end as completed', function (): void {
    recordAt('2020-01-01 10:00:00', 'ancient');
    keepFor(30);

    $this->artisan('audit-log:prune')->assertSuccessful();

    expect(AuditEntry::query()->forAction('audit_log.pruned')->sole()->metadata['completed'])->toBeTrue();
});

it('accepts a chunk larger than a database accepts bound parameters', function (): void {
    $table = (new AuditEntry)->getTable();
    $rows = array_fill(0, 500, ['action' => 'ancient', 'occurred_at' => '2020-01-01 10:00:00']);

    for ($i = 0; $i < 134; $i++) {
        DB::table($table)->insert($rows);
    }

    keepFor(30);

    $this->artisan('audit-log:prune', ['--chunk' => 70000])->assertSuccessful();

    expect(AuditEntry::query()->forAction('ancient')->count())->toBe(0)
        ->and(AuditEntry::query()->forAction('audit_log.pruned')->sole()->metadata['removed'])->toBe(67000);
});

it('records a prune whose first chunk fails as having removed nothing', function (): void {
    recordAt('2020-01-01 10:00:00', 'ancient');
    keepFor(30);

    $table = (new AuditEntry)->getTable();
    DB::connection()->beforeExecuting(function (string $query) use ($table): void {
        if (str_starts_with(strtolower(ltrim($query)), 'delete') && str_contains($query, $table)) {
            throw new RuntimeException('connection lost');
        }
    });

    expect(fn () => Artisan::call('audit-log:prune'))->toThrow(RuntimeException::class, 'connection lost')
        ->and(AuditEntry::query()->forAction('audit_log.pruned')->sole()->metadata)->toMatchArray(['removed' => 0, 'completed' => false]);
});
