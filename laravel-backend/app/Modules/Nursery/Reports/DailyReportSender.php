<?php

declare(strict_types=1);

namespace App\Modules\Nursery\Reports;

use App\Modules\Nursery\Support\NurseryAccess;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Sends each nursery's reports at its configured time (Kotlin `DailyReportSender`). Reports written later go out on the next
 * pass. Allow-listed in `tenancy.system_callers`.
 */
final readonly class DailyReportSender
{
    public function __construct(private TenancyApi $tenancy, private SystemAccess $system, private ReportService $reports, private NurseryAccess $access) {}

    public function sweepAll(): void
    {
        foreach ($this->tenancy->activeTenantIds() as $t) {
            try {
                $this->sweep($t);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Sends the drafts of today when the sending time has come; returns how many. */
    public function sweep(string $tenantId): int
    {
        return $this->system->asSystem($tenantId, 'nursery daily reports', function (): int {
            if (($this->tenancy->featureFlags()['nursery'] ?? false) !== true) {
                return 0;
            }
            $s = $this->reports->settings();
            $local = $this->access->now()->setTimezone($this->access->zone());
            if (! $s['autoSend'] || $local->format('H:i') < $s['sendAt']) {
                return 0;
            }

            return $this->reports->send(CarbonImmutable::parse($local->toDateString(), 'UTC'), null);
        });
    }
}
