<?php

declare(strict_types=1);

namespace App\Modules\Finance\Reports;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Finance\BackOffice\BackOfficeService;
use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Billing\FeeKinds;
use App\Modules\Finance\Models\CashierShift;
use App\Modules\Finance\Models\DiscountGrant;
use App\Modules\Finance\Models\DiscountRule;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\ExpenseCategory;
use App\Modules\Finance\Models\FeeItem;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\InvoiceLine;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentReversal;
use App\Modules\Finance\Models\PayrollRun;
use App\Modules\Finance\Payments\PaymentService;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\Identity\Api\UserContact;
use App\Modules\Identity\IdentityApi;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\BranchInfo;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

/**
 * Finance reports (Kotlin `FinanceReports`, M22, R22.3), each scoped to the caller's branches. Contract schema
 * TabularReport: MONEY cells are minor units of `currency`.
 *
 * @phpstan-type Column array{key: string, label: array{ar: string, en: string}, type: string}
 * @phpstan-type Report array{columns: list<Column>, rows: list<array<string, mixed>>, totals: array<string, mixed>, currency: string}
 */
final readonly class FinanceReports
{
    public const array METHODS = PaymentService::METHODS;

    public function __construct(
        private BackOfficeService $backOffice,
        private PaymentService $payments,
        private PeopleApi $people,
        private AcademicApi $academic,
        private TenancyApi $tenancy,
        private IdentityApi $identity,
        private FinanceAccess $access,
        private FinanceCalendar $calendar,
    ) {}

    /** @return Report */
    public function build(string $report, ?CarbonImmutable $from, ?CarbonImmutable $to, ?string $branchId, ?string $groupBy): array
    {
        if ($branchId !== null) {
            $this->access->requireBranch($branchId);
        }
        $today = $this->calendar->today();
        $start = $from ?? $today->startOfMonth();
        $end = $to ?? $today;
        if ($end->lt($start)) {
            throw new DomainProblem('invalid-range', 'to is before from');
        }
        $allowed = $this->access->branches();
        $branches = $allowed !== null ? ($branchId !== null ? [$branchId] : $allowed) : ($branchId !== null ? [$branchId] : null);
        $inScope = static fn (string $b): bool => $branches === null || in_array($b, $branches, true);

        return match ($report) {
            'daily-collections' => $this->collections($start, $end, $groupBy ?? 'DAY', $inScope),
            'outstanding' => $this->outstanding($end, $groupBy ?? 'STUDENT', $inScope),
            'aging' => $this->aging($end, $inScope),
            'revenue-by-fee-type' => $this->revenue($start, $end, $inScope),
            'discounts' => $this->discounts($inScope),
            'cashier-reconciliation' => $this->reconciliation($start, $end, $inScope),
            'expenses' => $this->expenseReport($start, $end, $inScope),
            'payroll' => $this->payroll($start, $end, $inScope),
            default => throw new DomainProblem('unknown-report', "Unknown report {$report}"),
        };
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return Report
     */
    private function collections(CarbonImmutable $from, CarbonImmutable $to, string $groupBy, Closure $inScope): array
    {
        [$a, $b] = [Instant::toDb($this->calendar->dayStart($from)), Instant::toDb($this->calendar->dayStart($to->addDay()))];
        $list = array_values(array_filter(
            Payment::query()->where('posted_at', '>=', $a)->where('posted_at', '<', $b)->whereIn('status', PaymentService::SETTLED)->oldest('posted_at')->orderBy('id')->get()->all(),
            static fn (Payment $p): bool => $inScope($p->branch_id),
        ));
        $listIds = array_map(static fn (Payment $p): string => $p->id, $list);
        $refunds = PaymentReversal::query()->where('status', 'POSTED')->where('decided_at', '>=', $a)->where('decided_at', '<', $b)->oldest('decided_at')->get()->all();
        $byPayment = $refunds === [] ? collect() : Payment::query()->whereIn('id', array_unique(array_map(static fn (PaymentReversal $r): string => $r->payment_id, $refunds)))->get()->keyBy('id');
        $refunds = array_filter($refunds, static function (PaymentReversal $r) use ($listIds, $byPayment, $inScope): bool {
            $p = $byPayment->get($r->payment_id);

            return in_array($r->payment_id, $listIds, true) || ($p instanceof Payment && $inScope($p->branch_id));
        });
        $keyOf = fn (Payment $p, CarbonImmutable $at): string => match ($groupBy) {
            'CASHIER' => $p->cashier_id ?? 'ONLINE',
            'BRANCH' => $p->branch_id,
            'STUDENT' => $p->student_id,
            default => $this->calendar->localDate($at)->toDateString(),
        };
        /** @var array<string, array{count: int, gross: int, refunded: int, methods: array<string, int>}> $acc */
        $acc = [];
        $blank = ['count' => 0, 'gross' => 0, 'refunded' => 0, 'methods' => []];
        foreach ($list as $p) {
            $k = $keyOf($p, $p->posted_at ?? $p->collected_at);
            $acc[$k] ??= $blank;
            $acc[$k]['count']++;
            $acc[$k]['gross'] += $p->amount_minor;
            $acc[$k]['methods'][$p->method] = ($acc[$k]['methods'][$p->method] ?? 0) + $p->amount_minor;
        }
        $sales = TenantDB::table('finance_counter_sale')->whereNull('voided_at')->where('at', '>=', $a)->where('at', '<', $b)->orderBy('at')->get();
        foreach ($sales as $c) {
            if (! $inScope((string) $c->branch_id)) {
                continue;
            }
            $k = match ($groupBy) {
                'CASHIER' => (string) $c->cashier_id,
                'BRANCH' => (string) $c->branch_id,
                'STUDENT' => $c->student_id === null ? 'COUNTER' : (string) $c->student_id,
                default => $this->calendar->localDate(CarbonImmutable::parse((string) $c->at, 'UTC'))->toDateString(),
            };
            $acc[$k] ??= $blank;
            $acc[$k]['count']++;
            $acc[$k]['gross'] += (int) $c->amount_minor;
            $acc[$k]['methods'][(string) $c->method] = ($acc[$k]['methods'][(string) $c->method] ?? 0) + (int) $c->amount_minor;
        }
        foreach ($refunds as $r) {
            $p = $byPayment->get($r->payment_id);
            if ($p instanceof Payment) {
                $k = $keyOf($p, $r->decided_at ?? $r->created_at->toImmutable());
                $acc[$k] ??= $blank;
                $acc[$k]['refunded'] += $r->amount_minor;
            }
        }
        ksort($acc, SORT_STRING);
        $labels = $this->labelsFor($groupBy, array_keys($acc));
        $rows = [];
        foreach ($acc as $k => $x) {
            $row = ['key' => $labels[$k] ?? $k, 'count' => $x['count'], 'gross' => $x['gross'], 'refunded' => $x['refunded'], 'net' => $x['gross'] - $x['refunded']];
            foreach (self::METHODS as $m) {
                $row[$m] = $x['methods'][$m] ?? 0;
            }
            $rows[] = $row;
        }
        $columns = [
            self::col('key', 'البند', 'Group'), self::col('count', 'عدد العمليات', 'Payments', 'NUMBER'), self::col('gross', 'إجمالي التحصيل', 'Collected', 'MONEY'),
            self::col('refunded', 'المسترد', 'Refunded', 'MONEY'), self::col('net', 'الصافي', 'Net', 'MONEY'),
            ...array_map(static fn (string $m): array => self::col($m, self::methodAr($m), ucfirst(strtolower($m)), 'MONEY'), self::METHODS),
        ];

        return $this->report($columns, $rows, ['count', 'gross', 'refunded', 'net', ...self::METHODS]);
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return Report
     */
    private function outstanding(CarbonImmutable $asOf, string $groupBy, Closure $inScope): array
    {
        $open = $this->openInvoices($asOf, $inScope);
        $classes = $groupBy === 'CLASS' || $groupBy === 'GRADE' ? $this->people->currentClasses(array_values(array_unique(array_map(static fn (Invoice $i): string => $i->student_id, $open)))) : [];
        $classInfo = $classes === [] ? [] : $this->academic->classes(array_values(array_unique(array_values($classes))));
        $grouped = [];
        foreach ($open as $i) {
            $k = match ($groupBy) {
                'CLASS' => $classes[$i->student_id] ?? '-',
                'GRADE' => isset($classes[$i->student_id]) ? ($classInfo[$classes[$i->student_id]]->gradeNodeId ?? '-') : '-',
                'BRANCH' => $i->branch_id,
                default => $i->student_id,
            };
            $grouped[$k][] = $i;
        }
        $labels = $this->labelsFor($groupBy, array_map(strval(...), array_keys($grouped)));
        $rows = [];
        foreach ($grouped as $k => $l) {
            $k = (string) $k;
            $rows[] = [
                'key' => $labels[$k] ?? $k, 'invoices' => count($l), 'balance' => array_sum(array_map(Billing::balance(...), $l)),
                'overdue' => array_sum(array_map(Billing::balance(...), array_filter($l, static fn (Invoice $i): bool => $i->due_on->lt($asOf)))),
                'oldestDue' => min(array_map(static fn (Invoice $i): string => $i->due_on->toDateString(), $l)),
            ];
        }
        usort($rows, static fn (array $x, array $y): int => $y['balance'] <=> $x['balance']);
        $columns = [
            self::col('key', 'البند', 'Group'), self::col('invoices', 'عدد الفواتير', 'Invoices', 'NUMBER'), self::col('balance', 'المتبقي', 'Outstanding', 'MONEY'),
            self::col('overdue', 'المتأخر', 'Overdue', 'MONEY'), self::col('oldestDue', 'أقدم استحقاق', 'Oldest due', 'DATE'),
        ];

        return $this->report($columns, $rows, ['invoices', 'balance', 'overdue']);
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return Report
     */
    private function aging(CarbonImmutable $asOf, Closure $inScope): array
    {
        $buckets = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];
        $byStudent = [];
        foreach ($this->openInvoices($asOf, $inScope) as $i) {
            $byStudent[$i->student_id][] = $i;
        }
        $labels = $this->labelsFor('STUDENT', array_map(strval(...), array_keys($byStudent)));
        $rows = [];
        foreach ($byStudent as $s => $l) {
            $row = array_fill_keys($buckets, 0);
            foreach ($l as $i) {
                $days = (int) $i->due_on->diffInDays($asOf, false);
                $b = match (true) {
                    $days <= 0 => 'current',
                    $days <= 30 => 'd1_30',
                    $days <= 60 => 'd31_60',
                    $days <= 90 => 'd61_90',
                    default => 'd90_plus',
                };
                $row[$b] += Billing::balance($i);
            }
            $row['key'] = $labels[(string) $s] ?? (string) $s;
            $row['total'] = array_sum(array_map(Billing::balance(...), $l));
            $rows[] = $row;
        }
        usort($rows, static fn (array $x, array $y): int => $y['total'] <=> $x['total']);
        $columns = [
            self::col('key', 'الطالب', 'Student'), self::col('current', 'غير مستحق', 'Not due', 'MONEY'), self::col('d1_30', '1–30 يوم', '1–30 days', 'MONEY'),
            self::col('d31_60', '31–60 يوم', '31–60 days', 'MONEY'), self::col('d61_90', '61–90 يوم', '61–90 days', 'MONEY'),
            self::col('d90_plus', 'أكثر من 90 يوم', '90+ days', 'MONEY'), self::col('total', 'الإجمالي', 'Total', 'MONEY'),
        ];

        return $this->report($columns, $rows, [...$buckets, 'total']);
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return Report
     */
    private function revenue(CarbonImmutable $from, CarbonImmutable $to, Closure $inScope): array
    {
        $ids = Invoice::query()->whereDate('issued_on', '>=', $from->toDateString())->whereDate('issued_on', '<=', $to->toDateString())->get()
            ->filter(static fn (Invoice $i): bool => $inScope($i->branch_id))->pluck('id')->all();
        $lines = $ids === [] ? [] : InvoiceLine::query()->whereIn('invoice_id', $ids)->oldest()->orderBy('id')->get()->all();
        $kinds = $lines === [] ? [] : FeeItem::query()->whereIn('id', array_unique(array_map(static fn (InvoiceLine $l): string => $l->fee_item_id, $lines)))->pluck('kind', 'id')->all();
        $byKind = [];
        foreach ($lines as $l) {
            $byKind[$kinds[$l->fee_item_id] ?? 'OTHER'][] = $l;
        }
        $rows = [];
        foreach ($byKind as $kind => $l) {
            $billed = array_sum(array_map(static fn (InvoiceLine $x): int => $x->amount_minor, $l));
            $discounts = array_sum(array_map(static fn (InvoiceLine $x): int => $x->discount_minor, $l));
            $rows[] = ['key' => FeeKinds::ARABIC[$kind] ?? $kind, 'kind' => $kind, 'billed' => $billed, 'discounts' => $discounts, 'net' => $billed - $discounts];
        }
        usort($rows, static fn (array $x, array $y): int => $y['billed'] <=> $x['billed']);
        $columns = [
            self::col('key', 'نوع الرسوم', 'Fee type'), self::col('billed', 'المطالب به', 'Billed', 'MONEY'), self::col('discounts', 'الخصومات', 'Discounts', 'MONEY'),
            self::col('net', 'الصافي', 'Net', 'MONEY'),
        ];

        return $this->report($columns, $rows, ['billed', 'discounts', 'net']);
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return Report
     */
    private function discounts(Closure $inScope): array
    {
        $all = DiscountGrant::query()->latest()->orderByDesc('id')->get()->all();
        $branches = $this->people->studentBranches(array_values(array_unique(array_map(static fn (DiscountGrant $g): string => $g->student_id, $all))));
        $list = array_filter($all, static fn (DiscountGrant $g): bool => isset($branches[$g->student_id]) && $inScope($branches[$g->student_id]));
        $rules = $list === [] ? collect() : DiscountRule::query()->whereIn('id', array_unique(array_map(static fn (DiscountGrant $g): string => $g->rule_id, $list)))->get()->keyBy('id');
        $byRule = [];
        foreach ($list as $g) {
            $byRule[$g->rule_id][] = $g;
        }
        $rows = [];
        foreach ($byRule as $ruleId => $l) {
            $rule = $rules->get($ruleId);
            $count = static fn (string $s): int => count(array_filter($l, static fn (DiscountGrant $g): bool => $g->status === $s));
            $rows[] = [
                'key' => $rule instanceof DiscountRule ? (string) ($rule->name['ar'] ?? $ruleId) : (string) $ruleId, 'kind' => $rule?->kind,
                'approved' => $count('APPROVED'), 'pending' => $count('PENDING'), 'rejected' => $count('REJECTED'),
                'granted' => array_sum(array_map(static fn (DiscountGrant $g): int => $g->status === 'APPROVED' ? $g->amount_minor : 0, $l)),
                'applied' => array_sum(array_map(static fn (DiscountGrant $g): int => $g->applied_minor, $l)),
            ];
        }
        $columns = [
            self::col('key', 'الخصم', 'Discount'), self::col('approved', 'معتمد', 'Approved', 'NUMBER'), self::col('pending', 'قيد المراجعة', 'Pending', 'NUMBER'),
            self::col('rejected', 'مرفوض', 'Rejected', 'NUMBER'), self::col('granted', 'قيمة المعتمد', 'Granted', 'MONEY'), self::col('applied', 'المطبّق', 'Applied', 'MONEY'),
        ];

        return $this->report($columns, $rows, ['approved', 'pending', 'rejected', 'granted', 'applied']);
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return Report
     */
    private function reconciliation(CarbonImmutable $from, CarbonImmutable $to, Closure $inScope): array
    {
        $list = CashierShift::query()->where('opened_at', '>=', Instant::toDb($this->calendar->dayStart($from)))
            ->where('opened_at', '<', Instant::toDb($this->calendar->dayStart($to->addDay())))->oldest('opened_at')->get()->filter(static fn (CashierShift $s): bool => $inScope($s->branch_id));
        $rows = [];
        foreach ($list as $s) {
            $d = $this->payments->shiftDto($s);
            /** @var array<string, array{amountMinor: int}> $totals */
            $totals = (array) $d['totalsByMethod'];
            $rows[] = [
                'key' => $this->calendar->localDate($s->opened_at)->toDateString(), 'cashier' => $s->cashier_id, 'status' => $s->status, 'float' => $s->opening_float_minor,
                'expected' => $d['expectedCash']['amountMinor'], 'counted' => $s->counted_minor, 'variance' => $s->variance_minor,
                'nonCash' => array_sum(array_map(static fn (array $m): int => $m['amountMinor'], array_diff_key($totals, ['CASH' => true]))),
            ];
        }
        $columns = [
            self::col('key', 'اليوم', 'Day', 'DATE'), self::col('cashier', 'الكاشير', 'Cashier'), self::col('status', 'الحالة', 'Status'),
            self::col('float', 'العهدة الافتتاحية', 'Opening float', 'MONEY'), self::col('expected', 'النقدية المتوقعة', 'Expected cash', 'MONEY'),
            self::col('counted', 'النقدية الفعلية', 'Counted', 'MONEY'), self::col('variance', 'الفرق', 'Variance', 'MONEY'),
            self::col('nonCash', 'غير نقدي', 'Non-cash', 'MONEY'),
        ];

        return $this->report($columns, $rows, ['float', 'expected', 'counted', 'variance', 'nonCash']);
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return Report
     */
    private function expenseReport(CarbonImmutable $from, CarbonImmutable $to, Closure $inScope): array
    {
        $list = Expense::query()->whereDate('spent_on', '>=', $from->toDateString())->whereDate('spent_on', '<=', $to->toDateString())->where('status', '<>', 'REJECTED')
            ->oldest('spent_on')->oldest()->get()->filter(static fn (Expense $e): bool => $inScope($e->branch_id))->all();
        $names = $list === [] ? [] : ExpenseCategory::query()->whereIn('id', array_unique(array_map(static fn (Expense $e): string => $e->category_id, $list)))->get()
            ->mapWithKeys(static fn (ExpenseCategory $c): array => [$c->id => (string) ($c->name['ar'] ?? '')])->all();
        $byCategory = [];
        foreach ($list as $e) {
            $byCategory[$e->category_id][] = $e;
        }
        $rows = [];
        foreach ($byCategory as $c => $l) {
            $rows[] = [
                'key' => $names[$c] ?? (string) $c, 'count' => count($l),
                'approved' => array_sum(array_map(static fn (Expense $e): int => $e->status !== 'PENDING' ? $e->amount_minor : 0, $l)),
                'pending' => array_sum(array_map(static fn (Expense $e): int => $e->status === 'PENDING' ? $e->amount_minor : 0, $l)),
            ];
        }
        $columns = [
            self::col('key', 'البند', 'Category'), self::col('count', 'العدد', 'Count', 'NUMBER'), self::col('approved', 'معتمد', 'Approved', 'MONEY'),
            self::col('pending', 'قيد الاعتماد', 'Pending', 'MONEY'),
        ];

        return $this->report($columns, $rows, ['count', 'approved', 'pending']);
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return Report
     */
    private function payroll(CarbonImmutable $from, CarbonImmutable $to, Closure $inScope): array
    {
        $periods = [];
        for ($m = $from->startOfMonth(); $m->lte($to->startOfMonth()); $m = $m->addMonth()) {
            $periods[] = $m->format('Y-m');
        }
        $list = PayrollRun::query()->whereIn('period', $periods)->orderByDesc('period')->oldest()->get()
            ->filter(static fn (PayrollRun $r): bool => $r->branch_id === null || $inScope($r->branch_id));
        $rows = [];
        foreach ($list as $r) {
            $d = $this->backOffice->runDto($r);
            /** @var list<array{base: array{amountMinor: int}, sessionsPay: array{amountMinor: int}, deductions: array{amountMinor: int}}> $lines */
            $lines = $d['lines'];
            $sum = static fn (string $k): int => array_sum(array_map(static fn (array $l): int => $l[$k]['amountMinor'], $lines));
            $rows[] = [
                'key' => $r->period, 'status' => $r->status, 'staff' => count($lines), 'base' => $sum('base'), 'sessionsPay' => $sum('sessionsPay'),
                'deductions' => $sum('deductions'), 'net' => $r->total_minor,
            ];
        }
        $columns = [
            self::col('key', 'الشهر', 'Period'), self::col('status', 'الحالة', 'Status'), self::col('staff', 'عدد الموظفين', 'Staff', 'NUMBER'),
            self::col('base', 'الأساسي', 'Base', 'MONEY'), self::col('sessionsPay', 'الحصص', 'Sessions', 'MONEY'),
            self::col('deductions', 'الخصومات', 'Deductions', 'MONEY'), self::col('net', 'الصافي', 'Net', 'MONEY'),
        ];

        return $this->report($columns, $rows, ['staff', 'base', 'sessionsPay', 'deductions', 'net']);
    }

    /**
     * @param  Closure(string): bool  $inScope
     * @return list<Invoice>
     */
    private function openInvoices(CarbonImmutable $asOf, Closure $inScope): array
    {
        return array_values(array_filter(
            Invoice::query()->whereDate('issued_on', '<=', $asOf->toDateString())->whereIn('status', Billing::UNPAID)->oldest('due_on')->oldest()->get()->all(),
            static fn (Invoice $i): bool => Billing::balance($i) > 0 && $inScope($i->branch_id),
        ));
    }

    /**
     * Readable names for grouping keys (student code and name, class or branch name).
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function labelsFor(string $groupBy, array $keys): array
    {
        $ids = array_values(array_filter($keys, Str::isUuid(...)));
        if ($ids === []) {
            return [];
        }

        return match ($groupBy) {
            'STUDENT' => array_column(array_map(static fn (StudentSummary $s): array => [$s->id, "{$s->studentCode} – ".($s->fullName['ar'] ?? '')], $this->people->studentSummaries($ids)), 1, 0),
            'CLASS' => array_map(static fn (ClassInfo $c): string => (string) ($c->name['ar'] ?? ''), $this->academic->classes($ids)),
            'GRADE' => array_filter(array_combine($ids, array_map(fn (string $id): ?string => ($g = $this->academic->gradeNode($id)) === null ? null : (string) ($g->name['ar'] ?? ''), $ids)), is_string(...)),
            'BRANCH' => array_column(array_map(static fn (BranchInfo $b): array => [$b->id, (string) ($b->name['ar'] ?? '')], array_filter($this->tenancy->branches(), static fn (BranchInfo $b): bool => in_array($b->id, $ids, true))), 1, 0),
            'CASHIER' => array_map(static fn (UserContact $c): string => $c->displayName, $this->identity->contacts($ids)),
            default => [],
        };
    }

    /**
     * @param  list<Column>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $sumKeys
     * @return Report
     */
    private function report(array $columns, array $rows, array $sumKeys): array
    {
        $totals = [];
        foreach ($sumKeys as $k) {
            $totals[$k] = array_sum(array_map(static fn (array $r): int => is_int($r[$k] ?? null) ? $r[$k] : 0, $rows));
        }
        $totals['key'] = 'الإجمالي';

        return ['columns' => $columns, 'rows' => $rows, 'totals' => $totals, 'currency' => $this->calendar->currency()];
    }

    /** @return Column */
    private static function col(string $key, string $ar, string $en, string $type = 'STRING'): array
    {
        return ['key' => $key, 'label' => ['ar' => $ar, 'en' => $en], 'type' => $type];
    }

    public static function methodAr(string $m): string
    {
        return match ($m) {
            'CASH' => 'نقدي', 'TRANSFER' => 'تحويل', 'CARD' => 'بطاقة', 'WALLET' => 'محفظة', 'ONLINE' => 'إلكتروني', 'CHEQUE' => 'شيك', 'KIOSK' => 'فوري',
            default => $m,
        };
    }
}
