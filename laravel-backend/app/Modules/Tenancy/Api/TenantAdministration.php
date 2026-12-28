<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

use App\Modules\Tenancy\Features;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenancyApi;
use App\Modules\Tenancy\TenancyService;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;

/**
 * Changes a platform operator makes to institutions (Kotlin `TenantAdministration`, M33). The caller checks that it is an
 * operator. Each change runs as the system of the institution, with the operator's user, so the institution's own audit log
 * shows it. Allow-listed in `tenancy.system_callers`.
 */
final readonly class TenantAdministration
{
    public function __construct(
        private TenancyApi $tenancy,
        private TenancyService $service,
        private SystemAccess $system,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /**
     * Institutions by creation, newest first, after `$cursor` (a tenant id); the platform's own tenant is left out.
     *
     * @return list<TenantSummary>
     */
    public function list(?string $q, ?string $cursor, int $limit): array
    {
        $needle = $q === null || trim($q) === '' ? null : mb_strtolower(trim($q));
        // Ids are time-ordered (UUIDv7), so newest first is by id. A platform has thousands of institutions at most.
        $rows = Tenant::query()->where('code', '!=', TenancyApi::PLATFORM_CODE)
            ->when($cursor !== null, static fn ($w) => $w->where('id', '<', $cursor))->orderByDesc('id')->get()
            ->filter(static fn (Tenant $t): bool => $needle === null || str_contains($t->code, $needle) || str_contains(mb_strtolower((string) ($t->name['ar'] ?? '')), $needle)
                || str_contains(mb_strtolower((string) ($t->name['en'] ?? '')), $needle))
            ->take($limit);

        return array_values($rows->map(self::summaryOf(...))->all());
    }

    public function summary(string $tenantId): ?TenantSummary
    {
        $t = Tenant::query()->find($tenantId);

        return $t === null || $t->code === TenancyApi::PLATFORM_CODE ? null : self::summaryOf($t);
    }

    /** ACTIVE, SUSPENDED (nobody can sign in) or ARCHIVED. */
    public function setStatus(string $tenantId, string $status): void
    {
        if (! in_array($status, [Tenant::ACTIVE, Tenant::SUSPENDED, Tenant::ARCHIVED], true)) {
            throw new DomainProblem('invalid-status', 'Status must be ACTIVE, SUSPENDED or ARCHIVED');
        }
        $this->asInstitution($tenantId, 'tenant status', function () use ($tenantId, $status): void {
            $t = $this->institution($tenantId);
            if ($t->status === Tenant::PROVISIONING) {
                throw new ConflictProblem('tenant-provisioning', 'The institution is still being set up');
            }
            $from = $t->status;
            $t->status = $status;
            $t->save();
            $this->audit->record('tenant.status-changed', 'Tenant', $tenantId, ['status' => $from], ['status' => $status]);
        });
        $this->tenancy->forget($tenantId);
    }

    public function setPlan(string $tenantId, string $planKey): void
    {
        $this->asInstitution($tenantId, 'tenant plan', function () use ($tenantId, $planKey): void {
            $t = $this->institution($tenantId);
            $from = $t->plan_key;
            $t->plan_key = $planKey;
            $t->save();
            $this->audit->record('tenant.plan-changed', 'Tenant', $tenantId, ['plan' => $from], ['plan' => $planKey]);
        });
        $this->tenancy->forget($tenantId);
    }

    /** @param array<string, bool> $values */
    public function setFlags(string $tenantId, array $values): void
    {
        foreach (array_keys($values) as $key) {
            if (! in_array($key, Features::ALL, true)) {
                throw new DomainProblem('unknown-feature', "Unknown feature {$key}");
            }
        }
        $this->asInstitution($tenantId, 'tenant modules', function () use ($tenantId, $values): void {
            $this->institution($tenantId);
            $this->service->setFlags($values);
        });
    }

    /** @return array<string, bool> */
    public function flags(string $tenantId): array
    {
        return $this->asInstitution($tenantId, 'tenant modules', function () use ($tenantId): array {
            $this->institution($tenantId);

            return $this->tenancy->featureFlags();
        });
    }

    /** @return list<string> every module key a plan can include */
    public function features(): array
    {
        return Features::ALL;
    }

    private function institution(string $id): Tenant
    {
        $t = Tenant::query()->find($id);
        if ($t === null || $t->code === TenancyApi::PLATFORM_CODE) {
            throw new NotFoundProblem('Tenant', $id);
        }

        return $t;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $block
     * @return T
     */
    private function asInstitution(string $tenantId, string $reason, \Closure $block): mixed
    {
        if ($this->summary($tenantId) === null) {
            throw new NotFoundProblem('Tenant', $tenantId);
        }

        return $this->system->asSystem($tenantId, $reason, $block, $this->context->userIdOrNull());
    }

    private static function summaryOf(Tenant $t): TenantSummary
    {
        return new TenantSummary($t->id, $t->code, $t->name, $t->institution_type, $t->status, $t->deployment, $t->plan_key, $t->created_at, $t->version);
    }
}
