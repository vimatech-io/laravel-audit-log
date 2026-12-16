<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vimatech\AuditLog\Events\AuditEntryRecorded;
use Vimatech\AuditLog\Facades\Audit;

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
