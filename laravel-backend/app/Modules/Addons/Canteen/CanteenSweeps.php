<?php

declare(strict_types=1);

namespace App\Modules\Addons\Canteen;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Every hour: cancel top-ups nobody paid for three days, in every active tenant (Kotlin `CanteenSweeper`). Allow-listed in `tenancy.system_callers`. */
final readonly class CanteenSweeps
{
    public function __construct(private TenancyApi $tenancy, private SystemAccess $system, private CanteenService $canteen) {}

    public function sweep(): int
    {
        $n = 0;
        foreach ($this->tenancy->activeTenantIds() as $tenant) {
            try {
                $n += $this->system->asSystem($tenant, 'canteen sweep', fn (): int => $this->canteen->sweep());
            } catch (Throwable $e) {
                Log::warning("Canteen sweep failed for tenant {$tenant}: ".$e->getMessage());
            }
        }

        return $n;
    }
}
