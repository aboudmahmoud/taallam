<?php

declare(strict_types=1);

namespace App\Modules\People\Staff;

use App\Modules\Academic\AcademicApi;
use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\PersonType;
use App\Modules\Identity\IdentityApi;
use App\Modules\People\Api\TeachingScopeProvider;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffContract;
use App\Modules\People\Models\StaffQualification;
use App\Modules\People\Models\StaffTeachable;
use App\Modules\People\Support\CodeSequences;
use App\Modules\People\Support\Phones;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Money\CurrencyCode;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;

/**
 * Staff records, teachables, qualifications and contracts (Kotlin `StaffService`, R3.1–R3.2).
 *
 * @phpstan-type StaffInput array{branchId: string, fullName: array<string, string>, phone: string|null, email: string|null, jobTitle: string, maxWeeklyPeriods: int|null, teachables: list<array{0: string, 1: string|null}>|null, qualifications: list<array{0: string, 1: string|null, 2: int|null}>|null}
 * @phpstan-type StaffDetail array{staff: Staff, teachables: list<StaffTeachable>, qualifications: list<StaffQualification>, contracts: list<StaffContract>, currentWeeklyPeriods: int}
 */
final readonly class StaffService
{
    public const array CONTRACT_KINDS = ['FULL_TIME', 'PART_TIME', 'HOURLY', 'FREELANCE'];

    public const array PAY_BASES = ['MONTHLY', 'PER_SESSION', 'MIXED'];

    public function __construct(
        private AcademicApi $academic,
        private TenancyApi $tenancy,
        private IdentityApi $identity,
        private CodeSequences $sequences,
        private ScopeResolver $scope,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /** @return array{items: list<StaffDetail>, nextCursor: string|null} pages ordered by staff code */
    public function list(?string $q, ?string $branchId, ?string $cursor, int $limit): array
    {
        $visible = $this->scope->branches();
        $needle = $q === null ? '' : mb_strtolower(trim($q));
        $all = array_values(array_filter(
            Staff::query()->orderBy('staff_code')->get()->all(),
            static fn (Staff $s): bool => ($branchId === null || $s->branch_id === $branchId)
                && ($visible === null || in_array($s->branch_id, $visible, true))
                && ($needle === '' || str_contains(mb_strtolower($s->full_name['ar'] ?? ''), $needle)
                    || str_contains(mb_strtolower($s->full_name['en'] ?? ''), $needle)
                    || str_contains(mb_strtolower($s->staff_code), $needle)
                    || str_contains($s->phone_e164 ?? '', $needle)),
        ));
        $start = 0;
        if ($cursor !== null) {
            $start = count($all);
            foreach ($all as $i => $s) {
                if (strcmp($s->staff_code, $cursor) > 0) {
                    $start = $i;
                    break;
                }
            }
        }
        $n = max(1, min(200, $limit));
        $page = array_slice($all, $start, $n);

        return [
            'items' => array_map($this->detailOf(...), $page),
            'nextCursor' => $start + count($page) < count($all) && $page !== [] ? $page[count($page) - 1]->staff_code : null,
        ];
    }

    /** @return StaffDetail */
    public function get(string $id): array
    {
        return $this->detailOf($this->visible($id));
    }

    /**
     * @param  StaffInput  $input
     * @return StaffDetail
     */
    public function create(array $input, ?string $explicitCode = null): array
    {
        return TenantDB::transaction(function () use ($input, $explicitCode): array {
            $this->validate($input, null);
            if ($explicitCode !== null) {
                $code = trim($explicitCode);
                if (preg_match('/^[A-Za-z0-9-]{2,32}$/', $code) !== 1) {
                    throw new DomainProblem('invalid-code', 'Staff code must be 2-32 letters, digits or dashes');
                }
                if (Staff::query()->withTrashed()->where('staff_code', $code)->exists()) {
                    throw new ConflictProblem('duplicate-code', "Staff code {$code} exists");
                }
            } else {
                $code = $this->sequences->generate('staff', 'ST{SEQ:4}', '', CarbonImmutable::now('UTC'));
            }
            $s = new Staff(['branch_id' => $input['branchId'], 'staff_code' => $code]);
            $this->apply($s, $input);
            $s->save();
            $this->replaceChildren($s->id, $input);
            if ($s->phone_e164 !== null || $s->email !== null) {
                $s->user_id = $this->identity->ensureUser(new EnsureUser(
                    displayName: $s->full_name['ar'], phone: $s->phone_e164, email: $s->email, personType: PersonType::Staff, personId: $s->id,
                ));
                $s->save();
            }
            $this->audit->record('people.staff.create', 'Staff', $s->id, after: ['staffCode' => $code, 'jobTitle' => $s->job_title]);

            return $this->detailOf($s);
        });
    }

    /**
     * @param  StaffInput  $input
     * @return StaffDetail
     */
    public function update(string $id, array $input, ?int $expectedVersion): array
    {
        return TenantDB::transaction(function () use ($id, $input, $expectedVersion): array {
            $s = $this->visible($id);
            Versioning::checkModel($s, $expectedVersion);
            $this->validate($input, $s);
            $s->branch_id = $input['branchId'];
            $this->apply($s, $input);
            $s->save();
            $this->replaceChildren($s->id, $input);
            $this->audit->record('people.staff.update', 'Staff', $s->id);

            return $this->detailOf($s);
        });
    }

    /** @param StaffInput $input */
    private function apply(Staff $s, array $input): void
    {
        $s->full_name = $input['fullName'];
        $s->job_title = trim($input['jobTitle']);
        $s->phone_e164 = Phones::optional($input['phone'], 'phone');
        $email = $input['email'] === null ? '' : mb_strtolower(trim($input['email']));
        $s->email = $email === '' ? null : $email;
        $s->max_weekly_periods = $input['maxWeeklyPeriods'];
    }

    /** @param StaffInput $input */
    private function validate(array $input, ?Staff $self): void
    {
        if (! in_array($input['branchId'], $this->tenancy->branchIds(), true)) {
            throw new NotFoundProblem('Branch', $input['branchId']);
        }
        $this->scope->requireBranch($input['branchId']);
        if (trim($input['fullName']['ar'] ?? '') === '') {
            throw new DomainProblem('name-required', 'The Arabic name is required');
        }
        if (trim($input['jobTitle']) === '') {
            throw new DomainProblem('job-title-required', 'jobTitle is required');
        }
        if ($input['maxWeeklyPeriods'] !== null && ($input['maxWeeklyPeriods'] < 0 || $input['maxWeeklyPeriods'] > 60)) {
            throw new DomainProblem('invalid-periods', 'maxWeeklyPeriods must be 0..60');
        }
        $phone = Phones::optional($input['phone'], 'phone');
        if ($phone !== null) {
            $other = Staff::query()->where('phone_e164', $phone)->first();
            if ($other !== null && $other->id !== $self?->id) {
                throw new ConflictProblem('duplicate-phone', 'Another staff member has this phone');
            }
        }
        foreach ($input['teachables'] ?? [] as [$subjectId, $gradeId]) {
            if ($this->academic->subject($subjectId) === null) {
                throw new NotFoundProblem('Subject', $subjectId);
            }
            if ($gradeId !== null && $this->academic->gradeNode($gradeId) === null) {
                throw new NotFoundProblem('StructureNode', $gradeId);
            }
        }
        $year = (int) CarbonImmutable::now('UTC')->year;
        foreach ($input['qualifications'] ?? [] as [$title, , $y]) {
            if (trim($title) === '') {
                throw new DomainProblem('title-required', 'Qualification title is required');
            }
            if ($y !== null && ($y < 1950 || $y > $year)) {
                throw new DomainProblem('invalid-year', "Qualification year {$y} is not plausible");
            }
        }
    }

    /**
     * Lists given in the input replace the stored ones (hard delete, as Kotlin `deleteAll`).
     *
     * @param  StaffInput  $input
     */
    private function replaceChildren(string $staffId, array $input): void
    {
        if ($input['teachables'] !== null) {
            StaffTeachable::query()->withTrashed()->where('staff_id', $staffId)->forceDelete();
            $seen = [];
            foreach ($input['teachables'] as [$subjectId, $gradeId]) {
                $key = $subjectId.'|'.($gradeId ?? '');
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    StaffTeachable::query()->create(['staff_id' => $staffId, 'subject_id' => $subjectId, 'grade_node_id' => $gradeId]);
                }
            }
        }
        if ($input['qualifications'] !== null) {
            StaffQualification::query()->withTrashed()->where('staff_id', $staffId)->forceDelete();
            foreach ($input['qualifications'] as [$title, $institution, $y]) {
                StaffQualification::query()->create(['staff_id' => $staffId, 'title' => trim($title), 'institution' => $institution === null ? null : trim($institution), 'year' => $y]);
            }
        }
    }

    /**
     * R3.1. Salary amounts are in minor units of the contract currency.
     *
     * @param  array{0: int, 1: string}|null  $monthly
     * @param  array{0: int, 1: string}|null  $perSession
     */
    public function addContract(string $staffId, string $kind, CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, string $payBasis, ?array $monthly, ?array $perSession): StaffContract
    {
        return TenantDB::transaction(function () use ($staffId, $kind, $startsOn, $endsOn, $payBasis, $monthly, $perSession): StaffContract {
            $this->visible($staffId);
            if ($endsOn !== null && $endsOn->isBefore($startsOn)) {
                throw new DomainProblem('invalid-dates', 'endsOn must not be before startsOn');
            }
            $needMonthly = $payBasis !== 'PER_SESSION';
            $needSession = $payBasis !== 'MONTHLY';
            if ($needMonthly && $monthly === null) {
                throw new DomainProblem('monthly-required', "monthlySalary is required for {$payBasis}");
            }
            if ($needSession && $perSession === null) {
                throw new DomainProblem('rate-required', "perSessionRate is required for {$payBasis}");
            }
            $currencies = array_values(array_unique(array_filter([$monthly[1] ?? null, $perSession[1] ?? null], static fn (?string $c): bool => $c !== null)));
            if (count($currencies) > 1) {
                throw new DomainProblem('currency-mismatch', 'Both amounts must use the same currency');
            }
            foreach ([$monthly[0] ?? null, $perSession[0] ?? null] as $amount) {
                if ($amount !== null && $amount < 0) {
                    throw new DomainProblem('invalid-amount', 'Amounts must not be negative');
                }
            }
            $currency = (new CurrencyCode($currencies[0] ?? ''))->code;
            $overlapping = StaffContract::query()->where('staff_id', $staffId)->get()->contains(
                static fn (StaffContract $c): bool => ($endsOn === null || ! $c->starts_on->isAfter($endsOn)) && ($c->ends_on === null || ! $c->ends_on->isBefore($startsOn)),
            );
            if ($overlapping) {
                throw new ConflictProblem('contract-overlap', 'The contract overlaps an existing contract; end that one first');
            }
            $c = StaffContract::query()->create([
                'staff_id' => $staffId, 'kind' => $kind, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'pay_basis' => $payBasis,
                'monthly_minor' => $needMonthly ? $monthly[0] : null, 'per_session_minor' => $needSession ? $perSession[0] : null, 'currency' => $currency,
            ]);
            $this->audit->record('people.staff.contract.add', 'Staff', $staffId, after: ['kind' => $kind, 'payBasis' => $payBasis, 'startsOn' => $startsOn->toDateString()]);

            return $c;
        });
    }

    public function visible(string $id): Staff
    {
        $s = Staff::query()->find($id) ?? throw new NotFoundProblem('Staff', $id);
        $scope = $this->context->require()->scope;
        $allowed = match ($scope->kind) {
            AccessScope::SELF => $scope->personId === $s->id,
            AccessScope::ASSIGNMENTS => $scope->teacherId === $s->id,
            default => ($b = $this->scope->branches()) === null || in_array($s->branch_id, $b, true),
        };
        if (! $allowed) {
            throw new NotFoundProblem('Staff', $id);
        }

        return $s;
    }

    /** @return StaffDetail */
    private function detailOf(Staff $s): array
    {
        return [
            'staff' => $s,
            'teachables' => array_values(StaffTeachable::query()->where('staff_id', $s->id)->oldest()->orderBy('id')->get()->all()),
            'qualifications' => array_values(StaffQualification::query()->where('staff_id', $s->id)->oldest()->orderBy('id')->get()->all()),
            'contracts' => array_values(StaffContract::query()->where('staff_id', $s->id)->latest('starts_on')->get()->all()),
            'currentWeeklyPeriods' => app()->bound(TeachingScopeProvider::class)
                ? resolve(TeachingScopeProvider::class)->weeklyPeriodsOf($s->id, CarbonImmutable::now('UTC')->startOfDay())
                : 0,
        ];
    }
}
