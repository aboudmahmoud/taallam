<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Api\TenantSettings;
use App\Modules\Tenancy\Models\Branch;
use App\Modules\Tenancy\Models\FeatureFlag;
use App\Modules\Tenancy\Models\Tenant;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Versioning\Versioning;
use InvalidArgumentException;

/** The context tenant's settings, branches and flags (Kotlin `TenancyService`). */
final readonly class TenancyService
{
    public function __construct(
        public TenancyApi $tenancy,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    public function currentTenant(): Tenant
    {
        return Tenant::query()->find($this->context->require()->requireTenant()) ?? throw new NotFoundProblem('Tenant', 'current');
    }

    /** @param array<string, string|null>|null $name */
    public function updateSettings(?array $name, TenantSettings $settings, ?int $expectedVersion): Tenant
    {
        return TenantDB::transaction(function () use ($name, $settings, $expectedVersion): Tenant {
            $tenant = $this->currentTenant();
            Versioning::checkModel($tenant, $expectedVersion);
            $before = $tenant->settings;
            if ($name !== null) {
                $tenant->name = $name;
            }
            $tenant->settings = $settings;
            $this->audit->record('tenant.settings-updated', 'Tenant', $tenant->id,
                ['settings' => $before->kotlinString()], ['settings' => $settings->kotlinString()]);
            $tenant->save();
            $this->tenancy->forget($tenant->id);

            return $tenant;
        });
    }

    /** @return list<Branch> ordered by code */
    public function listBranches(): array
    {
        return array_values(Branch::query()->orderBy('code')->get()->all());
    }

    /**
     * @param  array<string, string|null>  $name
     * @param  array<string, string|null>|null  $address
     */
    public function createBranch(string $code, array $name, ?array $address, ?string $phone): Branch
    {
        return TenantDB::transaction(function () use ($code, $name, $address, $phone): Branch {
            if (Branch::query()->where('code', $code)->exists()) {
                throw new ConflictProblem('branch-code-taken', "Branch code {$code} already exists");
            }
            $branch = Branch::query()->create(['code' => $code, 'name' => $name, 'address' => $address, 'phone' => $phone]);
            $this->audit->record('branch.created', 'Branch', $branch->id, after: ['code' => $code]);

            return $branch;
        });
    }

    /**
     * @param  array<string, string|null>  $name
     * @param  array<string, string|null>|null  $address
     */
    public function updateBranch(string $id, string $code, array $name, ?array $address, ?string $phone, ?int $expectedVersion): Branch
    {
        return TenantDB::transaction(function () use ($id, $code, $name, $address, $phone, $expectedVersion): Branch {
            $branch = Branch::query()->find($id) ?? throw new NotFoundProblem('Branch', $id);
            Versioning::checkModel($branch, $expectedVersion);
            $branch->fill(['code' => $code, 'name' => $name, 'address' => $address, 'phone' => $phone])->save();

            return $branch;
        });
    }

    /** @param array<string, bool> $values */
    public function setFlags(array $values): void
    {
        TenantDB::transaction(function () use ($values): void {
            foreach ($values as $key => $enabled) {
                if (! in_array($key, Features::ALL, true)) {
                    throw new InvalidArgumentException("Unknown feature {$key}");
                }
                $flag = FeatureFlag::query()->where('flag_key', $key)->first() ?? new FeatureFlag(['flag_key' => $key]);
                $flag->enabled = $enabled;
                $flag->save();
            }
            $this->audit->record('tenant.flags-updated', 'Tenant', $this->context->tenantId(), after: $values);
        });
    }
}
