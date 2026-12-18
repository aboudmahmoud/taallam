<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

/** Kotlin `ProvisionTenant`. */
final readonly class ProvisionTenant
{
    /**
     * @param  array<string, string|null>  $name
     * @param  array<string, string|null>  $firstBranchName
     */
    public function __construct(
        public string $code,
        public array $name,
        public InstitutionType $institutionType,
        public string $ownerName,
        public string $ownerPhone,
        public ?string $ownerEmail,
        public array $firstBranchName,
        public TenantSettings $settings = new TenantSettings,
        public ?string $planKey = null,
    ) {}
}
