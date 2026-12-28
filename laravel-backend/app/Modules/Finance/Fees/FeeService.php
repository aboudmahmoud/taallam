<?php

declare(strict_types=1);

namespace App\Modules\Finance\Fees;

use App\Modules\Academic\AcademicApi;
use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Models\DiscountGrant;
use App\Modules\Finance\Models\DiscountRule;
use App\Modules\Finance\Models\FeeAssignment;
use App\Modules\Finance\Models\FeeItem;
use App\Modules\Finance\Models\FeeStructure;
use App\Modules\Finance\Models\FeeStructureLine;
use App\Modules\Finance\Models\Installment;
use App\Modules\Finance\Models\InstallmentPlan;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Money\CurrencyCode;
use App\Platform\Money\Money;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Fee catalogue, structures, assignment and discounts (Kotlin `FeeService`, M19, R19.1–R19.3).
 *
 * @phpstan-type Text array{ar: string, en: string|null}
 * @phpstan-type MoneyInput array{amountMinor: int, currency: string}
 * @phpstan-type PlanInput array{name: Text, isDefault: bool|null, installments: list<array{dueOn: CarbonImmutable, sharePct: BigDecimal}>}
 * @phpstan-type StructureInput array{academicYearId: string, gradeNodeId: string, name: Text, currency: string, status: string|null, lines: list<array{feeItemId: string, amount: MoneyInput}>, installmentPlans: list<PlanInput>}
 */
final readonly class FeeService
{
    public const array KINDS = ['TUITION', 'REGISTRATION', 'BOOKS', 'UNIFORM', 'BUS', 'ACTIVITY', 'LATE_FEE', 'APPEAL', 'TUTORING', 'EVENT', 'OTHER'];

    public const array STRUCTURE_STATUSES = ['DRAFT', 'ACTIVE', 'ARCHIVED'];

    public const array DISCOUNT_KINDS = ['SIBLING', 'STAFF_CHILD', 'MERIT', 'EARLY_PAYMENT', 'MANUAL'];

    public const array VALUE_TYPES = ['PERCENT', 'FIXED'];

    public const array GRANT_STATUSES = ['PENDING', 'APPROVED', 'REJECTED'];

    public const array OPEN_GRANT = ['PENDING', 'APPROVED'];

    public function __construct(
        private Billing $billing,
        private AcademicApi $academic,
        private PeopleApi $people,
        private FinanceAccess $access,
        private FinanceCalendar $calendar,
        private JobService $jobs,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    // ---- fee items ----

    /** @return list<array<string, mixed>> */
    public function listItems(): array
    {
        return array_map(self::itemDto(...), array_values(FeeItem::query()->orderBy('code')->get()->all()));
    }

    /**
     * @param  Text  $name
     * @return array<string, mixed>
     */
    public function createItem(string $code, array $name, string $kind, ?bool $optional, ?bool $taxable): array
    {
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > 32) {
            throw new DomainProblem('invalid-code', 'Code must be 1–32 characters');
        }
        if (FeeItem::query()->where('code', $code)->exists()) {
            throw new ConflictProblem('duplicate-code', "Fee item {$code} already exists", ['code' => $code]);
        }
        $item = FeeItem::query()->create(['code' => $code, 'name' => Binding::store($name), 'kind' => $kind, 'optional' => $optional ?? false, 'taxable' => $taxable ?? false]);
        $this->audit->record('finance.fee-item.create', 'FeeItem', $item->id, after: ['code' => $code, 'kind' => $kind]);

        return self::itemDto($item);
    }

    // ---- structures ----

    /** @return list<array<string, mixed>> */
    public function listStructures(?string $yearId): array
    {
        $q = FeeStructure::query()->oldest()->orderBy('id');
        if ($yearId !== null) {
            $q->where('academic_year_id', $yearId);
        }
        $branches = $this->access->branches();

        return $this->dtos(array_values(array_filter($q->get()->all(), static fn (FeeStructure $s): bool => $branches === null || in_array($s->branch_id, $branches, true))));
    }

    /**
     * @param  StructureInput  $b
     * @return array<string, mixed>
     */
    public function createStructure(array $b): array
    {
        $year = $this->academic->year($b['academicYearId']) ?? throw new NotFoundProblem('AcademicYear', $b['academicYearId']);
        $this->access->requireBranch($year->branchId);
        $grade = $this->academic->gradeNode($b['gradeNodeId']);
        if ($grade === null || $grade->branchId !== $year->branchId) {
            throw new NotFoundProblem('GradeNode', $b['gradeNodeId']);
        }
        $currency = Billing::currency($b['currency'])->code;
        if ($b['lines'] === []) {
            throw new DomainProblem('structure-empty', 'A fee structure needs at least one line');
        }
        $itemIds = array_column($b['lines'], 'feeItemId');
        if (count(array_unique($itemIds)) !== count($itemIds)) {
            throw new DomainProblem('duplicate-fee-item', 'Each fee item may appear once');
        }
        if (array_any($b['lines'], static fn (array $l): bool => $l['amount']['currency'] !== $currency || $l['amount']['amountMinor'] < 0)) {
            throw new DomainProblem('invalid-amount', "Line amounts must be non-negative in {$currency}");
        }
        $known = FeeItem::query()->whereIn('id', $itemIds)->pluck('id')->all();
        foreach ($itemIds as $id) {
            if (! in_array($id, $known, true)) {
                throw new NotFoundProblem('FeeItem', $id);
            }
        }
        if ($b['installmentPlans'] === []) {
            throw new DomainProblem('plan-required', 'At least one installment plan is required');
        }
        foreach ($b['installmentPlans'] as $i => $p) {
            $n = $i + 1;
            if ($p['installments'] === []) {
                throw new DomainProblem('plan-empty', "Plan {$n} has no installments");
            }
            $sum = BigDecimal::zero();
            foreach ($p['installments'] as $x) {
                $sum = $sum->plus($x['sharePct']);
            }
            if (! $sum->isEqualTo(100)) {
                $total = self::plain($sum);
                throw new DomainProblem('shares-must-total-100', "Installment shares of plan {$n} total {$total}, not 100", ['plan' => $i, 'total' => (float) $total]);
            }
            if (array_any($p['installments'], static fn (array $x): bool => ! $x['sharePct']->isPositive())) {
                throw new DomainProblem('invalid-share', 'Shares must be positive');
            }
            for ($k = 1; $k < count($p['installments']); $k++) {
                if (! $p['installments'][$k]['dueOn']->gt($p['installments'][$k - 1]['dueOn'])) {
                    throw new DomainProblem('due-dates-order', 'Installment due dates must increase');
                }
            }
        }
        $defaults = count(array_filter($b['installmentPlans'], static fn (array $p): bool => $p['isDefault'] === true));
        if ($defaults > 1) {
            throw new DomainProblem('multiple-default-plans', 'Only one plan may be the default');
        }
        $total = array_sum(array_map(static fn (array $l): int => $l['amount']['amountMinor'], $b['lines']));

        return TenantDB::transaction(function () use ($b, $year, $grade, $currency, $defaults, $total): array {
            $s = FeeStructure::query()->create([
                'branch_id' => $year->branchId, 'academic_year_id' => $year->id, 'grade_node_id' => $grade->id, 'name' => Binding::store($b['name']), 'currency' => $currency,
                'status' => $b['status'] ?? 'ACTIVE', 'total_minor' => $total,
            ]);
            foreach ($b['lines'] as $l) {
                FeeStructureLine::query()->create(['structure_id' => $s->id, 'fee_item_id' => $l['feeItemId'], 'amount_minor' => $l['amount']['amountMinor']]);
            }
            foreach ($b['installmentPlans'] as $i => $p) {
                $plan = InstallmentPlan::query()->create(['structure_id' => $s->id, 'name' => Binding::store($p['name']), 'is_default' => $p['isDefault'] ?? ($defaults === 0 && $i === 0)]);
                foreach ($p['installments'] as $n => $x) {
                    Installment::query()->create(['plan_id' => $plan->id, 'ordinal' => $n + 1, 'due_on' => $x['dueOn']->toDateString(), 'share_pct' => (string) $x['sharePct']]);
                }
            }
            $this->audit->record('finance.fee-structure.create', 'FeeStructure', $s->id, after: ['total' => $total, 'currency' => $currency]);

            return $this->dtos([$s])[0];
        });
    }

    /**
     * Assigns a structure to students and classes in a background job; per student, so one failure does not undo others.
     *
     * @param  list<string>|null  $studentIds
     * @param  list<string>|null  $classIds
     * @param  list<string>|null  $optionalFeeItemIds
     */
    public function assign(string $structureId, string $planId, ?array $studentIds, ?array $classIds, ?array $optionalFeeItemIds): JobView
    {
        $s = FeeStructure::query()->find($structureId) ?? throw new NotFoundProblem('FeeStructure', $structureId);
        $this->access->requireBranch($s->branch_id);
        if ($s->status !== 'ACTIVE') {
            throw new DomainProblem('structure-not-active', 'Only an active structure can be assigned');
        }
        $plan = InstallmentPlan::query()->whereKey($planId)->where('structure_id', $s->id)->first() ?? throw new NotFoundProblem('InstallmentPlan', $planId);
        $optional = array_values(array_unique($optionalFeeItemIds ?? []));
        if (($studentIds ?? []) === [] && ($classIds ?? []) === []) {
            throw new DomainProblem('no-targets', 'Give studentIds or classIds');
        }
        $today = $this->calendar->today();
        $classStudents = [];
        if (($classIds ?? []) !== []) {
            $classes = $this->academic->classes($classIds);
            foreach ($classIds as $id) {
                if (($classes[$id] ?? null)?->academicYearId !== $s->academic_year_id) {
                    throw new NotFoundProblem('ClassSection', $id);
                }
            }
            $classStudents = array_merge(...array_values($this->people->rosters($classIds, $today)));
        }
        $targets = array_values(array_unique([...($studentIds ?? []), ...$classStudents]));
        $branches = $this->people->studentBranches($targets);
        foreach ($targets as $id) {
            if (($branches[$id] ?? null) !== $s->branch_id) {
                throw new DomainProblem('student-not-in-branch', "Student {$id} is not in the structure's branch", ['studentId' => $id]);
            }
        }

        $job = $this->jobs->start('finance.assign-fees', new AssignFeesWork($s->id, $plan->id, $targets, $optional));

        return $this->jobs->get($job->id);
    }

    /**
     * Creates the assignment and one invoice per installment; returns the invoice count, or null when already assigned.
     *
     * @param  list<string>  $optionalItems
     */
    public function assignOne(string $structureId, string $planId, string $studentId, array $optionalItems): ?int
    {
        if (FeeAssignment::query()->where('student_id', $studentId)->where('structure_id', $structureId)->where('status', 'ACTIVE')->exists()) {
            return null;
        }
        $s = FeeStructure::query()->findOrFail($structureId);
        $structureLines = FeeStructureLine::query()->where('structure_id', $s->id)->oldest()->orderBy('id')->get()->all();
        $itemById = FeeItem::query()->whereIn('id', array_map(static fn (FeeStructureLine $l): string => $l->fee_item_id, $structureLines))->get()->keyBy('id');
        $lines = array_values(array_filter($structureLines, static function (FeeStructureLine $l) use ($itemById, $optionalItems): bool {
            $item = $itemById->get($l->fee_item_id);

            return $item instanceof FeeItem && (! $item->optional || in_array($item->id, $optionalItems, true)) && $l->amount_minor > 0;
        }));
        $parts = Installment::query()->where('plan_id', $planId)->orderBy('ordinal')->get()->all();
        $assignment = FeeAssignment::query()->create(['student_id' => $studentId, 'structure_id' => $s->id, 'plan_id' => $planId, 'optional_items' => $optionalItems, 'status' => 'ACTIVE']);
        $currency = new CurrencyCode($s->currency);
        $shares = array_values(array_map(static fn (Installment $p): string => $p->share_pct, $parts));
        $perLine = array_map(static fn (FeeStructureLine $l): array => (new Money($l->amount_minor, $currency))->allocate($shares), $lines);
        $created = 0;
        foreach ($parts as $idx => $inst) {
            $newLines = [];
            foreach ($lines as $k => $l) {
                $amount = $perLine[$k][$idx]->amountMinor;
                if ($amount !== 0) {
                    /** @var Text $name */
                    $name = $itemById->get($l->fee_item_id)?->name;
                    $newLines[] = ['feeItemId' => $l->fee_item_id, 'description' => $name, 'amountMinor' => $amount];
                }
            }
            if ($newLines === []) {
                continue;
            }
            $inv = $this->billing->createInvoice($studentId, $s->branch_id, $inst->due_on, $newLines, $s->currency, 'ASSIGNMENT', "assign:{$assignment->id}:{$inst->ordinal}");
            $inv->assignment_id = $assignment->id;
            $inv->installment_id = $inst->id;
            $inv->save();
            $created++;
        }
        $this->autoGrants($studentId);
        $this->billing->applyApprovedGrants($studentId);

        return $created;
    }

    /** Requests sibling and staff-child discounts the student qualifies for (R19.3); auto-approved rules apply at once. */
    private function autoGrants(string $studentId): void
    {
        $auto = DiscountRule::query()->whereIn('kind', ['SIBLING', 'STAFF_CHILD'])->oldest()->orderBy('id')->get();
        if ($auto->isEmpty()) {
            return;
        }
        $order = null;
        $staffChild = null;
        foreach ($auto as $rule) {
            if ($rule->kind === 'SIBLING') {
                $order ??= $this->people->siblingOrder([$studentId])[$studentId] ?? 1;
                $eligible = $order >= self::siblingFrom($rule);
            } else {
                $staffChild ??= in_array($studentId, $this->people->staffChildren([$studentId]), true);
                $eligible = $staffChild;
            }
            if (! $eligible || $this->hasOpenGrant($studentId, $rule->id)) {
                continue;
            }
            $this->newGrant($studentId, $rule, null, null);
        }
    }

    // ---- discount rules and grants ----

    /** @return list<array<string, mixed>> */
    public function listRules(): array
    {
        return array_map(self::ruleDto(...), array_values(DiscountRule::query()->oldest()->orderBy('id')->get()->all()));
    }

    /**
     * @param  Text  $name
     * @param  array<string, mixed>|null  $conditions
     * @param  list<string>|null  $feeItemIds
     * @return array<string, mixed>
     */
    public function createRule(string $kind, array $name, string $valueType, BigDecimal $value, ?array $conditions, ?array $feeItemIds, ?bool $requiresApproval): array
    {
        if (! $value->isPositive()) {
            throw new DomainProblem('invalid-value', 'Value must be positive');
        }
        if ($valueType === 'PERCENT' && $value->isGreaterThan(100)) {
            throw new DomainProblem('invalid-value', 'A percent cannot exceed 100');
        }
        $feeItems = $feeItemIds ?? [];
        $known = $feeItems === [] ? [] : FeeItem::query()->whereIn('id', $feeItems)->pluck('id')->all();
        foreach ($feeItems as $id) {
            if (! in_array($id, $known, true)) {
                throw new NotFoundProblem('FeeItem', $id);
            }
        }
        if ($kind === 'SIBLING') {
            $from = $conditions['siblingOrderFrom'] ?? null;
            if ((is_int($from) || is_float($from) ? (int) $from : 2) < 2) {
                throw new DomainProblem('invalid-condition', 'siblingOrderFrom must be at least 2');
            }
        }
        $currency = $valueType === 'FIXED' ? $this->calendar->currency() : null;
        $r = DiscountRule::query()->create([
            'kind' => $kind, 'name' => Binding::store($name), 'value_type' => $valueType, 'value' => (string) $value, 'conditions' => $conditions ?? [],
            'fee_item_ids' => $feeItems, 'requires_approval' => $requiresApproval ?? true, 'currency' => $currency,
        ]);
        $this->audit->record('finance.discount-rule.create', 'DiscountRule', $r->id, after: ['kind' => $kind, 'valueType' => $valueType, 'value' => (float) (string) $value]);

        return self::ruleDto($r);
    }

    /** @return list<array<string, mixed>> */
    public function listGrants(?string $status): array
    {
        $q = DiscountGrant::query()->latest()->orderByDesc('id');
        if ($status !== null) {
            $q->where('status', $status);
        }
        $list = $q->get()->all();
        $branches = $this->people->studentBranches(array_values(array_unique(array_map(static fn (DiscountGrant $g): string => $g->student_id, $list))));

        return array_map(self::grantDto(...), array_values(array_filter($list, fn (DiscountGrant $g): bool => isset($branches[$g->student_id]) && $this->access->visible($g->student_id, $branches[$g->student_id]))));
    }

    /**
     * @param  MoneyInput|null  $amount
     * @return array<string, mixed>
     */
    public function requestGrant(string $studentId, string $ruleId, ?array $amount, ?string $justification): array
    {
        $this->access->requireStudent($studentId);
        $rule = DiscountRule::query()->find($ruleId) ?? throw new NotFoundProblem('DiscountRule', $ruleId);
        switch ($rule->kind) {
            case 'SIBLING':
                $order = $this->people->siblingOrder([$studentId])[$studentId] ?? 1;
                if ($order < self::siblingFrom($rule)) {
                    throw new DomainProblem('not-eligible', "The student is sibling number {$order}", ['siblingOrder' => $order]);
                }
                break;
            case 'STAFF_CHILD':
                if (! in_array($studentId, $this->people->staffChildren([$studentId]), true)) {
                    throw new DomainProblem('not-eligible', 'No guardian of the student is a staff member');
                }
                break;
            case 'MANUAL':
            case 'MERIT':
                if ($justification === null || trim($justification) === '') {
                    throw new DomainProblem('justification-required', 'A justification is required');
                }
                break;
        }
        if ($this->hasOpenGrant($studentId, $rule->id)) {
            throw new ConflictProblem('grant-exists', 'The student already has this discount', ['ruleId' => $rule->id]);
        }

        return TenantDB::transaction(fn (): array => self::grantDto($this->newGrant($studentId, $rule, $justification, $rule->kind === 'MANUAL' ? $amount : null)));
    }

    /** @param MoneyInput|null $override */
    private function newGrant(string $studentId, DiscountRule $rule, ?string $justification, ?array $override): DiscountGrant
    {
        $amount = $override === null ? $this->billing->grantAmount($rule, $studentId) : new Money($override['amountMinor'], Billing::currency($override['currency']));
        if ($amount->amountMinor <= 0 && $override !== null) {
            throw new DomainProblem('invalid-amount', 'The amount must be positive');
        }
        $g = DiscountGrant::query()->create([
            'student_id' => $studentId, 'rule_id' => $rule->id, 'amount_minor' => $amount->amountMinor, 'currency' => $amount->currency->code, 'justification' => $justification,
            'status' => $rule->requires_approval ? 'PENDING' : 'APPROVED', 'requested_by' => $this->context->require()->userId, 'applied_minor' => 0,
        ]);
        $this->audit->record('finance.discount-grant.request', 'DiscountGrant', $g->id, after: ['studentId' => $studentId, 'amount' => $amount->amountMinor, 'status' => $g->status]);
        if ($g->status === 'APPROVED') {
            $this->billing->apply($g, $rule);
        }

        return $g;
    }

    /**
     * Approval by someone other than the requester (four-eyes, R19.3); approval applies the discount to unpaid invoices.
     *
     * @return array<string, mixed>
     */
    public function reviewGrant(string $id, string $decision, ?string $comment): array
    {
        return TenantDB::transaction(function () use ($id, $decision, $comment): array {
            $g = DiscountGrant::query()->lockForUpdate()->find($id) ?? throw new NotFoundProblem('DiscountGrant', $id);
            $this->access->requireStudent($g->student_id);
            if ($g->status !== 'PENDING') {
                throw new ConflictProblem('already-reviewed', "The grant was already {$g->status}", ['status' => $g->status]);
            }
            $user = $this->context->require()->requireUser();
            if ($g->requested_by === $user) {
                throw new DomainProblem('self-approval', 'The requester cannot review their own discount');
            }
            $g->status = match ($decision) {
                'APPROVE' => 'APPROVED',
                'REJECT', 'RETURN' => 'REJECTED',
                default => throw new DomainProblem('invalid-decision', "Unknown decision {$decision}"),
            };
            $g->reviewed_by = $user;
            $g->reviewed_at = $this->calendar->now();
            $g->review_comment = $comment;
            $g->save();
            $this->audit->record('finance.discount-grant.review', 'DiscountGrant', $g->id, after: ['status' => $g->status]);
            if ($g->status === 'APPROVED') {
                $rule = DiscountRule::query()->findOrFail($g->rule_id);
                if ($rule->value_type === 'PERCENT') {
                    // Invoices may have changed since the request: recompute, never beyond what was requested.
                    $g->amount_minor = max(0, min($g->amount_minor, $this->billing->grantAmount($rule, $g->student_id)->amountMinor));
                    $g->save();
                }
                $this->billing->apply($g, $rule);
            }

            return self::grantDto($g);
        });
    }

    private function hasOpenGrant(string $studentId, string $ruleId): bool
    {
        return DiscountGrant::query()->where('student_id', $studentId)->where('rule_id', $ruleId)->whereIn('status', self::OPEN_GRANT)->exists();
    }

    private static function siblingFrom(DiscountRule $rule): int
    {
        $from = $rule->conditions['siblingOrderFrom'] ?? null;

        return is_int($from) || is_float($from) ? (int) $from : 2;
    }

    /**
     * @param  list<FeeStructure>  $list
     * @return list<array<string, mixed>>
     */
    private function dtos(array $list): array
    {
        if ($list === []) {
            return [];
        }
        $ids = array_map(static fn (FeeStructure $s): string => $s->id, $list);
        $linesBy = FeeStructureLine::query()->whereIn('structure_id', $ids)->oldest()->orderBy('id')->get()->groupBy('structure_id');
        $plans = InstallmentPlan::query()->whereIn('structure_id', $ids)->oldest()->orderBy('id')->get();
        $plansBy = $plans->groupBy('structure_id');
        $instBy = $plans->isEmpty() ? collect() : Installment::query()->whereIn('plan_id', $plans->pluck('id')->all())->orderBy('ordinal')->get()->groupBy('plan_id');

        return array_map(static fn (FeeStructure $s): array => [
            'id' => $s->id, 'academicYearId' => $s->academic_year_id, 'gradeNodeId' => $s->grade_node_id, 'name' => Binding::show($s->name), 'currency' => $s->currency,
            'status' => $s->status,
            'lines' => $linesBy->get($s->id, collect())->map(static fn (FeeStructureLine $l): array => ['feeItemId' => $l->fee_item_id, 'amount' => Billing::money($l->amount_minor, $s->currency)])->values()->all(),
            'installmentPlans' => $plansBy->get($s->id, collect())->map(static fn (InstallmentPlan $p): array => [
                'id' => $p->id, 'name' => Binding::show($p->name), 'isDefault' => $p->is_default,
                'installments' => $instBy->get($p->id, collect())->map(static fn (Installment $x): array => ['dueOn' => $x->due_on->toDateString(), 'sharePct' => self::number($x->share_pct)])->values()->all(),
            ])->values()->all(),
            'total' => Billing::money($s->total_minor, $s->currency),
        ], $list);
    }

    /** @return array<string, mixed> */
    private static function itemDto(FeeItem $i): array
    {
        return ['id' => $i->id, 'code' => $i->code, 'name' => Binding::show($i->name), 'kind' => $i->kind, 'optional' => $i->optional, 'taxable' => $i->taxable];
    }

    /** @return array<string, mixed> */
    private static function ruleDto(DiscountRule $r): array
    {
        return [
            'id' => $r->id, 'kind' => $r->kind, 'name' => Binding::show($r->name), 'valueType' => $r->value_type, 'value' => self::number($r->value),
            'conditions' => $r->conditions === [] ? new \stdClass : $r->conditions, 'feeItemIds' => $r->fee_item_ids, 'requiresApproval' => $r->requires_approval,
        ];
    }

    /** @return array<string, mixed> */
    private static function grantDto(DiscountGrant $g): array
    {
        return [
            'id' => $g->id, 'studentId' => $g->student_id, 'ruleId' => $g->rule_id, 'amount' => Billing::money($g->amount_minor, $g->currency),
            'justification' => $g->justification, 'status' => $g->status,
        ];
    }

    /** BigDecimal.strippedOfTrailingZeros() as Jackson writes it: 40 for "40.0000", 12.5 for "12.5000". */
    private static function number(string $decimal): int|float
    {
        $plain = self::plain(BigDecimal::of($decimal));

        return str_contains($plain, '.') ? (float) $plain : (int) $plain;
    }

    private static function plain(BigDecimal $d): string
    {
        return (string) $d->strippedOfTrailingZeros();
    }
}
