<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Console;

use App\Modules\Assessment\Online\OnlineExamService;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** `exams:auto-submit`: submits attempts left open past their deadline and grace, in every tenant (Kotlin `AttemptSweeper`, R14.1). */
#[Description('Submit online exam attempts whose time is up, in every tenant')]
#[Signature('exams:auto-submit')]
final class AutoSubmitAttempts extends Command
{
    public function handle(TenancyApi $tenancy, SystemAccess $system, OnlineExamService $online): int
    {
        $now = CarbonImmutable::now('UTC');
        $total = 0;
        foreach ($tenancy->activeTenantIds() as $tenant) {
            try {
                $total += (int) $system->asSystem($tenant, 'exam auto-submit', static fn (): int => $online->autoSubmitDue($now));
            } catch (Throwable $e) {
                Log::error("Auto-submit failed for tenant {$tenant}: ".$e->getMessage());
            }
        }
        $this->info("Submitted {$total} attempts");

        return self::SUCCESS;
    }
}
