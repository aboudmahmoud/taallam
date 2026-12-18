<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Api\BranchInfo;
use App\Modules\Tenancy\Api\ProvisionTenant;
use App\Modules\Tenancy\Api\TenantInfo;
use App\Modules\Tenancy\Events\TenantProvisioned;
use App\Modules\Tenancy\Models\Branch;
use App\Modules\Tenancy\Models\FeatureFlag;
use App\Modules\Tenancy\Models\Tenant;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\Contracts\FeatureFlags;
use App\Platform\Tenancy\Contracts\TenantCodeResolver;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use InvalidArgumentException;

/**
 * Public interface of the tenancy module for other modules (Kotlin `TenancyApi`, implemented by
 * `TenancyService`). Also resolves `X-Tenant-Code` for anonymous requests.
 *
 * Scoped (one instance per request): the code → id memo never outlives a request.
 */
final class TenancyApi implements FeatureFlags, TenantCodeResolver
{
    /** The reserved tenant whose users are the platform's operators. No institution can take this code. */
    public const string PLATFORM_CODE = 'taallam-platform';

    /** @var array<string, string|null> */
    private array $codes = [];

    /** @var array<string, TenantInfo|null> */
    private array $infos = [];

    public function __construct(
        private readonly TenantContext $context,
        private readonly SystemAccess $system,
        private readonly OutboxWriter $outbox,
        private readonly AuditTrail $audit,
    ) {}

    public function findTenantIdByCode(string $code): ?string
    {
        $code = strtolower($code);
        if (! array_key_exists($code, $this->codes)) {
            $id = Tenant::query()->where('code', $code)->value('id');
            $this->codes[$code] = is_string($id) ? $id : null;
        }

        return $this->codes[$code];
    }

    /** Drops what this request remembers about a tenant, after its row changed. */
    public function forget(string $tenantId): void
    {
        unset($this->infos[$tenantId]);
        $this->codes = array_filter($this->codes, static fn (?string $id): bool => $id !== $tenantId);
    }

    public function tenantIdFor(string $code): ?string
    {
        return $this->findTenantIdByCode($code);
    }

    public function tenantInfo(string $tenantId): ?TenantInfo
    {
        if (! array_key_exists($tenantId, $this->infos)) {
            $this->infos[$tenantId] = Tenant::query()->find($tenantId)?->info();
        }

        return $this->infos[$tenantId];
    }

    /** @return list<string> every tenant that is not suspended or deleted, for background sweeps */
    public function activeTenantIds(): array
    {
        /** @var list<string> */
        return Tenant::query()->where('status', Tenant::ACTIVE)->orderBy('id')->pluck('id')->all();
    }

    /** @return list<string> branch ids of the context tenant, by code */
    public function branchIds(): array
    {
        return array_map(static fn (BranchInfo $b): string => $b->id, $this->branches());
    }

    /** @return list<BranchInfo> */
    public function branches(): array
    {
        return array_values(Branch::query()->orderBy('code')->get()
            ->map(static fn (Branch $b): BranchInfo => new BranchInfo($b->id, $b->code, $b->name))->all());
    }

    /** @return array<string, bool> every feature of {@see Features::ALL} for the context tenant; unknown → off */
    public function featureFlags(): array
    {
        /** @var array<string, bool> $stored */
        $stored = FeatureFlag::query()->pluck('enabled', 'flag_key')->map(static fn (mixed $v): bool => (bool) $v)->all();

        return array_combine(Features::ALL, array_map(static fn (string $f): bool => $stored[$f] ?? false, Features::ALL));
    }

    /** Kotlin `FeatureFlags.isEnabled`: without a tenant everything is on; a feature outside the list is on. */
    public function isEnabled(string $feature): bool
    {
        if (! $this->context->hasTenant()) {
            return true;
        }

        return $this->featureFlags()[$feature] ?? true;
    }

    /**
     * Two transactions, as in Kotlin: the tenant row first (PROVISIONING), then — as the system in
     * the new tenant — the main branch, the default flags, activation and `tenancy.tenant-provisioned`.
     * If the second step fails the tenant stays PROVISIONING and provisioning can run again.
     */
    public function provision(ProvisionTenant $request): TenantInfo
    {
        if (preg_match('/^[a-z0-9-]{3,40}$/', $request->code) !== 1) {
            throw new InvalidArgumentException('Tenant code must be 3-40 lowercase letters, digits or dashes');
        }

        $tenantId = TenantDB::transaction(function () use ($request): string {
            $existing = Tenant::query()->where('code', $request->code)->first();
            if ($existing === null) {
                return Tenant::query()->create([
                    'code' => $request->code,
                    'name' => $request->name,
                    'institution_type' => $request->institutionType,
                    'settings' => $request->settings,
                    'plan_key' => $request->planKey,
                ])->id;
            }
            if ($existing->status === Tenant::PROVISIONING) {
                return $existing->id;
            }

            throw new ConflictProblem('tenant-code-taken', "Tenant code {$request->code} is taken");
        });
        unset($this->codes[$request->code], $this->infos[$tenantId]);

        return $this->system->asSystem($tenantId, 'provision tenant', fn (): TenantInfo => TenantDB::transaction(function () use ($tenantId, $request): TenantInfo {
            $tenant = Tenant::query()->findOrFail($tenantId);
            $branch = Branch::query()->where('code', 'main')->first()
                ?? Branch::query()->create(['code' => 'main', 'name' => $request->firstBranchName]);
            $existing = FeatureFlag::query()->pluck('flag_key')->all();
            foreach (Features::defaultsFor($request->institutionType) as $key => $enabled) {
                if (! in_array($key, $existing, true)) {
                    FeatureFlag::query()->create(['flag_key' => $key, 'enabled' => $enabled]);
                }
            }
            $tenant->status = Tenant::ACTIVE;
            $tenant->save();
            $this->outbox->record(new TenantProvisioned(
                $tenant->id, $tenant->code, $tenant->institution_type,
                $request->ownerName, $request->ownerPhone, $request->ownerEmail, $branch->id,
            ));
            $this->audit->record('tenant.provisioned', 'Tenant', $tenant->id, after: ['code' => $tenant->code, 'type' => $tenant->institution_type->value]);
            unset($this->infos[$tenantId]);

            return $tenant->info();
        }), $this->context->userIdOrNull());
    }
}
