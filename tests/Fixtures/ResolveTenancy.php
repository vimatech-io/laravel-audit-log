<?php

declare(strict_types=1);

namespace Vimatech\AuditLog\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vimatech\AuditLog\AuditContext;

final class ResolveTenancy
{
    public function handle(Request $request, Closure $next): Response
    {
        app(AuditContext::class)
            ->inTenant(Workspace::query()->sole())
            ->impersonatedBy(AdminUser::query()->first())
            ->because('Ticket SUP-7');

        return $next($request);
    }
}
