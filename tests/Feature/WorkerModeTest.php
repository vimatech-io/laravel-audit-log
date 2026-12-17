<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Vimatech\AuditLog\AuditContext;
use Vimatech\AuditLog\Facades\Audit;
use Vimatech\AuditLog\Http\Middleware\SetAuditContext;
use Vimatech\AuditLog\Models\AuditEntry;
use Vimatech\AuditLog\Tests\Fixtures\AdminUser;
use Vimatech\AuditLog\Tests\Fixtures\ResolveTenancy;
use Vimatech\AuditLog\Tests\Fixtures\User;
use Vimatech\AuditLog\Tests\Fixtures\Workspace;

// Laravel reroutes the console events outside unit tests only.
uses(WithConsoleEvents::class);

it('discards what a previous request left behind when the runtime did not terminate it', function (): void {
    $admin = AdminUser::create(['name' => 'Support']);
    $workspace = Workspace::create(['name' => 'Previous tenant']);
    $middleware = app(SetAuditContext::class);

    $middleware->handle(Request::create('/first'), function () use ($admin, $workspace): Response {
        app(AuditContext::class)->impersonatedBy($admin)->because('Ticket SUP-7')->inTenant($workspace);

        return new Response;
    });

    $middleware->handle(Request::create('/second'), fn (): Response => new Response);

    $entry = Audit::record('probe');

    expect($entry->impersonator_id)->toBeNull()
        ->and($entry->reason)->toBeNull()
        ->and($entry->tenant_id)->toBeNull();
});

it('keeps what the current request set before the middleware ran', function (): void {
    $admin = AdminUser::create(['name' => 'Support']);
    $workspace = Workspace::create(['name' => 'Current tenant']);

    Route::middleware([ResolveTenancy::class, SetAuditContext::class])->get('/tenancy-first', fn (): int => Audit::record('probe')->id);

    $this->get('/tenancy-first')->assertOk();

    $entry = AuditEntry::query()->sole();

    expect($entry->tenant->is($workspace))->toBeTrue()
        ->and($entry->impersonator->is($admin))->toBeTrue()
        ->and($entry->reason)->toBe('Ticket SUP-7');
});

it('carries no impersonator or reason into the next request of a worker loop', function (): void {
    $owner = User::create(['name' => 'Owner']);
    $other = User::create(['name' => 'Other']);
    $admin = AdminUser::create(['name' => 'Support']);

    Route::middleware(SetAuditContext::class)->get('/impersonated', function () use ($admin): int {
        app(AuditContext::class)->impersonatedBy($admin)->because('Ticket SUP-7');

        return Audit::record('first')->id;
    });

    Route::middleware(SetAuditContext::class)->get('/plain', fn (): int => Audit::record('second')->id);

    $this->actingAs($owner)->get('/impersonated')->assertOk();
    $this->actingAs($other)->get('/plain')->assertOk();

    $second = AuditEntry::query()->forAction('second')->sole();

    expect($second->actor_id)->toBe((string) $other->id)
        ->and($second->impersonator_id)->toBeNull()
        ->and($second->reason)->toBeNull();
});

it('carries no context into the next job of a queue worker', function (): void {
    $alice = User::create(['name' => 'Alice']);

    $workspace = Workspace::create(['name' => 'First tenant']);

    app(AuditContext::class)->actingAs($alice, 'web')->because('First job')->inTenant($workspace);
    Audit::record('job.one');

    // Illuminate\Queue\Worker::resetScope(), between two jobs, same container
    app()->forgetScopedInstances();

    $second = Audit::record('job.two');

    expect($second->actor_id)->toBeNull()
        ->and($second->actor_guard)->toBeNull()
        ->and($second->reason)->toBeNull()
        ->and($second->tenant_id)->toBeNull();
});

it('clears the context when the application terminates', function (): void {
    $alice = User::create(['name' => 'Alice']);

    $workspace = Workspace::create(['name' => 'W']);

    app(AuditContext::class)->actingAs($alice, 'web')->inTenant($workspace)->fromRequest('req-1', '1.1.1.1', 'pest');

    app()->terminate();

    $context = app(AuditContext::class);

    expect($context->tenant())->toBeNull()
        ->and($context->actor())->toBeNull()
        ->and($context->actorGuard())->toBeNull()
        ->and($context->requestId())->toBeNull()
        ->and($context->ip())->toBeNull()
        ->and($context->userAgent())->toBeNull();
});

it('starts every command of one process from an empty context', function (): void {
    $workspace = Workspace::create(['name' => 'First tenant']);

    Artisan::command('audit-probe:first', function () use ($workspace): void {
        app(AuditContext::class)->inTenant($workspace)->because('First command');
        Audit::record('command.first');
    });
    Artisan::command('audit-probe:second', function (): void {
        Audit::record('command.second');
    });

    Artisan::call('audit-probe:first');
    Artisan::call('audit-probe:second');

    $second = AuditEntry::query()->forAction('command.second')->sole();

    expect($second->tenant_id)->toBeNull()
        ->and($second->reason)->toBeNull();
});

it('starts every scheduled task of one schedule:run from an empty context', function (): void {
    $workspace = Workspace::create(['name' => 'First tenant']);
    $schedule = app(Schedule::class);

    $schedule->call(function () use ($workspace): void {
        app(AuditContext::class)->inTenant($workspace)->because('First task');
        Audit::record('task.first');
    })->everyMinute();
    $schedule->call(fn () => Audit::record('task.second'))->everyMinute();

    Artisan::call('schedule:run');

    $second = AuditEntry::query()->forAction('task.second')->sole();

    expect(AuditEntry::query()->forAction('task.first')->sole()->tenant->is($workspace))->toBeTrue()
        ->and($second->tenant_id)->toBeNull()
        ->and($second->reason)->toBeNull();
});

it('gives the caller its own context back once a command it called returns', function (): void {
    $workspace = Workspace::create(['name' => 'Caller tenant']);
    $other = Workspace::create(['name' => 'Command tenant']);

    Artisan::command('audit-probe:inner', function () use ($other): void {
        app(AuditContext::class)->inTenant($other);
        Audit::record('command.inner');
    });

    app(AuditContext::class)->inTenant($workspace)->because('Caller');

    Artisan::call('audit-probe:inner');

    $after = Audit::record('caller.after');

    expect(AuditEntry::query()->forAction('command.inner')->sole()->tenant->is($other))->toBeTrue()
        ->and($after->tenant->is($workspace))->toBeTrue()
        ->and($after->reason)->toBe('Caller');
});

it('gives the caller its context back even when the command it called throws', function (): void {
    $workspace = Workspace::create(['name' => 'Caller tenant']);

    Artisan::command('audit-probe:failing', function (): void {
        app(AuditContext::class)->because('Inside the failing command');

        throw new RuntimeException('command failed');
    });

    app(AuditContext::class)->inTenant($workspace)->because('Caller');

    expect(fn () => Artisan::call('audit-probe:failing'))->toThrow(RuntimeException::class, 'command failed');

    expect(Audit::record('caller.after')->reason)->toBe('Caller');
});

it('shares the context with a sub-command run through $this->call()', function (): void {
    Artisan::command('audit-probe:sub', function (): void {
        Audit::record('command.sub');
    });
    Artisan::command('audit-probe:parent', function (): void {
        app(AuditContext::class)->because('Parent command');
        $this->call('audit-probe:sub');
    });

    Artisan::call('audit-probe:parent');

    expect(AuditEntry::query()->forAction('command.sub')->sole()->reason)->toBe('Parent command');
});

it('gives the caller its context back after schedule:run, even when a foreground task exits non-zero', function (): void {
    $workspace = Workspace::create(['name' => 'Caller tenant']);
    $schedule = app(Schedule::class);
    $schedule->exec('false')->everyMinute();
    $schedule->call(fn () => null)->everyMinute();

    app(AuditContext::class)->inTenant($workspace)->because('Caller');

    Artisan::call('schedule:run');

    $after = Audit::record('caller.after');

    expect($after->reason)->toBe('Caller')
        ->and($after->tenant->is($workspace))->toBeTrue();
});

it('refuses to resume an outer command while an inner one is still suspended', function (): void {
    $context = app(AuditContext::class);
    $outer = new stdClass;
    $inner = new stdClass;

    $context->because('Caller');
    $context->suspendFor($outer);
    $context->suspendFor($inner);

    expect(fn () => $context->resumeFor($outer))->toThrow(LogicException::class, 'out of order');

    $context->resumeFor($inner);
    $context->resumeFor($inner);
    $context->resumeFor($outer);

    expect($context->reason())->toBe('Caller');
});
