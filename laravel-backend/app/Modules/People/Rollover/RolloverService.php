<?php

declare(strict_types=1);

namespace App\Modules\People\Rollover;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Academic\Api\RolloverCommand;
use App\Modules\Academic\Api\RolloverRunner;
use App\Modules\People\Api\PromotionDecisions;
use App\Modules\People\Models\Enrollment;
use App\Modules\People\Models\Student;
use App\Modules\People\Students\StudentService;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobService;
use App\Platform\Tenancy\TenantDB;

/**
 * Year-end rollover saga (Kotlin `RolloverService`, C13, R1.7): promotes, retains, graduates or
 * withdraws every student enrolled at the end of a year into the next one. A dry run reports
 * the plan without writing; a run applies it in ONE transaction. Students whose plan has a
 * problem are skipped and listed.
 */
final readonly class RolloverService implements RolloverRunner
{
    public const array ACTIONS = ['PROMOTE', 'RETAIN', 'GRADUATE', 'WITHDRAW', 'MOVE', 'SKIP'];

    public function __construct(
        private JobService $jobs,
        private AcademicApi $academic,
        private StudentService $students,
        private AuditTrail $audit,
    ) {}

    public function start(string $fromYearId, RolloverCommand $command): string
    {
        [$from, $to] = TenantDB::transaction(fn (): array => $this->validate($fromYearId, $command));
        if ($command->promotionRule === 'PASSED_ONLY' && ! app()->bound(PromotionDecisions::class)) {
            throw new DomainProblem('results-unavailable', 'PASSED_ONLY needs published results; use ALL or MANUAL');
        }

        return $this->jobs->start('rollover', new RolloverWork($from, $to, $command))->id;
    }

    /**
     * The job body: plan (and apply unless dry run) in one transaction.
     *
     * @return array<string, mixed> the rollover report
     */
    public function run(string $from, string $to, RolloverCommand $command, JobProgress $progress): array
    {
        return TenantDB::transaction(function () use ($from, $to, $command, $progress): array {
            if (! $command->dryRun && $command->copyClasses) {
                $this->academic->copyClasses($from, $to);
            }
            $plan = $this->plan($from, $to, $command);
            $progress->update(50);
            if (! $command->dryRun) {
                $this->apply($from, $to, $plan);
            }

            return $plan;
        });
    }

    /** @return array{0: string, 1: string} */
    private function validate(string $fromYearId, RolloverCommand $request): array
    {
        $from = $this->academic->year($fromYearId) ?? throw new NotFoundProblem('AcademicYear', $fromYearId);
        $to = $this->academic->year($request->targetAcademicYearId) ?? throw new NotFoundProblem('AcademicYear', $request->targetAcademicYearId);
        if ($from->id === $to->id) {
            throw new DomainProblem('same-year', 'The target year must differ from the source year');
        }
        if ($from->branchId !== $to->branchId) {
            throw new DomainProblem('branch-mismatch', 'Both years must belong to the same branch');
        }
        if ($to->status !== 'PLANNED') {
            throw new ConflictProblem('target-not-planned', 'The target year must be PLANNED');
        }
        if (! $to->startsOn->isAfter($from->startsOn)) {
            throw new DomainProblem('target-before-source', 'The target year must start after the source year');
        }
        foreach ($request->exceptions as $e) {
            if (! in_array($e->action, ['RETAIN', 'GRADUATE', 'WITHDRAW', 'MOVE'], true)) {
                throw new DomainProblem('invalid-action', "Unknown exception action {$e->action}");
            }
            if ($e->action === 'MOVE' && $e->targetClassId === null) {
                throw new DomainProblem('target-required', 'MOVE needs targetClassId');
            }
        }

        return [$from->id, $to->id];
    }

    /** @return array{dryRun: bool, fromAcademicYearId: string, toAcademicYearId: string, total: int, counts: array<string, int>, problems: int, items: list<array<string, mixed>>} */
    private function plan(string $fromId, string $toId, RolloverCommand $request): array
    {
        $fromClasses = $this->academic->classesOfYear($fromId);
        $targetInfos = $this->academic->classesOfYear($toId);
        /** @var list<array{id: string|null, code: string, gradeId: string}> $target */
        $target = array_map(static fn (ClassInfo $c): array => ['id' => $c->id, 'code' => $c->code, 'gradeId' => $c->gradeNodeId], $targetInfos);
        if ($request->copyClasses) {
            $codes = array_column($target, 'code');
            // Dry run: classes that the run would copy appear without an id.
            foreach ($fromClasses as $c) {
                if (! in_array($c->code, $codes, true)) {
                    $target[] = ['id' => null, 'code' => $c->code, 'gradeId' => $c->gradeNodeId];
                }
            }
        }
        $targetByGrade = [];
        foreach ($target as $t) {
            $targetByGrade[$t['gradeId']][] = $t;
        }
        foreach ($targetByGrade as &$list) {
            usort($list, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));
        }
        unset($list);
        $fromByGrade = [];
        $fromById = [];
        foreach ($fromClasses as $c) {
            $fromByGrade[$c->gradeNodeId][] = $c->id; // classesOfYear is ordered by code
            $fromById[$c->id] = $c;
        }
        $targetIds = [];
        foreach ($targetInfos as $c) {
            $targetIds[$c->id] = $c;
        }

        $open = $fromById === [] ? collect() : Enrollment::query()->whereIn('class_section_id', array_keys($fromById))->whereNull('left_on')->get();
        $studentsById = $open->isEmpty() ? collect() : Student::query()->whereIn('id', $open->pluck('student_id')->all())->get()->keyBy('id');
        $exceptions = [];
        foreach ($request->exceptions as $e) {
            $exceptions[$e->studentId] = $e;
        }
        $passed = $request->promotionRule === 'PASSED_ONLY'
            ? resolve(PromotionDecisions::class)->passed(array_values($open->pluck('student_id')->all()), $fromId)
            : [];
        $load = [];
        $nextGrade = [];
        $sorted = $open->sortBy(static fn (Enrollment $e): string => $studentsById->get($e->student_id)->student_code ?? '')->values();

        $items = [];
        foreach ($sorted as $e) {
            $s = $studentsById->get($e->student_id);
            if (! $s instanceof Student) {
                continue;
            }
            $cls = $fromById[$e->class_section_id];
            $ex = $exceptions[$s->id] ?? null;
            if (! array_key_exists($cls->gradeNodeId, $nextGrade)) {
                $nextGrade[$cls->gradeNodeId] = $this->academic->nextGrade($cls->gradeNodeId)?->id;
            }
            $action = match (true) {
                $ex !== null => $ex->action,
                $request->promotionRule === 'MANUAL' => 'SKIP',
                $request->promotionRule === 'PASSED_ONLY' && ($passed[$s->id] ?? false) !== true => 'RETAIN',
                default => $nextGrade[$cls->gradeNodeId] === null ? 'GRADUATE' : 'PROMOTE',
            };
            $problem = null;
            $dest = null;
            if ($action === 'PROMOTE' || $action === 'RETAIN') {
                $grade = $action === 'PROMOTE' ? $nextGrade[$cls->gradeNodeId] : $cls->gradeNodeId;
                $index = array_search($cls->id, $fromByGrade[$cls->gradeNodeId] ?? [], true);
                $options = $grade === null ? [] : ($targetByGrade[$grade] ?? []);
                if ($options === []) {
                    $problem = 'no class in the target grade';
                } else {
                    $dest = $options[max(0, min(count($options) - 1, $index === false ? 0 : $index))];
                }
            } elseif ($action === 'MOVE') {
                $t = $targetIds[$ex->targetClassId ?? ''] ?? null;
                if ($t === null) {
                    $problem = 'target class is not in the target year';
                } else {
                    $dest = ['id' => $t->id, 'code' => $t->code, 'gradeId' => $t->gradeNodeId];
                }
            }
            if ($dest !== null && $dest['id'] !== null) {
                $cap = ($targetIds[$dest['id']] ?? null)?->capacity;
                $n = ($load[$dest['id']] ?? 0) + 1;
                $load[$dest['id']] = $n;
                if ($cap !== null && $n > $cap) {
                    $problem = "class {$dest['code']} would exceed its capacity of {$cap}";
                }
            }
            $items[] = [
                'studentId' => $s->id, 'studentCode' => $s->student_code, 'fullName' => ['ar' => $s->full_name['ar'] ?? '', 'en' => $s->full_name['en'] ?? null],
                'action' => $problem !== null ? 'SKIP' : $action, 'fromClassId' => $cls->id, 'toClassId' => $dest['id'] ?? null,
                'toClassCode' => $dest['code'] ?? null, 'problem' => $problem,
            ];
        }
        $counts = [];
        foreach (self::ACTIONS as $a) {
            $counts[$a] = count(array_filter($items, static fn (array $i): bool => $i['action'] === $a));
        }

        return [
            'dryRun' => $request->dryRun, 'fromAcademicYearId' => $fromId, 'toAcademicYearId' => $toId, 'total' => count($items),
            'counts' => $counts, 'problems' => count(array_filter($items, static fn (array $i): bool => $i['problem'] !== null)), 'items' => $items,
        ];
    }

    /** @param array{counts: array<string, int>, items: list<array<string, mixed>>} $report */
    private function apply(string $fromId, string $toId, array $report): void
    {
        $from = $this->academic->year($fromId) ?? throw new NotFoundProblem('AcademicYear', $fromId);
        $to = $this->academic->year($toId) ?? throw new NotFoundProblem('AcademicYear', $toId);
        foreach ($report['items'] as $item) {
            /** @var string $studentId */
            $studentId = $item['studentId'];
            $e = $this->students->openEnrollment($studentId);
            if ($e === null) {
                continue;
            }
            switch ($item['action']) {
                case 'PROMOTE':
                case 'RETAIN':
                case 'MOVE':
                    $e->close($from->endsOn, $item['action'] === 'RETAIN' ? 'RETAINED' : 'PROMOTED', 'ROLLOVER');
                    $e->save();
                    // A dry-run class (no id) was copied by now: find it by code.
                    $classId = $item['toClassId'] ?? $this->academic->classByCode($toId, (string) $item['toClassCode'])?->id;
                    $this->students->enroll($studentId, $toId, (string) $classId, $to->startsOn);
                    break;
                case 'GRADUATE':
                    $this->students->lifecycle($studentId, 'GRADUATE', $from->endsOn, null, null, 'ROLLOVER');
                    break;
                case 'WITHDRAW':
                    $this->students->lifecycle($studentId, 'WITHDRAW', $from->endsOn, null, null, 'ROLLOVER');
                    break;
            }
        }
        if ($from->status === 'ACTIVE') {
            $this->academic->switchActiveYear($fromId, $toId);
        }
        $this->audit->record('academic.rollover.run', 'AcademicYear', $toId, after: ['from' => $fromId, 'counts' => $report['counts']]);
    }
}
