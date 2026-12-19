<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Teaching;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\Events\LessonTaught;
use App\Modules\Curriculum\Models\LessonDelivery;
use App\Modules\Curriculum\Models\PlanItem;
use App\Modules\Curriculum\Models\TeachingAssignment;
use App\Modules\Curriculum\Models\TeachingPlan;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * R5.2–R5.4 (Kotlin `PlanService`): term plans per class and subject, lessons marked taught (online or offline) and coverage
 * against the plan.
 *
 * @phpstan-type ItemInput array{lessonId: string, weekStart: CarbonImmutable, ordinal: int|null}
 * @phpstan-type CoverageRow array{planId: string, classSectionId: string, subjectId: string, teacherId: string|null, plannedToDate: int, taughtToDate: int, totalLessons: int, weeksDelta: string, status: string}
 */
final readonly class PlanService
{
    public const array STATUSES = ['DRAFT', 'SUBMITTED', 'APPROVED'];

    private const string SETTINGS = 'curriculum_setting';

    public function __construct(
        private SyllabusService $syllabi,
        private AcademicApi $academic,
        private PeopleApi $people,
        private TenancyApi $tenancy,
        private OutboxWriter $outbox,
        private AuditTrail $audit,
        private ScopeResolver $scope,
        private TenantContext $context,
    ) {}

    /** "Today" in the school's time zone, not the server's. */
    public function today(): CarbonImmutable
    {
        $tenant = $this->context->current()?->tenantId;
        $zone = ($tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings->timeZone) ?? 'Africa/Cairo';
        try {
            $date = CarbonImmutable::now($zone)->toDateString();
        } catch (Throwable) {
            $date = CarbonImmutable::now('Africa/Cairo')->toDateString();
        }

        // A calendar date, at midnight UTC like the date columns.
        return CarbonImmutable::parse($date, 'UTC');
    }

    /** @return list<TeachingPlan> */
    public function list(?string $classId, ?string $subjectId, ?string $termId): array
    {
        $q = TeachingPlan::query()->orderBy('id');
        foreach (['class_section_id' => $classId, 'subject_id' => $subjectId, 'term_id' => $termId] as $column => $value) {
            if ($value !== null) {
                $q->where($column, $value);
            }
        }
        $visible = $this->visibleClasses();

        return array_values(array_filter($q->get()->all(), static fn (TeachingPlan $p): bool => $visible($p->class_section_id)));
    }

    public function loadVisible(string $id): TeachingPlan
    {
        $p = TeachingPlan::query()->find($id);
        if ($p === null || ! ($this->visibleClasses())($p->class_section_id)) {
            throw new NotFoundProblem('TeachingPlan', $id);
        }

        return $p;
    }

    /**
     * @param  list<ItemInput>  $items
     */
    public function create(string $syllabusId, string $classId, string $termId, array $items): TeachingPlan
    {
        return TenantDB::transaction(function () use ($syllabusId, $classId, $termId, $items): TeachingPlan {
            $s = $this->syllabi->load($syllabusId);
            $c = $this->academic->classInfo($classId) ?? throw new NotFoundProblem('ClassSection', $classId);
            $term = $this->academic->term($termId) ?? throw new NotFoundProblem('Term', $termId);
            if ($c->academicYearId !== $s->academic_year_id || $term->academicYearId !== $s->academic_year_id) {
                throw new DomainProblem('year-mismatch', 'Syllabus, class and term must be in the same year');
            }
            if ($c->gradeNodeId !== $s->grade_node_id) {
                throw new DomainProblem('grade-mismatch', 'The syllabus is for another grade');
            }
            $this->requireTeaches($c->id, $s->subject_id, self::clamp($this->today(), $term->startsOn, $term->endsOn));
            if (TeachingPlan::query()->where('class_section_id', $c->id)->where('syllabus_id', $s->id)->where('term_id', $term->id)->exists()) {
                throw new ConflictProblem('plan-exists', 'This class already has a plan for the syllabus and term');
            }
            $plan = TeachingPlan::query()->create(['syllabus_id' => $s->id, 'class_section_id' => $c->id, 'subject_id' => $s->subject_id, 'term_id' => $term->id, 'status' => 'DRAFT']);
            $this->saveItems($plan, $items);
            $this->audit->record('curriculum.plan.create', 'TeachingPlan', $plan->id);

            return $plan;
        });
    }

    /**
     * Replaces the plan's weeks (the weekly plan is edited by moving lessons between weeks) and optionally its status.
     *
     * @param  list<ItemInput>  $items
     */
    public function replace(string $id, ?string $status, array $items, ?int $expectedVersion): TeachingPlan
    {
        return TenantDB::transaction(function () use ($id, $status, $items, $expectedVersion): TeachingPlan {
            $plan = $this->loadVisible($id);
            $term = $this->academic->term($plan->term_id) ?? throw new NotFoundProblem('Term', $plan->term_id);
            $this->requireTeaches($plan->class_section_id, $plan->subject_id, self::clamp($this->today(), $term->startsOn, $term->endsOn));
            Versioning::checkModel($plan, $expectedVersion);
            if ($status !== null) {
                if ($status === 'APPROVED' && $this->context->require()->scope->kind === AccessScope::ASSIGNMENTS) {
                    throw new DomainProblem('approval-required', 'A coordinator approves plans');
                }
                $plan->status = $status;
            }
            foreach (PlanItem::query()->where('plan_id', $plan->id)->get() as $item) {
                $item->delete();
            }
            $this->saveItems($plan, $items);
            $plan->isDirty() ? $plan->save() : $plan->touch();

            return $plan;
        });
    }

    /** @param list<ItemInput> $items */
    private function saveItems(TeachingPlan $plan, array $items): void
    {
        $lessons = $this->syllabi->lessonsOf($plan->syllabus_id);
        $term = $this->academic->term($plan->term_id) ?? throw new NotFoundProblem('Term', $plan->term_id);
        $seen = [];
        foreach ($items as $i => $it) {
            if (! isset($lessons[$it['lessonId']])) {
                throw new DomainProblem('lesson-not-in-syllabus', "Lesson {$it['lessonId']} is not in the syllabus", ['lessonId' => $it['lessonId']]);
            }
            if (isset($seen[$it['lessonId']])) {
                throw new DomainProblem('duplicate-lesson', 'A lesson is planned twice', ['lessonId' => $it['lessonId']]);
            }
            $seen[$it['lessonId']] = true;
            if ($it['weekStart']->lt($term->startsOn->subDays(6)) || $it['weekStart']->gt($term->endsOn)) {
                throw new DomainProblem('week-outside-term', "Week {$it['weekStart']->toDateString()} is outside the term", ['weekStart' => $it['weekStart']->toDateString()]);
            }
            PlanItem::query()->create(['plan_id' => $plan->id, 'lesson_id' => $it['lessonId'], 'week_start' => $it['weekStart'], 'ordinal' => $it['ordinal'] ?? $i + 1]);
        }
    }

    /** @return list<PlanItem> by week and ordinal */
    public function items(string $planId): array
    {
        return array_values(PlanItem::query()->where('plan_id', $planId)->orderBy('week_start')->orderBy('ordinal')->get()->all());
    }

    /** Records a lesson as taught; a replayed offline op (same `$clientOpId`) returns the first delivery. */
    public function markTaught(string $planId, string $lessonId, CarbonImmutable $taughtOn, ?int $periodNo, ?string $notes, ?string $clientOpId = null): LessonDelivery
    {
        return TenantDB::transaction(function () use ($planId, $lessonId, $taughtOn, $periodNo, $notes, $clientOpId): LessonDelivery {
            if ($clientOpId !== null && ($done = LessonDelivery::query()->where('client_op_id', $clientOpId)->first()) !== null) {
                return $done;
            }
            $plan = $this->loadVisible($planId);
            if (! isset($this->syllabi->lessonsOf($plan->syllabus_id)[$lessonId])) {
                throw new DomainProblem('lesson-not-in-syllabus', "The lesson is not in this plan's syllabus");
            }
            if ($taughtOn->gt($this->today())) {
                throw new DomainProblem('taught-in-future', 'A lesson cannot be marked taught in the future');
            }
            if ($periodNo !== null && ($periodNo < 1 || $periodNo > 20)) {
                throw new DomainProblem('invalid-period', 'Period must be 1–20');
            }
            $this->requireTeaches($plan->class_section_id, $plan->subject_id, $taughtOn);
            $s = $this->context->require()->scope;
            $teacher = $s->kind === AccessScope::ASSIGNMENTS ? (string) $s->teacherId
                : ($this->teacherOn($plan->subject_id, $plan->class_section_id, $taughtOn)
                    ?? throw new DomainProblem('no-teacher', "No teacher is assigned to this class and subject on {$taughtOn->toDateString()}"));
            $notes = $notes === null ? null : mb_substr(trim($notes), 0, 2000);
            $d = LessonDelivery::query()->create([
                'plan_id' => $plan->id, 'lesson_id' => $lessonId, 'teacher_id' => $teacher, 'taught_on' => $taughtOn, 'period_no' => $periodNo,
                'notes' => $notes === '' ? null : $notes, 'client_op_id' => $clientOpId,
            ]);
            $this->outbox->record(new LessonTaught($this->context->require()->requireTenant(), $plan->id, $lessonId, $plan->class_section_id, $plan->subject_id, $teacher, $taughtOn));

            return $d;
        });
    }

    /** @return list<LessonDelivery> */
    public function deliveriesOf(string $planId): array
    {
        $p = $this->loadVisible($planId);

        return array_values(LessonDelivery::query()->where('plan_id', $p->id)->oldest('taught_on')->orderBy('id')->get()->all());
    }

    /**
     * R5.4 coverage: lessons planned up to `$asOf` (items whose week has started) against distinct planned lessons taught by
     * then. The gap is expressed in weeks of this plan's pace; beyond the tenant's tolerance the class is AHEAD or BEHIND.
     *
     * @return list<CoverageRow>
     */
    public function coverage(?string $classId, ?string $teacherId, ?string $subjectId, ?CarbonImmutable $asOf): array
    {
        $day = $asOf ?? $this->today();
        $tolerance = $this->tolerance();
        $visible = $this->visibleClasses();
        $q = TeachingPlan::query()->orderBy('id');
        if ($classId !== null) {
            $q->where('class_section_id', $classId);
        }
        if ($subjectId !== null) {
            $q->where('subject_id', $subjectId);
        }
        $plans = array_values(array_filter($q->get()->all(), static fn (TeachingPlan $p): bool => $visible($p->class_section_id)));
        $ids = array_map(static fn (TeachingPlan $p): string => $p->id, $plans);
        $items = $ids === [] ? collect() : PlanItem::query()->whereIn('plan_id', $ids)->get()->groupBy('plan_id');
        $delivered = $ids === [] ? collect() : LessonDelivery::query()->whereIn('plan_id', $ids)->get()->groupBy('plan_id');
        $out = [];
        foreach ($plans as $plan) {
            /** @var list<PlanItem> $planItems */
            $planItems = array_values(($items[$plan->id] ?? collect())->all());
            if ($planItems === []) {
                continue;
            }
            $teacher = $this->teacherOn($plan->subject_id, $plan->class_section_id, $day);
            if ($teacherId !== null && $teacher !== $teacherId) {
                continue;
            }
            $plannedLessons = array_flip(array_map(static fn (PlanItem $i): string => $i->lesson_id, $planItems));
            $planned = count(array_filter($planItems, static fn (PlanItem $i): bool => ! $i->week_start->gt($day)));
            $taught = count(array_unique(array_map(static fn (LessonDelivery $d): string => $d->lesson_id, array_filter(
                ($delivered[$plan->id] ?? collect())->all(),
                static fn (LessonDelivery $d): bool => ! $d->taught_on->gt($day) && isset($plannedLessons[$d->lesson_id]),
            ))));
            $weeks = count(array_unique(array_map(static fn (PlanItem $i): string => $i->week_start->toDateString(), $planItems)));
            // BigDecimal arithmetic of Kotlin: pace at scale 4, delta at scale 1, both HALF_EVEN.
            $perWeek = self::halfEven(count($planItems) / $weeks, 4);
            $delta = self::halfEven(($taught - $planned) / $perWeek, 1);
            $status = match (true) {
                $delta <= -$tolerance => 'BEHIND',
                $delta >= $tolerance => 'AHEAD',
                default => 'ON_TRACK',
            };
            $out[] = [
                'planId' => $plan->id, 'classSectionId' => $plan->class_section_id, 'subjectId' => $plan->subject_id, 'teacherId' => $teacher,
                'plannedToDate' => $planned, 'taughtToDate' => $taught, 'totalLessons' => count($planItems), 'weeksDelta' => number_format($delta, 1, '.', ''), 'status' => $status,
            ];
        }

        return $out;
    }

    public function tolerance(): float
    {
        $v = TenantDB::table(self::SETTINGS)->value('coverage_tolerance_weeks');

        return $v === null ? 1.0 : (float) $v;
    }

    public function updateTolerance(float $weeks): float
    {
        if ($weeks <= 0 || $weeks > 10) {
            throw new DomainProblem('invalid-tolerance', 'Tolerance must be between 0 and 10 weeks');
        }
        $ctx = $this->context->require();
        $values = ['coverage_tolerance_weeks' => number_format(self::halfEven($weeks, 1), 1, '.', ''), 'updated_at' => Instant::toDb(Instant::now()), 'updated_by' => $ctx->userId];
        TenantDB::transaction(static function () use ($values): void {
            if (TenantDB::table(self::SETTINGS)->exists()) {
                TenantDB::table(self::SETTINGS)->update($values);
            } else {
                TenantDB::insert(self::SETTINGS, $values);
            }
        });
        $this->audit->record('curriculum.settings.update', 'CurriculumSettings', $ctx->requireTenant(), after: ['coverageToleranceWeeks' => $weeks]);

        return $this->tolerance();
    }

    /** The primary teacher (else the assistant) of a class and subject on a day. */
    private function teacherOn(string $subjectId, string $classId, CarbonImmutable $day): ?string
    {
        $active = array_filter(
            TeachingAssignment::query()->where('subject_id', $subjectId)->where('class_section_id', $classId)->orderBy('id')->get()->all(),
            static fn (TeachingAssignment $a): bool => $a->activeOn($day),
        );
        usort($active, static fn (TeachingAssignment $a, TeachingAssignment $b): int => ($a->role === 'PRIMARY' ? 0 : 1) <=> ($b->role === 'PRIMARY' ? 0 : 1));

        return ($active[0] ?? null)?->teacher_id;
    }

    /** Classes the caller may see plans of: all, a branch's, a teacher's, or the classes of their children or themself. @return Closure(string): bool */
    private function visibleClasses(): Closure
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => static fn (string $c): bool => true,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => (function () use ($s): Closure {
                $cache = [];

                return function (string $c) use ($s, &$cache): bool {
                    $cache[$c] ??= in_array($this->academic->classInfo($c)?->branchId, $s->branchIds, true);

                    return $cache[$c];
                };
            })(),
            AccessScope::ASSIGNMENTS => (static function () use ($s): Closure {
                $mine = array_flip(array_filter(TeachingAssignment::query()->where('teacher_id', $s->teacherId)->pluck('class_section_id')->all()));

                return static fn (string $c): bool => isset($mine[$c]);
            })(),
            AccessScope::CHILDREN, AccessScope::SELF => (function () use ($s): Closure {
                $ids = $s->kind === AccessScope::CHILDREN ? $s->studentIds : ($s->personId === null ? [] : [$s->personId]);
                $mine = array_flip(array_values($this->people->currentClasses($ids)));

                return static fn (string $c): bool => isset($mine[$c]);
            })(),
            default => static fn (string $c): bool => false,
        };
    }

    /** A teacher may plan and record only for a class and subject they are assigned to; office roles within their branches. */
    private function requireTeaches(string $classId, string $subjectId, CarbonImmutable $day): void
    {
        $s = $this->context->require()->scope;
        if ($s->kind === AccessScope::ASSIGNMENTS) {
            $ok = TeachingAssignment::query()->where('subject_id', $subjectId)->where('class_section_id', $classId)->where('teacher_id', $s->teacherId)->get()
                ->contains(static fn (TeachingAssignment $a): bool => $a->activeOn($day));
            if (! $ok) {
                throw new NotFoundProblem('ClassSection', $classId);
            }

            return;
        }
        if (in_array($s->kind, [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT], true)) {
            $this->scope->requireBranch(($this->academic->classInfo($classId) ?? throw new NotFoundProblem('ClassSection', $classId))->branchId);

            return;
        }
        throw new NotFoundProblem('ClassSection', $classId);
    }

    private static function clamp(CarbonImmutable $d, CarbonImmutable $from, CarbonImmutable $to): CarbonImmutable
    {
        return $d->lt($from) ? $from : ($d->gt($to) ? $to : $d);
    }

    private static function halfEven(float $v, int $scale): float
    {
        return round($v, $scale, \RoundingMode::HalfEven);
    }
}
