<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Events;

use App\Modules\Tenancy\Api\InstitutionType;
use App\Platform\Outbox\AbstractDomainEvent;

/** `tenancy.tenant-provisioned`: the identity module seeds the roles and creates the owner. */
final readonly class TenantProvisioned extends AbstractDomainEvent
{
    public const string TYPE = 'tenancy.tenant-provisioned';

    public function __construct(
        string $tenantId,
        public string $code,
        public InstitutionType $institutionType,
        public string $ownerName,
        public string $ownerPhone,
        public ?string $ownerEmail,
        public string $firstBranchId,
    ) {
        parent::__construct($tenantId, $tenantId);
    }

    public function aggregateType(): string
    {
        return 'Tenant';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return [
            'code' => $this->code,
            'institutionType' => $this->institutionType->value,
            'ownerName' => $this->ownerName,
            'ownerPhone' => $this->ownerPhone,
            'ownerEmail' => $this->ownerEmail,
            'firstBranchId' => $this->firstBranchId,
        ];
    }
}
