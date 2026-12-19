<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Plans;

use App\Modules\Backoffice\Models\Plan;
use App\Modules\Backoffice\Platform\PlatformContext;
use App\Modules\Tenancy\Api\TenantAdministration;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use stdClass;

/**
 * Plans, subscriptions, usage and invoices of the platform itself (Kotlin `SubscriptionService`, R33.2). Subscriptions,
 * usage and invoices carry the institution's tenant_id: operators read and write them on the audited platform path
 * ({@see SystemAccess::asPlatform()}); an institution reads its own invoices in its own context. Allow-listed in
 * `tenancy.system_callers`.
 */
final readonly class SubscriptionService
{
    public const array CYCLE_MONTHS = ['MONTHLY' => 1, 'TERMLY' => 4, 'YEARLY' => 12];

    public const array PRICING = ['PER_STUDENT', 'PER_MODULE', 'FLAT'];

    public function __construct(
        private PlatformContext $platform,
        private TenantAdministration $tenants,
        private SystemAccess $system,
        private AuditTrail $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->platform->requireOperator();

        return array_values(Plan::query()->orderBy('price_minor')->orderBy('plan_key')->get()->map(static fn (Plan $p): array => $p->dto())->all());
    }

    public function byId(string $id): Plan
    {
        return Plan::query()->find($id) ?? throw new NotFoundProblem('Plan', $id);
    }

    /**
     * @param  array{key: string, name: array<string, string|null>, pricing: string, priceMinor: int, currency: string, billingCycle: string, modules: list<string>, limits: array<string, int>}  $b
     * @return array<string, mixed>
     */
    public function create(array $b): array
    {
        $this->platform->requireOperator();
        if (preg_match('/^[a-z0-9-]{2,40}$/', $b['key']) !== 1) {
            throw new DomainProblem('invalid-key', 'A plan key is 2-40 lowercase letters, digits or dashes');
        }
        if (! in_array($b['pricing'], self::PRICING, true)) {
            throw new DomainProblem('invalid-pricing', "Unknown pricing {$b['pricing']}");
        }
        if (! array_key_exists($b['billingCycle'], self::CYCLE_MONTHS)) {
            throw new DomainProblem('invalid-cycle', "Unknown billing cycle {$b['billingCycle']}");
        }
        if ($b['priceMinor'] < 0 || preg_match('/^[A-Z]{3}$/', $b['currency']) !== 1) {
            throw new DomainProblem('invalid-price', 'Enter a price and a 3-letter currency');
        }
        foreach ($b['modules'] as $m) {
            if (! in_array($m, $this->tenants->features(), true)) {
                throw new DomainProblem('unknown-feature', "Unknown module {$m}");
            }
        }

        return TenantDB::transaction(function () use ($b): array {
            if (Plan::query()->where('plan_key', $b['key'])->exists()) {
                throw new ConflictProblem('plan-exists', "Plan {$b['key']} already exists");
            }
            $plan = Plan::query()->create([
                'id' => (string) Str::uuid7(), 'plan_key' => $b['key'], 'name' => $b['name'], 'pricing' => $b['pricing'], 'price_minor' => $b['priceMinor'],
                'currency' => $b['currency'], 'billing_cycle' => $b['billingCycle'], 'modules' => array_values(array_unique($b['modules'])), 'limits' => $b['limits'],
                'created_at' => $this->platform->now(),
            ]);
            $this->audit->record('platform.plan.create', 'Plan', $plan->id, after: ['key' => $b['key'], 'priceMinor' => $b['priceMinor']]);

            return $this->byId($plan->id)->dto();
        });
    }

    /** Starts (or moves) the institution's subscription; the modules of the plan limit what can be switched on. */
    public function subscribe(string $tenantId, string $planId, ?string $template): void
    {
        $this->platform->requireOperator();
        $plan = $this->byId($planId);
        $today = $this->platform->today()->toDateString();
        $this->system->asPlatform('platform subscription', fn () => TenantDB::transaction(function () use ($tenantId, $planId, $template, $today, $plan): void {
            $open = TenantDB::table('backoffice_subscription')->where('tenant_id', $tenantId)->whereNull('ends_on')->lockForUpdate()->value('plan_id');
            if ($open === $planId) {
                return;
            }
            TenantDB::table('backoffice_subscription')->where('tenant_id', $tenantId)->whereNull('ends_on')->update(['ends_on' => $today]);
            TenantDB::insert('backoffice_subscription', [
                'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'plan_id' => $planId, 'starts_on' => $today, 'template' => $template,
                'created_at' => Instant::toDb($this->platform->now()),
            ]);
            $this->audit->record('platform.subscription.start', 'Tenant', $tenantId, after: ['plan' => $plan->plan_key]);
        }));
    }

    public function planOf(string $tenantId): ?Plan
    {
        $id = $this->system->asPlatform('platform subscription', static fn (): mixed => TenantDB::table('backoffice_subscription')
            ->where('tenant_id', $tenantId)->whereNull('ends_on')->value('plan_id'));

        return is_string($id) ? Plan::query()->find($id) : null;
    }

    /** @return list<array<string, mixed>> */
    public function usage(?string $tenantId, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $this->platform->requireOperator();
        $end = $to ?? $this->platform->today();
        $rows = $this->system->asPlatform('platform usage', static fn (): array => TenantDB::table('backoffice_usage_record')
            ->when($tenantId !== null, static fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereBetween('day', [($from ?? $end->subDays(30))->toDateString(), $end->toDateString()])
            ->orderByDesc('day')->orderBy('tenant_id')->limit(2000)->get()->all());

        return array_values(array_map(static fn (stdClass $r): array => [
            'tenantId' => (string) $r->tenant_id, 'day' => substr((string) $r->day, 0, 10), 'activeStudents' => (int) $r->active_students,
            'activeUsers' => (int) $r->active_users, 'storageBytes' => (int) $r->storage_bytes, 'smsSent' => (int) $r->sms_sent, 'pdfRendered' => (int) $r->pdf_rendered,
        ], $rows));
    }

    /**
     * Operators see every institution's invoices (or one's); an institution sees its own.
     *
     * @return list<array<string, mixed>>
     */
    public function invoices(?string $tenantId): array
    {
        $read = static fn (): array => TenantDB::table('backoffice_platform_invoice')
            ->when($tenantId !== null, static fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderByDesc('period_from')->orderBy('tenant_id')->limit(500)->get()->all();
        $rows = $this->platform->isOperator() ? $this->system->asPlatform('platform invoices', $read) : $read();
        $today = $this->platform->today()->toDateString();

        return array_values(array_map(static function (stdClass $r) use ($today): array {
            $due = substr((string) $r->due_on, 0, 10);
            $status = (string) $r->status;

            return [
                'id' => (string) $r->id, 'tenantId' => (string) $r->tenant_id, 'period' => substr((string) $r->period_from, 0, 10).' – '.substr((string) $r->period_to, 0, 10),
                'quantity' => (int) $r->quantity, 'amount' => ['amountMinor' => (int) $r->amount_minor, 'currency' => (string) $r->currency],
                'status' => $status === 'ISSUED' && $due < $today ? 'OVERDUE' : $status, 'dueOn' => $due,
            ];
        }, $rows));
    }

    /**
     * Records that an invoice was paid (outside the platform, by transfer) or voided.
     *
     * @return array<string, mixed>
     */
    public function settle(string $id, string $status): array
    {
        $this->platform->requireOperator();
        if (! in_array($status, ['PAID', 'VOID'], true)) {
            throw new DomainProblem('invalid-status', 'An invoice is marked PAID or VOID');
        }
        $this->system->asPlatform('platform invoice settlement', function () use ($id, $status): void {
            $changed = TenantDB::table('backoffice_platform_invoice')->where('id', $id)->where('status', 'ISSUED')
                ->update(['status' => $status, 'settled_at' => Instant::toDb($this->platform->now())]);
            if ($changed === 0) {
                if (! TenantDB::table('backoffice_platform_invoice')->where('id', $id)->exists()) {
                    throw new NotFoundProblem('Invoice', $id);
                }
                throw new ConflictProblem('invoice-settled', 'The invoice is already settled');
            }
        });
        $this->audit->record('platform.invoice.settle', 'PlatformInvoice', $id, after: ['status' => $status]);

        foreach ($this->invoices(null) as $invoice) {
            if ($invoice['id'] === $id) {
                return $invoice;
            }
        }

        throw new NotFoundProblem('Invoice', $id);
    }
}
