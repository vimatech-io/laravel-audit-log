<?php

declare(strict_types=1);

namespace Vimatech\AuditLog;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Vimatech\AuditLog\Console\PruneAuditLog;
use Vimatech\AuditLog\Contracts\RetentionPolicy;

final class AuditLogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/audit-log.php', 'audit-log');

        $this->app->scoped(AuditContext::class);
        $this->app->singleton(AuditRecorder::class);

        $this->app->bind(RetentionPolicy::class, function (): RetentionPolicy {
            /** @var class-string<RetentionPolicy> $policy */
            $policy = config('audit-log.retention');

            return $this->app->make($policy);
        });

        $this->app->terminating(function (): void {
            if ($this->app->resolved(AuditContext::class)) {
                $this->app->make(AuditContext::class)->flush();
            }
        });
    }

    public function boot(Dispatcher $events): void
    {
        $events->listen(CommandStarting::class, fn (CommandStarting $event) => $this->context()->suspendFor($event->input));
        $events->listen(CommandFinished::class, fn (CommandFinished $event) => $this->context()->resumeFor($event->input));
        $events->listen(ScheduledTaskStarting::class, fn (ScheduledTaskStarting $event) => $this->context()->suspendFor($event->task));
        $events->listen(ScheduledTaskFinished::class, fn (ScheduledTaskFinished $event) => $this->context()->resumeFor($event->task));
        $events->listen(ScheduledTaskFailed::class, fn (ScheduledTaskFailed $event) => $this->context()->resumeFor($event->task));

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/audit-log.php' => config_path('audit-log.php'),
        ], 'audit-log-config');

        $this->publishes([
            __DIR__.'/../database/migrations/create_audit_log_entries_table.php' => database_path(
                'migrations/'.date('Y_m_d_His').'_create_audit_log_entries_table.php'
            ),
        ], 'audit-log-migrations');

        $this->commands([PruneAuditLog::class]);
    }

    private function context(): AuditContext
    {
        return $this->app->make(AuditContext::class);
    }
}
