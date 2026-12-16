<?php

declare(strict_types=1);

namespace Vimatech\AuditLog\Console;

use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;
use Vimatech\AuditLog\AuditRecorder;
use Vimatech\AuditLog\Contracts\RetentionPolicy;
use Vimatech\AuditLog\Models\AuditEntry;
use Vimatech\AuditLog\Support\AppendOnlyTrigger;

final class PruneAuditLog extends Command
{
    protected $signature = 'audit-log:prune
        {--dry-run : Report what would be removed and change nothing}
        {--chunk=1000 : Entries deleted per statement}';

    protected $description = 'Apply the configured retention policy to the audit log';

    public function handle(RetentionPolicy $policy, AuditRecorder $recorder): int
    {
        $cutoff = $policy->cutoff();

        if ($cutoff === null) {
            $this->info(sprintf('%s keeps every entry. Nothing to prune.', $policy::class));

            return self::SUCCESS;
        }

        $chunk = (int) $this->option('chunk');

        if ($chunk < 1) {
            $this->error('The chunk size must be at least 1.');

            return self::FAILURE;
        }

        $total = $this->expired($cutoff)->count();

        if ($total === 0) {
            $this->info(sprintf('No entry is older than %s.', $this->moment($cutoff)));

            return self::SUCCESS;
        }

        $oldest = (string) $this->expired($cutoff)->min('occurred_at');

        if ($this->option('dry-run')) {
            $this->info(sprintf('%d entries recorded between %s and %s would be removed by %s.', $total, $oldest, $this->moment($cutoff), $policy::class));

            return self::SUCCESS;
        }

        [$removed, $failure] = $this->deleteInChunks($cutoff, $chunk);

        if ($failure !== null) {
            try {
                $this->recordPrune($recorder, $policy, $oldest, $cutoff, $removed, completed: false);
            } catch (Throwable $unrecorded) {
                report($unrecorded);
            }

            throw $failure;
        }

        $this->recordPrune($recorder, $policy, $oldest, $cutoff, $removed, completed: true);

        $this->info(sprintf('%d entries recorded between %s and %s removed by %s.', $removed, $oldest, $this->moment($cutoff), $policy::class));

        return self::SUCCESS;
    }

    private function recordPrune(AuditRecorder $recorder, RetentionPolicy $policy, string $oldest, DateTimeInterface $cutoff, int $removed, bool $completed): void
    {
        $recorder->action('audit_log.pruned')
            ->withoutTenant()
            ->withMetadata([
                'policy' => $policy::class,
                'from' => $oldest,
                'until' => $this->moment($cutoff),
                'removed' => $removed,
                'completed' => $completed,
            ])
            ->record();
    }

    /** @return array{0: int, 1: Throwable|null} The entries removed, and what stopped the prune early. */
    private function deleteInChunks(DateTimeInterface $cutoff, int $chunk): array
    {
        $removed = 0;

        try {
            while (true) {
                // A bound id per row would hit the engines' placeholder limit (65535 on
                // PostgreSQL and MySQL, 32766 on SQLite) on a large chunk.
                $last = $this->expired($cutoff)->orderBy('id')->offset($chunk - 1)->limit(1)->value('id')
                    ?? $this->expired($cutoff)->max('id');

                if ($last === null) {
                    return [$removed, null];
                }

                $removed += AppendOnlyTrigger::whilePruning(
                    $this->entriesTable(),
                    fn (): int => $this->expired($cutoff)->where('id', '<=', $last)->delete(),
                    $this->connection(),
                );
            }
        } catch (Throwable $failure) {
            return [$removed, $failure];
        }
    }

    private function expired(DateTimeInterface $cutoff): Builder
    {
        return $this->query()->where('occurred_at', '<', $cutoff);
    }

    private function query(): Builder
    {
        return DB::connection($this->connection())->table($this->entriesTable());
    }

    private function moment(DateTimeInterface $moment): string
    {
        return $moment->format('Y-m-d H:i:s');
    }

    private function entriesTable(): string
    {
        return (new AuditEntry)->getTable();
    }

    private function connection(): ?string
    {
        /** @var string|null $connection */
        $connection = config('audit-log.pruning_connection') ?? config('audit-log.connection');

        return $connection;
    }
}
