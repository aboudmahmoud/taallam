<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Teaching;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\SubjectInfo;
use App\Modules\Curriculum\Models\LearningObjective;
use App\Modules\Curriculum\Models\LessonDelivery;
use App\Modules\Curriculum\Models\PlanItem;
use App\Modules\Curriculum\Models\Syllabus;
use App\Modules\Curriculum\Models\SyllabusLesson;
use App\Modules\Curriculum\Models\SyllabusUnit;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Versioning\Versioning;

/**
 * R5.1 (Kotlin `SyllabusService`): a syllabus per subject, grade and year; the tree is saved whole and keeps the ids of
 * lessons already in use.
 *
 * @phpstan-type ObjectiveInput array{id: string|null, code: string, text: array<string, string>, bloomLevel: string|null}
 * @phpstan-type LessonInput array{id: string|null, code: string, title: array<string, string>, ordinal: int|null, plannedPeriods: int|null, objectives: list<ObjectiveInput>}
 * @phpstan-type UnitInput array{id: string|null, code: string, title: array<string, string>, ordinal: int|null, lessons: list<LessonInput>}
 * @phpstan-type SyllabusInput array{subjectId: string, gradeNodeId: string, academicYearId: string, status: string|null, units: list<UnitInput>|null}
 */
final readonly class SyllabusService
{
    public const array STATUSES = ['DRAFT', 'APPROVED'];

    public const array BLOOM = ['REMEMBER', 'UNDERSTAND', 'APPLY', 'ANALYZE', 'EVALUATE', 'CREATE'];

    public function __construct(private AcademicApi $academic, private AuditTrail $audit, private ScopeResolver $scope) {}

    /** @return list<Syllabus> */
    public function list(?string $subjectId, ?string $gradeNodeId, ?string $yearId): array
    {
        $q = Syllabus::query()->orderBy('id');
        foreach (['subject_id' => $subjectId, 'grade_node_id' => $gradeNodeId, 'academic_year_id' => $yearId] as $column => $value) {
            if ($value !== null) {
                $q->where($column, $value);
            }
        }
        $branches = $this->scope->branches();

        return array_values(array_filter($q->get()->all(), fn (Syllabus $s): bool => $branches === null || in_array($this->academic->gradeNode($s->grade_node_id)?->branchId, $branches, true)));
    }

    public function load(string $id): Syllabus
    {
        return Syllabus::query()->find($id) ?? throw new NotFoundProblem('Syllabus', $id);
    }

    /** @param SyllabusInput $input */
    public function create(array $input): Syllabus
    {
        return TenantDB::transaction(function () use ($input): Syllabus {
            $grade = $this->academic->gradeNode($input['gradeNodeId']) ?? throw new NotFoundProblem('StructureNode', $input['gradeNodeId']);
            $this->scope->requireBranch($grade->branchId);
            if (! $this->academic->subject($input['subjectId']) instanceof SubjectInfo) {
                throw new NotFoundProblem('Subject', $input['subjectId']);
            }
            $year = $this->academic->year($input['academicYearId']) ?? throw new NotFoundProblem('AcademicYear', $input['academicYearId']);
            if ($year->branchId !== $grade->branchId) {
                throw new DomainProblem('year-branch-mismatch', 'The year and the grade belong to different branches');
            }
            if (Syllabus::query()->where('subject_id', $input['subjectId'])->where('grade_node_id', $input['gradeNodeId'])->where('academic_year_id', $input['academicYearId'])->exists()) {
                throw new ConflictProblem('syllabus-exists', 'A syllabus for this subject, grade and year exists');
            }
            $s = Syllabus::query()->create([
                'subject_id' => $input['subjectId'], 'grade_node_id' => $input['gradeNodeId'], 'academic_year_id' => $input['academicYearId'], 'status' => $input['status'] ?? 'DRAFT',
            ]);
            if ($input['units'] !== null) {
                $this->saveTree($s, $input['units']);
            }
            $this->audit->record('curriculum.syllabus.create', 'Syllabus', $s->id);

            return $s;
        });
    }

    /**
     * Replaces the tree. Units, lessons and objectives sent with an id are updated; missing ones are removed unless a plan
     * uses them.
     *
     * @param  SyllabusInput  $input
     */
    public function replace(string $id, array $input, ?int $expectedVersion): Syllabus
    {
        return TenantDB::transaction(function () use ($id, $input, $expectedVersion): Syllabus {
            $s = $this->load($id);
            $this->scope->requireBranch($this->academic->gradeNode($s->grade_node_id)->branchId ?? throw new NotFoundProblem('Syllabus', $id));
            Versioning::checkModel($s, $expectedVersion);
            if ($input['status'] !== null) {
                $s->status = $input['status'];
            }
            $this->saveTree($s, $input['units'] ?? []);
            // Bump the syllabus version so the next If-Match sees the tree change.
            $s->isDirty() ? $s->save() : $s->touch();
            $this->audit->record('curriculum.syllabus.update', 'Syllabus', $s->id);

            return $s;
        });
    }

    /** @param list<UnitInput> $input */
    private function saveTree(Syllabus $s, array $input): void
    {
        self::validate($input);
        $units = SyllabusUnit::query()->where('syllabus_id', $s->id)->get()->keyBy('id')->all();
        $lessons = SyllabusLesson::query()->where('syllabus_id', $s->id)->get()->keyBy('id')->all();
        $objectives = $lessons === [] ? [] : LearningObjective::query()->whereIn('lesson_id', array_keys($lessons))->get()->keyBy('id')->all();
        $keptUnits = [];
        $keptLessons = [];
        $keptObjectives = [];
        foreach ($input as $ui => $u) {
            if ($u['id'] !== null && isset($units[$u['id']])) {
                $unit = $units[$u['id']];
                $unit->fill(['code' => trim($u['code']), 'title' => $u['title'], 'ordinal' => $u['ordinal'] ?? $ui + 1])->save();
            } elseif ($u['id'] !== null) {
                throw new NotFoundProblem('Unit', $u['id']);
            } else {
                $unit = SyllabusUnit::query()->create(['syllabus_id' => $s->id, 'code' => trim($u['code']), 'title' => $u['title'], 'ordinal' => $u['ordinal'] ?? $ui + 1]);
            }
            $keptUnits[$unit->id] = true;
            foreach ($u['lessons'] as $li => $l) {
                $values = ['unit_id' => $unit->id, 'code' => trim($l['code']), 'title' => $l['title'], 'ordinal' => $l['ordinal'] ?? $li + 1, 'planned_periods' => $l['plannedPeriods'] ?? 1];
                if ($l['id'] !== null && isset($lessons[$l['id']])) {
                    $lesson = $lessons[$l['id']];
                    $lesson->fill($values)->save();
                } elseif ($l['id'] !== null) {
                    throw new NotFoundProblem('Lesson', $l['id']);
                } else {
                    $lesson = SyllabusLesson::query()->create(['syllabus_id' => $s->id, ...$values]);
                }
                $keptLessons[$lesson->id] = true;
                foreach ($l['objectives'] as $o) {
                    $values = ['lesson_id' => $lesson->id, 'code' => trim($o['code']), 'text' => $o['text'], 'bloom_level' => $o['bloomLevel']];
                    if ($o['id'] !== null && isset($objectives[$o['id']])) {
                        $objective = $objectives[$o['id']];
                        $objective->fill($values)->save();
                    } elseif ($o['id'] !== null) {
                        throw new NotFoundProblem('LearningObjective', $o['id']);
                    } else {
                        $objective = LearningObjective::query()->create($values);
                    }
                    $keptObjectives[$objective->id] = true;
                }
            }
        }
        $removedLessons = array_values(array_diff(array_keys($lessons), array_keys($keptLessons)));
        if ($removedLessons !== []) {
            $inUse = array_values(array_unique([
                ...PlanItem::query()->whereIn('lesson_id', $removedLessons)->pluck('lesson_id')->all(),
                ...LessonDelivery::query()->whereIn('lesson_id', $removedLessons)->pluck('lesson_id')->all(),
            ]));
            if ($inUse !== []) {
                throw new ConflictProblem('lesson-in-use', 'A lesson that is planned or taught cannot be removed', ['lessonIds' => $inUse]);
            }
        }
        foreach (array_diff_key($objectives, $keptObjectives) as $o) {
            $o->delete();
        }
        foreach ($removedLessons as $lid) {
            $lessons[$lid]->delete();
        }
        foreach (array_diff_key($units, $keptUnits) as $u) {
            $u->delete();
        }
    }

    /** @param list<UnitInput> $input */
    private static function validate(array $input): void
    {
        $code = '/^[\p{L}\p{N}][\p{L}\p{N}._-]{0,31}$/u';
        $unitCodes = [];
        $lessonCodes = [];
        foreach ($input as $u) {
            $uc = trim($u['code']);
            if (preg_match($code, $uc) !== 1) {
                throw new DomainProblem('invalid-code', "Unit code '{$u['code']}' is not valid");
            }
            if (isset($unitCodes[mb_strtoupper($uc)])) {
                throw new DomainProblem('duplicate-code', "Unit code {$u['code']} appears twice", ['code' => $u['code']]);
            }
            $unitCodes[mb_strtoupper($uc)] = true;
            if (trim($u['title']['ar'] ?? '') === '') {
                throw new DomainProblem('title-required', "Unit {$u['code']} needs an Arabic title");
            }
            foreach ($u['lessons'] as $l) {
                $lc = trim($l['code']);
                if (preg_match($code, $lc) !== 1) {
                    throw new DomainProblem('invalid-code', "Lesson code '{$l['code']}' is not valid");
                }
                if (isset($lessonCodes[mb_strtoupper($lc)])) {
                    throw new DomainProblem('duplicate-code', "Lesson code {$l['code']} appears twice", ['code' => $l['code']]);
                }
                $lessonCodes[mb_strtoupper($lc)] = true;
                if (trim($l['title']['ar'] ?? '') === '') {
                    throw new DomainProblem('title-required', "Lesson {$l['code']} needs an Arabic title");
                }
                if ($l['plannedPeriods'] !== null && ($l['plannedPeriods'] < 1 || $l['plannedPeriods'] > 100)) {
                    throw new DomainProblem('invalid-periods', 'Planned periods must be 1–100');
                }
                $objectiveCodes = [];
                foreach ($l['objectives'] as $o) {
                    $oc = mb_strtoupper(trim($o['code']));
                    if ($oc === '' || isset($objectiveCodes[$oc])) {
                        throw new DomainProblem('duplicate-code', "Objective code {$o['code']} is empty or repeated in lesson {$l['code']}");
                    }
                    $objectiveCodes[$oc] = true;
                }
            }
        }
    }

    /**
     * The tree of a syllabus, units and lessons by ordinal, objectives by code.
     *
     * @return list<array<string, mixed>>
     */
    public function tree(string $syllabusId): array
    {
        $lessons = SyllabusLesson::query()->where('syllabus_id', $syllabusId)->orderBy('ordinal')->orderBy('id')->get();
        $objectives = $lessons->isEmpty() ? collect() : LearningObjective::query()->whereIn('lesson_id', $lessons->pluck('id')->all())->orderBy('code')->get()->groupBy('lesson_id');
        $byUnit = $lessons->groupBy('unit_id');

        return array_values(SyllabusUnit::query()->where('syllabus_id', $syllabusId)->orderBy('ordinal')->orderBy('id')->get()->map(static fn (SyllabusUnit $u): array => [
            'id' => $u->id, 'code' => $u->code, 'title' => Binding::show($u->title), 'ordinal' => $u->ordinal,
            'lessons' => array_values(($byUnit[$u->id] ?? collect())->map(static fn (SyllabusLesson $l): array => [
                'id' => $l->id, 'code' => $l->code, 'title' => Binding::show($l->title), 'ordinal' => $l->ordinal, 'plannedPeriods' => $l->planned_periods,
                'objectives' => array_values(($objectives[$l->id] ?? collect())->map(static fn (LearningObjective $o): array => [
                    'id' => $o->id, 'code' => $o->code, 'text' => Binding::show($o->text), 'bloomLevel' => $o->bloom_level,
                ])->all()),
            ])->all()),
        ])->all());
    }

    /** @return array<string, SyllabusLesson> */
    public function lessonsOf(string $syllabusId): array
    {
        return SyllabusLesson::query()->where('syllabus_id', $syllabusId)->get()->keyBy('id')->all();
    }
}
