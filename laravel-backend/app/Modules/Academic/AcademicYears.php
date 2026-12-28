<?php

declare(strict_types=1);

namespace App\Modules\Academic;

use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\GradingPeriod;
use App\Modules\Academic\Models\Term;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/**
 * Academic years, terms and grading periods (R1.3; the year part of Kotlin `AcademicService`).
 */
final readonly class AcademicYears
{
    public const string PLANNED = 'PLANNED';

    public const string ACTIVE = 'ACTIVE';

    public const string CLOSED = 'CLOSED';

    public const array PERIOD_KINDS = ['MONTH', 'TERM', 'YEAR', 'CUSTOM'];

    public function __construct(
        private TenancyApi $tenancy,
        private ScopeResolver $scope,
        private AuditTrail $audit,
    ) {}

    /** @return list<AcademicYear> newest first */
    public function listYears(?string $branchId): array
    {
        $query = AcademicYear::query()->latest('starts_on');
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }
        $visible = $this->scope->branches();
        $all = array_values($query->get()->all());

        return $visible === null ? $all : array_values(array_filter($all, static fn (AcademicYear $y): bool => in_array($y->branch_id, $visible, true)));
    }

    /** @param array<string, string> $name stored LocalizedText */
    public function createYear(string $branchId, array $name, CarbonImmutable $startsOn, CarbonImmutable $endsOn): AcademicYear
    {
        return TenantDB::transaction(function () use ($branchId, $name, $startsOn, $endsOn): AcademicYear {
            $this->requireBranch($branchId);
            if (! $endsOn->isAfter($startsOn)) {
                throw new DomainProblem('invalid-dates', 'endsOn must be after startsOn');
            }
            $overlapping = AcademicYear::query()->where('branch_id', $branchId)
                ->where('starts_on', '<=', $endsOn->toDateString())->where('ends_on', '>=', $startsOn->toDateString())->exists();
            if ($overlapping) {
                throw new ConflictProblem('year-overlap', 'Another academic year of this branch overlaps these dates');
            }
            $year = AcademicYear::query()->create([
                'branch_id' => $branchId, 'name' => $name, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'status' => self::PLANNED,
            ]);
            $this->audit->record('academic.year.create', 'AcademicYear', $year->id,
                after: ['branchId' => $branchId, 'startsOn' => $startsOn->toDateString(), 'endsOn' => $endsOn->toDateString()]);

            return $year;
        });
    }

    /** A1.1: activating a year closes the branch's currently active one. */
    public function activateYear(string $id): AcademicYear
    {
        return TenantDB::transaction(function () use ($id): AcademicYear {
            $year = $this->year($id);
            if ($year->status === self::ACTIVE) {
                return $year;
            }
            if ($year->status === self::CLOSED) {
                throw new ConflictProblem('year-closed', 'A closed academic year cannot be reactivated');
            }
            $active = AcademicYear::query()->where('branch_id', $year->branch_id)->where('status', self::ACTIVE)->first();
            if ($active !== null) {
                $active->status = self::CLOSED;
                $active->save();
            }
            $year->status = self::ACTIVE;
            $this->audit->record('academic.year.activate', 'AcademicYear', $year->id);
            $year->save();

            return $year;
        });
    }

    /** Closes `$closeYearId` and activates `$activateYearId` (rollover). */
    public function switchActiveYear(string $closeYearId, string $activateYearId): void
    {
        TenantDB::transaction(function () use ($closeYearId, $activateYearId): void {
            $from = $this->year($closeYearId);
            $to = $this->year($activateYearId);
            if ($from->branch_id !== $to->branch_id) {
                throw new DomainProblem('branch-mismatch', 'Both years must belong to the same branch');
            }
            $from->status = self::CLOSED;
            $from->save();
            $to->status = self::ACTIVE;
            $to->save();
            $this->audit->record('academic.year.rollover', 'AcademicYear', $activateYearId, before: ['activeYearId' => $closeYearId]);
        });
    }

    /** @return list<Term> by ordinal */
    public function listTerms(string $yearId): array
    {
        $this->year($yearId);

        return array_values(Term::query()->where('academic_year_id', $yearId)->orderBy('ordinal')->get()->all());
    }

    /**
     * Replaces the terms of a year: matched by id, else by ordinal; the rest are removed unless
     * grading periods use them.
     *
     * @param  list<array{id: string|null, name: array<string, string>, ordinal: int, startsOn: CarbonImmutable, endsOn: CarbonImmutable}>  $input
     * @return list<Term>
     */
    public function replaceTerms(string $yearId, array $input): array
    {
        return TenantDB::transaction(function () use ($yearId, $input): array {
            $year = $this->year($yearId);
            if ($year->status === self::CLOSED) {
                throw new ConflictProblem('year-closed', 'Terms of a closed year cannot change');
            }
            if (count(array_unique(array_column($input, 'ordinal'))) !== count($input)) {
                throw new DomainProblem('duplicate-ordinal', 'Term ordinals must be unique');
            }
            $sorted = $input;
            usort($sorted, static fn (array $a, array $b): int => $a['startsOn'] <=> $b['startsOn']);
            foreach ($sorted as $t) {
                if ($t['endsOn']->isBefore($t['startsOn'])) {
                    throw new DomainProblem('invalid-dates', "Term {$t['ordinal']} ends before it starts");
                }
                if (! self::contains($year, $t['startsOn']) || ! self::contains($year, $t['endsOn'])) {
                    throw new DomainProblem('outside-year', "Term {$t['ordinal']} is outside the academic year");
                }
            }
            for ($i = 1, $n = count($sorted); $i < $n; $i++) {
                [$a, $b] = [$sorted[$i - 1], $sorted[$i]];
                if (! $b['startsOn']->isAfter($a['endsOn'])) {
                    throw new DomainProblem('term-overlap', "Terms {$a['ordinal']} and {$b['ordinal']} overlap");
                }
            }

            $existing = array_values(Term::query()->where('academic_year_id', $yearId)->orderBy('ordinal')->get()->all());
            $byId = [];
            foreach ($existing as $e) {
                $byId[$e->id] = $e;
            }
            $kept = [];
            $byOrdinal = $input;
            usort($byOrdinal, static fn (array $a, array $b): int => $a['ordinal'] <=> $b['ordinal']);
            $result = [];
            foreach ($byOrdinal as $t) {
                $current = null;
                if ($t['id'] !== null) {
                    $current = $byId[$t['id']] ?? throw new NotFoundProblem('Term', $t['id']);
                } else {
                    foreach ($existing as $e) {
                        if ($e->ordinal === $t['ordinal'] && ! isset($kept[$e->id])) {
                            $current = $e;
                            break;
                        }
                    }
                }
                if ($current !== null) {
                    $kept[$current->id] = true;
                } else {
                    $current = new Term(['academic_year_id' => $yearId]);
                }
                $current->fill(['name' => $t['name'], 'ordinal' => $t['ordinal'], 'starts_on' => $t['startsOn'], 'ends_on' => $t['endsOn']]);
                $result[] = $current;
            }
            foreach ($existing as $e) {
                if (isset($kept[$e->id])) {
                    continue;
                }
                if (GradingPeriod::query()->where('term_id', $e->id)->exists()) {
                    throw new ConflictProblem('term-in-use', "Term {$e->ordinal} has grading periods; move them first");
                }
                $e->forceDelete();
            }
            $this->audit->record('academic.terms.replace', 'AcademicYear', $yearId, after: ['terms' => count($input)]);
            foreach ($result as $term) {
                $term->save();
            }

            return $result;
        });
    }

    /** @return list<GradingPeriod> by start */
    public function listPeriods(string $yearId): array
    {
        $this->year($yearId);

        return array_values(GradingPeriod::query()->where('academic_year_id', $yearId)->oldest('starts_on')->get()->all());
    }

    /** @param array<string, string> $name */
    public function createPeriod(string $yearId, ?string $termId, string $kind, array $name, CarbonImmutable $startsOn, CarbonImmutable $endsOn): GradingPeriod
    {
        return TenantDB::transaction(function () use ($yearId, $termId, $kind, $name, $startsOn, $endsOn): GradingPeriod {
            $year = $this->year($yearId);
            if ($endsOn->isBefore($startsOn)) {
                throw new DomainProblem('invalid-dates', 'endsOn must not be before startsOn');
            }
            if (! self::contains($year, $startsOn) || ! self::contains($year, $endsOn)) {
                throw new DomainProblem('outside-year', 'The grading period is outside the academic year');
            }
            if ($termId !== null) {
                $term = Term::query()->find($termId);
                if ($term === null || $term->academic_year_id !== $yearId) {
                    throw new NotFoundProblem('Term', $termId);
                }
                if ($startsOn->isBefore($term->starts_on) || $endsOn->isAfter($term->ends_on)) {
                    throw new DomainProblem('outside-term', 'The grading period is outside its term');
                }
            }

            return GradingPeriod::query()->create([
                'academic_year_id' => $yearId, 'term_id' => $termId, 'kind' => $kind, 'name' => $name, 'starts_on' => $startsOn, 'ends_on' => $endsOn,
            ]);
        });
    }

    /** The year, visible to the caller's branch scope, or 404. */
    public function year(string $id): AcademicYear
    {
        $year = AcademicYear::query()->find($id) ?? throw new NotFoundProblem('AcademicYear', $id);
        $this->scope->requireBranch($year->branch_id);

        return $year;
    }

    /** 404 for a branch of another tenant or outside the caller's branch scope. */
    public function requireBranch(string $branchId): void
    {
        if (! in_array($branchId, $this->tenancy->branchIds(), true)) {
            throw new NotFoundProblem('Branch', $branchId);
        }
        $this->scope->requireBranch($branchId);
    }

    public static function contains(AcademicYear $year, CarbonImmutable $date): bool
    {
        return ! $date->isBefore($year->starts_on) && ! $date->isAfter($year->ends_on);
    }
}
