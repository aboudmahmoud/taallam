<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Plans;

use App\Modules\Backoffice\Platform\PlatformContext;
use App\Modules\Tenancy\Api\UsageMeter;
use App\Modules\Tenancy\Api\UsageMetric;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Nightly metering and billing (Kotlin `PlatformMetering`, R33.2). Each institution is measured in its own context, and
 * its figures are kept as its own row; the platform keeps counts only. Allow-listed in `tenancy.system_callers`.
 */
final readonly class PlatformMetering
{
    /** @param iterable<UsageMeter> $meters */
    public function __construct(
        private PlatformContext $platform,
        private TenancyApi $tenancy,
        private SubscriptionService $plans,
        private SystemAccess $system,
        private iterable $meters,
    ) {}

    /** The scheduled run: yesterday's usage, then the invoices of the periods that ended. */
    public function nightly(): void
    {
        if ($this->platform->tenantId() === null) {
            return;
        }
        $today = $this->platform->today();
        $this->measure($today->subDay());
        $this->bill($today);
    }

    /** Measures `$day` for every active institution; running it again replaces the figures. Returns how many were measured. */
    public function measure(CarbonImmutable $day): int
    {
        $operator = $this->platform->tenantId();
        if ($operator === null) {
            return 0;
        }
        $ids = array_values(array_filter($this->tenancy->activeTenantIds(), static fn (string $id): bool => $id !== $operator));
        foreach ($ids as $id) {
            try {
                $this->system->asSystem($id, 'platform metering', function () use ($day): void {
                    $m = [];
                    foreach ($this->meters as $meter) {
                        $m = [...$m, ...$meter->measure($day)];
                    }
                    $figures = [
                        'active_students' => $m[UsageMetric::ActiveStudents->value] ?? 0, 'active_users' => $m[UsageMetric::ActiveUsers->value] ?? 0,
                        'storage_bytes' => $m[UsageMetric::StorageBytes->value] ?? 0, 'sms_sent' => $m[UsageMetric::SmsSent->value] ?? 0,
                        'pdf_rendered' => $m[UsageMetric::PdfRendered->value] ?? 0, 'measured_at' => Instant::toDb($this->platform->now()),
                    ];
                    TenantDB::upsert('backoffice_usage_record', ['day' => $day->toDateString(), ...$figures], ['tenant_id', 'day'], array_keys($figures));
                });
            } catch (Throwable $e) {
                report($e);
            }
        }

        return count($ids);
    }

    /**
     * Issues an invoice for each finished billing period, counted from the start of the subscription. Per-student plans bill
     * the highest number of active students measured in the period. One invoice per period, however often this runs.
     */
    public function bill(CarbonImmutable $today): int
    {
        if ($this->platform->tenantId() === null) {
            return 0;
        }

        return $this->system->asPlatform('platform billing', function () use ($today): int {
            $issued = 0;
            foreach (TenantDB::table('backoffice_subscription')->whereNull('ends_on')->orderBy('tenant_id')->get()->all() as $s) {
                $issued += $this->billOne($s, $today->startOfDay());
            }

            return $issued;
        });
    }

    private function billOne(stdClass $s, CarbonImmutable $today): int
    {
        $plan = $this->plans->byId((string) $s->plan_id);
        $months = SubscriptionService::CYCLE_MONTHS[$plan->billing_cycle] ?? 1;
        $start = CarbonImmutable::parse(substr((string) $s->starts_on, 0, 10), 'UTC');
        $tenant = (string) $s->tenant_id;
        $issued = 0;
        for ($n = 0; $start->addMonthsNoOverflow(($n + 1) * $months)->lessThanOrEqualTo($today); $n++) {
            $from = $start->addMonthsNoOverflow($n * $months)->toDateString();
            $to = $start->addMonthsNoOverflow(($n + 1) * $months)->subDay()->toDateString();
            $quantity = match ($plan->pricing) {
                'PER_STUDENT' => (int) TenantDB::table('backoffice_usage_record')->where('tenant_id', $tenant)->whereBetween('day', [$from, $to])->max('active_students'),
                'PER_MODULE' => count($plan->modules),
                default => 1,
            };
            $issued += TenantDB::insertOrIgnore('backoffice_platform_invoice', [
                'id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'plan_id' => $plan->id, 'period_from' => $from, 'period_to' => $to, 'quantity' => $quantity,
                'amount_minor' => $quantity * $plan->price_minor, 'currency' => $plan->currency, 'status' => 'ISSUED',
                'due_on' => CarbonImmutable::parse($to, 'UTC')->addDays(15)->toDateString(), 'issued_at' => Instant::toDb($this->platform->now()),
            ]);
        }

        return $issued;
    }
}
