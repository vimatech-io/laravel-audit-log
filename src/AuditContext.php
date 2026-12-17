<?php

declare(strict_types=1);

namespace Vimatech\AuditLog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use LogicException;
use WeakReference;

final class AuditContext
{
    private ?Model $tenant = null;

    private ?Model $actor = null;

    private ?string $actorGuard = null;

    private ?Model $impersonator = null;

    private ?string $reason = null;

    private ?string $requestId = null;

    private ?string $ip = null;

    private ?string $userAgent = null;

    /** @var WeakReference<Request>|null */
    private ?WeakReference $request = null;

    /** @var list<array{0: object, 1: self}> */
    private array $suspended = [];

    public function inTenant(?Model $tenant): self
    {
        $this->tenant = $tenant;

        return $this;
    }

    public function actingAs(?Model $actor, ?string $guard = null): self
    {
        $this->actor = $actor;
        $this->actorGuard = $actor === null ? null : $guard;

        return $this;
    }

    public function impersonatedBy(?Model $impersonator): self
    {
        $this->impersonator = $impersonator;

        return $this;
    }

    public function because(?string $reason): self
    {
        $this->reason = $reason;

        return $this;
    }

    public function fromRequest(?string $requestId, ?string $ip = null, ?string $userAgent = null): self
    {
        $this->requestId = $requestId;
        $this->ip = $ip;
        $this->userAgent = $userAgent;

        return $this;
    }

    public function forgetPreviousRequest(Request $current): self
    {
        if ($this->request !== null && $this->request->get() !== $current) {
            $this->flush();
        }

        $this->request = WeakReference::create($current);

        return $this;
    }

    public function tenant(): ?Model
    {
        return $this->tenant;
    }

    public function actor(): ?Model
    {
        return $this->actor;
    }

    public function actorGuard(): ?string
    {
        return $this->actorGuard;
    }

    public function impersonator(): ?Model
    {
        return $this->impersonator;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    public function requestId(): ?string
    {
        return $this->requestId;
    }

    public function ip(): ?string
    {
        return $this->ip;
    }

    public function userAgent(): ?string
    {
        return $this->userAgent;
    }

    /**
     * @internal Called around each console command and scheduled task, with the
     *           object identifying it, so each one starts from an empty context.
     */
    public function suspendFor(object $scope): void
    {
        $saved = clone $this;
        $saved->suspended = [];
        $this->suspended[] = [$scope, $saved];

        $this->flush();
    }

    /**
     * @internal Laravel 13 reports a failed foreground task as finished, then as
     *           failed: the second call finds its scope already resumed and does
     *           nothing.
     */
    public function resumeFor(object $scope): void
    {
        $frame = end($this->suspended);

        if ($frame === false || $frame[0] !== $scope) {
            foreach ($this->suspended as [$suspended]) {
                if ($suspended === $scope) {
                    throw new LogicException('The audit context was resumed out of order: an inner command or task never reported its end.');
                }
            }

            return;
        }

        array_pop($this->suspended);
        $saved = $frame[1];

        $this->tenant = $saved->tenant;
        $this->actor = $saved->actor;
        $this->actorGuard = $saved->actorGuard;
        $this->impersonator = $saved->impersonator;
        $this->reason = $saved->reason;
        $this->requestId = $saved->requestId;
        $this->ip = $saved->ip;
        $this->userAgent = $saved->userAgent;
        $this->request = $saved->request;
    }

    public function flush(): void
    {
        $this->tenant = null;
        $this->actor = null;
        $this->actorGuard = null;
        $this->impersonator = null;
        $this->reason = null;
        $this->requestId = null;
        $this->ip = null;
        $this->userAgent = null;
        $this->request = null;
    }
}
