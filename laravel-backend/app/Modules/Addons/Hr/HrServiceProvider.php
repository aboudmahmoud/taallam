<?php

declare(strict_types=1);

namespace App\Modules\Addons\Hr;

use App\Modules\Finance\Api\StaffLeave;
use Illuminate\Support\ServiceProvider;

/** HR add-on (Kotlin `addons` HR, M34): leave requests, approvals and balances; payroll reads the approved days. */
final class HrServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([LeaveService::class], StaffLeave::TAG);
    }
}
