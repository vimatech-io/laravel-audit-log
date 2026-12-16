<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vimatech\AuditLog\Events\AuditEntryRecorded;
use Vimatech\AuditLog\Facades\Audit;
use Vimatech\AuditLog\Models\AuditEntry;
use Vimatech\AuditLog\Tests\Fixtures\Document;

function listenForRecordedEntries(): ArrayObject
{
    $seen = new ArrayObject;

    Event::listen(function (AuditEntryRecorded $event) use ($seen): void {
        $seen[] = [$event->entry->action, DB::connection($event->entry->getConnectionName())->transactionLevel()];
    });

    return $seen;
}

function useDedicatedConnection(): void
{
    config()->set('database.connections.audit', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('audit-log.connection', 'audit');

    $migration = require __DIR__.'/../../database/migrations/create_audit_log_entries_table.php';
    $migration->up();
}

it('announces an entry only once the transaction holding it has committed', function (): void {
    $seen = listenForRecordedEntries();

    DB::transaction(function () use ($seen): void {
        Audit::record('invoice.sent');

        expect($seen->getArrayCopy())->toBe([]);
    });

    expect($seen->getArrayCopy())->toBe([['invoice.sent', 0]]);
});

it('never announces an entry its transaction rolled back', function (): void {
    $seen = listenForRecordedEntries();

    try {
        DB::transaction(function (): void {
            Audit::record('invoice.sent');

            throw new RuntimeException('business failure');
        });
    } catch (RuntimeException) {
    }

    expect($seen->getArrayCopy())->toBe([]);
});

it('never announces an entry whose savepoint rolled back, even when the outer transaction commits', function (): void {
    $seen = listenForRecordedEntries();

    DB::transaction(function (): void {
        Audit::record('kept');

        try {
            DB::transaction(function (): void {
                Audit::record('discarded');

                throw new RuntimeException('inner failure');
            });
        } catch (RuntimeException) {
        }
    });

    expect($seen->getArrayCopy())->toBe([['kept', 0]]);
});

it('announces an entry on a dedicated connection although the business transaction rolls back', function (): void {
    useDedicatedConnection();
    $seen = listenForRecordedEntries();

    try {
        DB::connection()->transaction(function (): void {
            Audit::record('invoice.sent');

            throw new RuntimeException('business failure');
        });
    } catch (RuntimeException) {
    }

    expect($seen->getArrayCopy())->toBe([['invoice.sent', 0]]);
});

it('waits for a transaction opened on the dedicated connection itself', function (): void {
    useDedicatedConnection();
    $seen = listenForRecordedEntries();

    DB::connection('audit')->transaction(function () use ($seen): void {
        Audit::record('invoice.sent');

        expect($seen->getArrayCopy())->toBe([]);
    });

    expect($seen->getArrayCopy())->toBe([['invoice.sent', 0]]);
});

it('rolls an entry back with the business transaction on the default connection', function (): void {
    try {
        DB::transaction(function (): void {
            Audit::record('invoice.sent');

            throw new RuntimeException('business failure');
        });
    } catch (RuntimeException) {
    }

    expect(AuditEntry::query()->count())->toBe(0);
});

it('keeps an entry on a dedicated connection when the business transaction rolls back', function (): void {
    useDedicatedConnection();

    try {
        DB::connection()->transaction(function (): void {
            Audit::record('invoice.sent');

            throw new RuntimeException('business failure');
        });
    } catch (RuntimeException) {
    }

    expect(DB::connection('audit')->table((new AuditEntry)->getTable())->pluck('action')->all())->toBe(['invoice.sent']);
});

function failAuditInserts(?string $connection = null): void
{
    $table = (new AuditEntry)->getTable();

    DB::connection($connection)->beforeExecuting(function (string $query) use ($table): void {
        if (str_starts_with(strtolower(ltrim($query)), 'insert') && str_contains($query, $table)) {
            throw new RuntimeException('audit write failed');
        }
    });
}

it('raises when the entry cannot be written, and keeps a business write made outside a transaction', function (): void {
    failAuditInserts();

    expect(fn () => Document::create(['title' => 'Contract']))->toThrow(RuntimeException::class, 'audit write failed')
        ->and(Document::query()->count())->toBe(1)
        ->and(AuditEntry::query()->count())->toBe(0);
});

it('rolls the business write back with the entry when both share a transaction', function (): void {
    failAuditInserts();

    expect(fn () => DB::transaction(fn () => Document::create(['title' => 'Contract'])))->toThrow(RuntimeException::class, 'audit write failed')
        ->and(Document::query()->count())->toBe(0);
});

it('rolls the business transaction back when the entry fails on a dedicated connection', function (): void {
    useDedicatedConnection();
    failAuditInserts('audit');

    expect(fn () => DB::transaction(fn () => Document::create(['title' => 'Contract'])))->toThrow(RuntimeException::class, 'audit write failed')
        ->and(Document::query()->count())->toBe(0)
        ->and(AuditEntry::query()->count())->toBe(0);
});
