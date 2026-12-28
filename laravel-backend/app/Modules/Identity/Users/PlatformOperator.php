<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\Api\ProvisionTenant;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;

/**
 * platform:ensure-operator: the platform tenant and its operator, made now instead of by the outbox worker, for a
 * server where the worker has not run or failed. The same steps as provisioning ({@see IdentityService::provisionOwner}),
 * so the event, when it is delivered later, finds the account and the role and adds nothing.
 */
final readonly class PlatformOperator
{
    public function __construct(
        private TenancyApi $tenancy,
        private SystemAccess $system,
        private IdentityService $identity,
        private AuditTrail $audit,
    ) {}

    /** @return array{userId: string, created: bool, tenantCreated: bool} */
    public function ensure(string $displayName, string $phoneE164): array
    {
        $tenantId = $this->tenancy->findTenantIdByCode(TenancyApi::PLATFORM_CODE);
        $tenantCreated = false;
        // A tenant left PROVISIONING by a failed second step is finished by provisioning it again.
        if ($tenantId === null || $this->tenancy->tenantInfo($tenantId)?->status === 'PROVISIONING') {
            $tenantId = $this->tenancy->provision(new ProvisionTenant(
                TenancyApi::PLATFORM_CODE, ['ar' => 'منصة تعلّم', 'en' => "Ta'allam platform"], InstitutionType::School,
                $displayName, $phoneE164, null, ['ar' => 'المنصة', 'en' => 'Platform'],
            ))->id;
            $tenantCreated = true;
        }

        return $this->system->asSystem($tenantId, 'console: platform:ensure-operator', fn (): array => TenantDB::transaction(function () use ($displayName, $phoneE164, $tenantCreated): array {
            $created = $this->identity->findByLogin($phoneE164) === null;
            $userId = $this->identity->provisionOwner($displayName, $phoneE164, null);
            $this->audit->record('platform.operator-ensured-by-console', 'User', $userId, after: ['created' => $created]);

            return ['userId' => $userId, 'created' => $created, 'tenantCreated' => $tenantCreated];
        }));
    }
}
