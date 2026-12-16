<?php

declare(strict_types=1);

namespace Vimatech\AuditLog\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Vimatech\AuditLog\AuditContext;
use Vimatech\AuditLog\Models\AuditEntry;

final class SetAuditContext
{
    public const USER_AGENT_LENGTH = 1024;

    public function __construct(
        private readonly AuditContext $context,
        private readonly AuthFactory $auth,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        [$actor, $guard] = $this->resolveActor($request);

        $this->context
            ->forgetPreviousRequest($request)
            ->actingAs($actor, $guard)
            ->fromRequest(
                requestId: $this->requestId($request),
                ip: config('audit-log.capture.ip', true) ? $request->ip() : null,
                userAgent: config('audit-log.capture.user_agent', true) ? $this->fromClient($request->userAgent(), self::USER_AGENT_LENGTH) : null,
            );

        return $next($request);
    }

    private function requestId(Request $request): string
    {
        $header = config('audit-log.trust_request_id_header', true)
            ? $this->fromClient($request->header('X-Request-Id'), AuditEntry::REQUEST_ID_LENGTH)
            : null;

        return $header ?? (string) Str::uuid();
    }

    private function fromClient(?string $value, int $length): ?string
    {
        $value = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', mb_scrub((string) $value, 'UTF-8')));

        return $value === '' ? null : mb_substr($value, 0, $length);
    }

    /** @return array{0: Model|null, 1: string|null} */
    private function resolveActor(Request $request): array
    {
        /** @var array<int, string>|null $guards */
        $guards = config('audit-log.guards');

        if ($guards === null) {
            $user = $request->user();

            return [$user instanceof Model ? $user : null, null];
        }

        foreach ($guards as $guard) {
            $user = $this->auth->guard($guard)->user();

            if ($user instanceof Model) {
                return [$user, $guard];
            }
        }

        return [null, null];
    }
}
