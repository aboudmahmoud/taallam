<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Console;

use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\Api\ProvisionTenant;
use App\Modules\Tenancy\TenancyApi;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Creates the platform's own tenant and its first operator when an operator phone is configured (Kotlin
 * `PlatformBootstrap`, run there on every start). The operator signs in by OTP with the code `taallam-platform`. Run it once
 * after deploying; it does nothing when the platform tenant exists or no phone is set.
 */
#[Signature('platform:bootstrap')]
#[Description('Creates the platform tenant and its first operator from taallam.platform.operator_phone')]
final class BootstrapPlatform extends Command
{
    public function handle(TenancyApi $tenancy): int
    {
        $phone = (string) config('taallam.platform.operator_phone', '');
        if ($phone === '' || $tenancy->findTenantIdByCode(TenancyApi::PLATFORM_CODE) !== null) {
            $this->info('Nothing to do');

            return self::SUCCESS;
        }
        $tenancy->provision(new ProvisionTenant(
            TenancyApi::PLATFORM_CODE, ['ar' => 'منصة تعلّم', 'en' => "Ta'allam platform"], InstitutionType::School,
            (string) config('taallam.platform.operator_name', 'Platform operator'), $phone, null, ['ar' => 'المنصة', 'en' => 'Platform'],
        ));
        $this->info('Created the platform tenant and its first operator');

        return self::SUCCESS;
    }
}
