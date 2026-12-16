<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vimatech\AuditLog\Facades\Audit;
use Vimatech\AuditLog\Models\AuditEntry;
use Vimatech\AuditLog\Tests\Fixtures\Attachment;

beforeEach(function (): void {
    Schema::create('attachments', function (Blueprint $table): void {
        $table->id();
        $table->string('label');
        $table->binary('payload')->nullable();
        $table->timestamps();
    });

    $this->bytes = "\x00\x01binary\xff\xfe";
});

function binaryMarker(string $bytes): array
{
    return ['binary' => ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]];
}

it('records a binary attribute as its length and digest instead of failing', function (): void {
    $attachment = Attachment::create(['label' => 'scan', 'payload' => $this->bytes]);

    expect(AuditEntry::query()->forSubject($attachment)->sole()->after['payload'])->toBe(binaryMarker($this->bytes));
});

it('records the deletion of a model whose binary attribute was read back from the database', function (): void {
    $id = Attachment::create(['label' => 'scan'])->id;

    // Eloquent binds a string as text, which PostgreSQL's bytea cuts at the first NUL.
    $statement = DB::connection()->getPdo()->prepare('update attachments set payload = ? where id = ?');
    $statement->bindValue(1, $this->bytes, PDO::PARAM_LOB);
    $statement->bindValue(2, $id, PDO::PARAM_INT);
    $statement->execute();

    $attachment = Attachment::query()->findOrFail($id);
    $attachment->update(['label' => 'renamed']);
    $attachment->delete();

    expect(AuditEntry::query()->forAction('attachment.updated')->sole()->after)->toBe(['label' => 'renamed'])
        ->and(AuditEntry::query()->forAction('attachment.deleted')->sole()->before['payload'])->toBe(binaryMarker($this->bytes));
});

it('records binary values passed by hand the same way', function (): void {
    $entry = Audit::action('file.imported')->withoutTenant()->withMetadata(['checksum' => $this->bytes, 'nested' => ['raw' => $this->bytes]])->record();

    expect($entry->fresh()?->metadata)->toEqual(['checksum' => binaryMarker($this->bytes), 'nested' => ['raw' => binaryMarker($this->bytes)]]);
});
