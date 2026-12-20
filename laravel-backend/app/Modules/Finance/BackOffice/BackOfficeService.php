<?php

declare(strict_types=1);

namespace App\Modules\Finance\BackOffice;

use App\Modules\Attendance\AttendanceApi;
use App\Modules\Finance\Api\StaffLeave;
use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Models\ExchangeRate;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\ExpenseCategory;
use App\Modules\Finance\Models\PayrollLine;
use App\Modules\Finance\Models\PayrollRun;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Money\CurrencyCode;
use App\Platform\Money\Money;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Expenses (R22.1), payroll (R22.2) and exchange rates (R22.4) (Kotlin `BackOfficeService`). */
final readonly class BackOfficeService
{
    /** @param iterable<StaffLeave> $leave */
    public function __construct(
        private PeopleApi $people,
        private AttendanceApi $attendance,
        private FinanceAccess $access,
        private FinanceCalendar $calendar,
        private AuditTrail $audit,
        private TenantContext $context,
        private iterable $leave = [],
    ) {}

    // ---- exchange rates ----

    /** @return list<array{base: string, quote: string, rate: string, validFrom: string}> */
    public function listRates(): array
    {
        return array_values(ExchangeRate::query()->orderByDesc('valid_from')->orderBy('id')->get()->map(static fn (ExchangeRate $r): array => [
            'base' => $r->base, 'quote' => $r->quote, 'rate' => $r->rate, 'validFrom' => $r->valid_from->toDateString(),
        ])->all());
    }

    public function createRate(string $base, string $quote, string $rate, CarbonImmutable $validFrom): void
    {
        $base = self::code(strtoupper($base));
        $quote = self::code(strtoupper($quote));
        if ($base === $quote) {
            throw new DomainProblem('same-currency', 'Base and quote must differ');
        }
        try {
            $value = BigDecimal::of($rate);
        } catch (MathException) {
            throw new DomainProblem('invalid-rate', 'Rate must be a decimal string');
        }
        if (! $value->isPositive() || $value->getScale() > 8) {
            throw new DomainProblem('invalid-rate', 'Rate must be positive with at most 8 decimals');
        }
        if (ExchangeRate::query()->where('base', $base)->where('quote', $quote)->whereDate('valid_from', $validFrom->toDateString())->exists()) {
            throw new ConflictProblem('rate-exists', "A rate for {$base}/{$quote} from {$validFrom->toDateString()} exists");
        }
        $r = ExchangeRate::query()->create(['base' => $base, 'quote' => $quote, 'rate' => (string) $value->toScale(8), 'valid_from' => $validFrom->toDateString()]);
        $this->audit->record('finance.exchange-rate.create', 'ExchangeRate', $r->id, after: ['pair' => "{$base}/{$quote}", 'rate' => (string) $value]);
    }

    /** Converts with the rate in force on `$on` (latest validFrom ≤ on), half-even to the quote currency's minor unit. */
    public function convert(Money $amount, string $quote, CarbonImmutable $on): Money
    {
        if ($amount->currency->code === $quote) {
            return $amount;
        }
        $r = ExchangeRate::query()->where('base', $amount->currency->code)->where('quote', $quote)->whereDate('valid_from', '<=', $on->toDateString())
            ->orderByDesc('valid_from')->first() ?? throw new DomainProblem('rate-missing', "No {$amount->currency->code}/{$quote} rate on {$on->toDateString()}");
        $target = new CurrencyCode($quote);
        $decimal = BigDecimal::ofUnscaledValue($amount->amountMinor, $amount->currency->minorDigits())->multipliedBy($r->rate)->toScale($target->minorDigits(), RoundingMode::HalfEven);

        return Money::of($decimal, $target);
    }

    // ---- expenses ----

    /** @return list<array<string, mixed>> */
    public function listCategories(): array
    {
        return array_values(ExpenseCategory::query()->oldest()->orderBy('id')->get()->map(static fn (ExpenseCategory $c): array => [
            'id' => $c->id, 'name' => Binding::show($c->name),
        ])->all());
    }

    /**
     * @param  array{ar: string, en: string|null}  $name
     * @return array<string, mixed>
     */
    public function createCategory(array $name): array
    {
        $c = ExpenseCategory::query()->create(['name' => Binding::store($name)]);

        return ['id' => $c->id, 'name' => Binding::show($c->name)];
    }

    /** @return list<array<string, mixed>> */
    public function listExpenses(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $today = $this->calendar->today();
        $allowed = $this->access->branches();
        $list = Expense::query()->whereDate('spent_on', '>=', ($from ?? $today->startOfMonth())->toDateString())->whereDate('spent_on', '<=', ($to ?? $today)->toDateString())
            ->oldest('spent_on')->oldest()->get()->all();

        return array_values(array_map(self::expenseDto(...), array_filter($list, static fn (Expense $e): bool => $allowed === null || in_array($e->branch_id, $allowed, true))));
    }

    /**
     * @param  array{amountMinor: int, currency: string}  $amount
     * @return array<string, mixed>
     */
    public function createExpense(string $branchId, string $categoryId, array $amount, CarbonImmutable $spentOn, ?string $description, ?string $attachmentFileId): array
    {
        $this->access->requireBranch($branchId);
        if (! ExpenseCategory::query()->whereKey($categoryId)->exists()) {
            throw new NotFoundProblem('ExpenseCategory', $categoryId);
        }
        if ($amount['amountMinor'] <= 0) {
            throw new DomainProblem('invalid-amount', 'The amount must be positive');
        }
        $currency = Billing::currency($amount['currency'])->code;
        if ($spentOn->gt($this->calendar->today())) {
            throw new DomainProblem('spent-in-future', 'spentOn is in the future');
        }
        $e = Expense::query()->create([
            'branch_id' => $branchId, 'category_id' => $categoryId, 'amount_minor' => $amount['amountMinor'], 'currency' => $currency, 'spent_on' => $spentOn->toDateString(),
            'description' => $description === null ? null : trim($description), 'attachment_file_id' => $attachmentFileId, 'status' => 'PENDING',
            'submitted_by' => $this->context->require()->userId,
        ]);
        $this->audit->record('finance.expense.create', 'Expense', $e->id, after: ['amount' => $e->amount_minor, 'status' => $e->status]);

        return self::expenseDto($e);
    }

    /**
     * Approval by someone other than the submitter.
     *
     * @return array<string, mixed>
     */
    public function reviewExpense(string $id, string $decision, ?string $comment): array
    {
        return TenantDB::transaction(function () use ($id, $decision, $comment): array {
            $e = Expense::query()->lockForUpdate()->find($id) ?? throw new NotFoundProblem('Expense', $id);
            $this->access->requireBranch($e->branch_id);
            if ($e->status !== 'PENDING') {
                throw new ConflictProblem('already-reviewed', "The expense was already {$e->status}");
            }
            $user = $this->context->require()->requireUser();
            if ($e->submitted_by === $user) {
                throw new DomainProblem('self-approval', 'The submitter cannot approve their own expense');
            }
            $e->status = match ($decision) {
                'APPROVE' => 'APPROVED',
                'REJECT', 'RETURN' => 'REJECTED',
                default => throw new DomainProblem('invalid-decision', "Unknown decision {$decision}"),
            };
            $e->approved_by = $user;
            $e->decided_at = $this->calendar->now();
            $e->save();
            $this->audit->record('finance.expense.review', 'Expense', $e->id, after: ['status' => $e->status, 'comment' => $comment]);

            return self::expenseDto($e);
        });
    }

    // ---- payroll ----

    /** @return list<array<string, mixed>> */
    public function listRuns(): array
    {
        $branches = $this->access->branches();

        return array_values(array_map($this->runDto(...), array_filter(
            PayrollRun::query()->orderByDesc('period')->oldest()->get()->all(),
            static fn (PayrollRun $r): bool => $r->branch_id === null || $branches === null || in_array($r->branch_id, $branches, true),
        )));
    }

    /**
     * Drafts a month's payroll from contracts in force at the month's end: monthly base, sessions taken × per-session rate,
     * and a deduction of base/30 per recorded absence day (ON_LEAVE is paid). With the HR add-on, approved unpaid leave is
     * deducted the same way and an absence inside approved paid leave is not. Amounts round half-even per line.
     *
     * @return array<string, mixed>
     */
    public function prepare(string $period, ?string $branchId): array
    {
        $from = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', "{$period}-01", 'UTC') : null;
        if (! $from instanceof CarbonImmutable) {
            throw new DomainProblem('invalid-period', 'Period must be YYYY-MM');
        }
        if ($branchId !== null) {
            $this->access->requireBranch($branchId);
        }

        return TenantDB::transaction(function () use ($period, $branchId, $from): array {
            $existing = PayrollRun::query()->where('period', $period)->where('branch_id', $branchId)->first();
            if ($existing !== null) {
                throw new ConflictProblem('payroll-exists', "A payroll run for {$period} exists", ['runId' => $existing->id]);
            }
            $to = $from->endOfMonth()->startOfDay();
            $terms = $this->people->payTerms($to, $branchId);
            $currency = $this->calendar->currency();
            $sessions = $this->attendance->sessionsTaught($from, $to);
            $recorded = $this->attendance->staffAbsences($from, $to);
            $approved = [];
            foreach ($this->leave as $leave) {
                foreach ($leave->approved($from, $to) as $l) {
                    $approved[$l->staffId][] = $l;
                }
                break;
            }
            $absences = [];
            foreach (array_unique([...array_keys($recorded), ...array_keys($approved)]) as $id) {
                $paid = [];
                $unpaid = [];
                foreach ($approved[$id] ?? [] as $l) {
                    if ($l->paid) {
                        array_push($paid, ...$l->days);
                    } else {
                        array_push($unpaid, ...$l->days);
                    }
                }
                $absences[$id] = count(array_unique([...array_diff($recorded[$id] ?? [], $paid), ...$unpaid]));
            }
            $run = PayrollRun::query()->create([
                'branch_id' => $branchId, 'period' => $period, 'currency' => $currency, 'prepared_by' => $this->context->require()->userId, 'status' => 'DRAFT', 'total_minor' => 0,
            ]);
            $total = 0;
            $count = 0;
            foreach ($terms as $t) {
                if ($t->currency !== $currency) {
                    continue;
                }
                $base = $t->payBasis === 'PER_SESSION' ? 0 : ($t->monthlyMinor ?? 0);
                $n = $t->payBasis === 'MONTHLY' ? 0 : ($sessions[$t->staffId] ?? 0);
                $sessionsPay = $n * ($t->perSessionMinor ?? 0);
                $absent = $absences[$t->staffId] ?? 0;
                $deductions = min($base, BigDecimal::of($base)->multipliedBy($absent)->dividedBy(30, 0, RoundingMode::HalfEven)->toInt());
                $net = $base + $sessionsPay - $deductions;
                PayrollLine::query()->create([
                    'run_id' => $run->id, 'staff_id' => $t->staffId, 'base_minor' => $base, 'sessions' => $n, 'sessions_minor' => $sessionsPay, 'tutoring_minor' => 0,
                    'deductions_minor' => $deductions, 'net_minor' => $net, 'absent_days' => $absent,
                ]);
                $total += $net;
                $count++;
            }
            $run->total_minor = $total;
            $run->save();
            $this->audit->record('finance.payroll.prepare', 'PayrollRun', $run->id, after: ['period' => $period, 'total' => $total, 'lines' => $count]);

            return $this->runDto($run);
        });
    }

    /**
     * APPROVE (by someone other than the preparer), POST (approved → posted, final), RETURN (approved → draft).
     *
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $comment): array
    {
        return TenantDB::transaction(function () use ($id, $action, $comment): array {
            $run = PayrollRun::query()->lockForUpdate()->find($id) ?? throw new NotFoundProblem('PayrollRun', $id);
            if ($run->branch_id !== null) {
                $this->access->requireBranch($run->branch_id);
            }
            $user = $this->context->require()->requireUser();
            switch ($action) {
                case 'APPROVE':
                    if ($run->status !== 'DRAFT') {
                        throw new ConflictProblem('invalid-transition', 'Only a draft can be approved');
                    }
                    if ($run->prepared_by === $user) {
                        throw new DomainProblem('self-approval', 'The preparer cannot approve the payroll');
                    }
                    $run->status = 'APPROVED';
                    $run->approved_by = $user;
                    break;
                case 'POST':
                    if ($run->status !== 'APPROVED') {
                        throw new ConflictProblem('invalid-transition', 'Only an approved payroll can be posted');
                    }
                    $run->status = 'POSTED';
                    $run->posted_at = $this->calendar->now();
                    break;
                case 'RETURN':
                    if ($run->status !== 'APPROVED') {
                        throw new ConflictProblem('invalid-transition', 'Only an approved payroll can be returned');
                    }
                    $run->status = 'DRAFT';
                    $run->approved_by = null;
                    break;
                default:
                    throw new DomainProblem('invalid-action', "Unknown action {$action}");
            }
            $run->save();
            $this->audit->record('finance.payroll.'.strtolower($action), 'PayrollRun', $run->id, after: ['status' => $run->status, 'comment' => $comment]);

            return $this->runDto($run);
        });
    }

    /** @return array<string, mixed> */
    public function runDto(PayrollRun $r): array
    {
        $m = static fn (int $v): array => Billing::money($v, $r->currency);

        return [
            'id' => $r->id, 'period' => $r->period, 'status' => $r->status, 'total' => $m($r->total_minor),
            'lines' => array_values(PayrollLine::query()->where('run_id', $r->id)->oldest()->orderBy('id')->get()->map(static fn (PayrollLine $l): array => [
                'staffId' => $l->staff_id, 'base' => $m($l->base_minor), 'sessions' => $l->sessions, 'sessionsPay' => $m($l->sessions_minor),
                'tutoringShare' => $m($l->tutoring_minor), 'deductions' => $m($l->deductions_minor), 'net' => $m($l->net_minor),
            ])->all()),
            'branchId' => $r->branch_id,
        ];
    }

    /** @return array<string, mixed> */
    private static function expenseDto(Expense $e): array
    {
        return [
            'id' => $e->id, 'branchId' => $e->branch_id, 'categoryId' => $e->category_id, 'amount' => Billing::money($e->amount_minor, $e->currency),
            'spentOn' => $e->spent_on->toDateString(), 'description' => $e->description, 'attachmentFileId' => $e->attachment_file_id, 'status' => $e->status,
        ];
    }

    private static function code(string $code): string
    {
        try {
            return (new CurrencyCode($code))->code;
        } catch (InvalidArgumentException) {
            throw new DomainProblem('invalid-currency', "Unknown currency {$code}");
        }
    }
}
