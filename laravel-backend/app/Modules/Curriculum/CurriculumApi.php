<?php

declare(strict_types=1);

namespace App\Modules\Curriculum;

use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\Api\CoverageInfo;
use App\Modules\Curriculum\Api\ElectiveGroupInfo;
use App\Modules\Curriculum\Api\ObjectiveInfo;
use App\Modules\Curriculum\Api\SyllabusCodes;
use App\Modules\Curriculum\Api\SyllabusNodeInfo;
use App\Modules\Curriculum\Assignments\AssignmentService;
use App\Modules\Curriculum\Models\ElectiveGroup;
use App\Modules\Curriculum\Models\ElectiveMember;
use App\Modules\Curriculum\Models\LearningObjective;
use App\Modules\Curriculum\Models\Syllabus;
use App\Modules\Curriculum\Models\SyllabusLesson;
use App\Modules\Curriculum\Models\SyllabusUnit;
use App\Modules\Curriculum\Models\TeachingAssignment;
use App\Modules\Curriculum\Teaching\PlanService;
use Carbon\CarbonImmutable;

/** Public interface of the curriculum module (Kotlin `CurriculumApi`, M4/M5) for scheduling, attendance, homework and grading. */
final readonly class CurriculumApi
{
    public function __construct(private AssignmentService $assignments, private PlanService $plans) {}

    /**
     * Assignments active on `$day`, optionally of one teacher.
     *
     * @return list<AssignmentInfo>
     */
    public function activeAssignments(CarbonImmutable $day, ?string $teacherId = null): array
    {
        return array_map(self::info(...), $this->assignments->activeOf($teacherId, $day));
    }

    public function assignment(string $id): ?AssignmentInfo
    {
        $a = TeachingAssignment::query()->find($id);

        return $a === null ? null : self::info($a);
    }

    /**
     * Every assignment a teacher has or had, past ones included.
     *
     * @return list<string>
     */
    public function assignmentIdsOf(string $teacherId): array
    {
        return array_values(array_map(strval(...), TeachingAssignment::query()->where('teacher_id', $teacherId)->pluck('id')->all()));
    }

    /**
     * Student ids taught by an assignment on `$day` (class roster or elective members).
     *
     * @return list<string>
     */
    public function roster(string $assignmentId, CarbonImmutable $day): array
    {
        $a = TeachingAssignment::query()->find($assignmentId);

        return $a === null ? [] : $this->assignments->rosterOf($a, $day);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ElectiveGroupInfo>
     */
    public function electiveGroups(array $ids): array
    {
        $out = [];
        if ($ids !== []) {
            foreach (ElectiveGroup::query()->whereIn('id', array_values(array_unique($ids)))->get() as $g) {
                $out[$g->id] = new ElectiveGroupInfo($g->id, $g->academic_year_id, $g->subject_id, $g->name);
            }
        }

        return $out;
    }

    /**
     * Members of each elective group on `$day`.
     *
     * @param  list<string>  $groupIds
     * @return array<string, list<string>>
     */
    public function electiveMembers(array $groupIds, CarbonImmutable $day): array
    {
        return $this->assignments->electiveMembers($groupIds, $day);
    }

    /**
     * Elective groups each student belongs to on `$day`.
     *
     * @param  list<string>  $studentIds
     * @return array<string, list<string>>
     */
    public function electiveGroupsOfStudents(array $studentIds, CarbonImmutable $day): array
    {
        $out = [];
        if ($studentIds !== []) {
            foreach (ElectiveMember::query()->whereIn('student_id', array_values(array_unique($studentIds)))->orderBy('id')->get() as $m) {
                if ($m->activeOn($day)) {
                    $out[$m->student_id][] = $m->elective_group_id;
                }
            }
        }

        return array_map(static fn (array $g): array => array_values(array_unique($g)), $out);
    }

    /**
     * Syllabus lessons by id (deleted lessons and lessons of deleted syllabi are skipped).
     *
     * @param  list<string>  $ids
     * @return array<string, SyllabusNodeInfo>
     */
    public function lessons(array $ids): array
    {
        $list = $ids === [] ? [] : SyllabusLesson::query()->whereIn('id', array_values(array_unique($ids)))->get()->all();
        $owners = self::syllabi(array_values(array_map(static fn (SyllabusLesson $l): string => $l->syllabus_id, $list)));
        $out = [];
        foreach ($list as $l) {
            if (($s = $owners[$l->syllabus_id] ?? null) !== null) {
                $out[$l->id] = new SyllabusNodeInfo($l->id, $s->id, $l->unit_id, $s->subject_id, $s->grade_node_id, $l->code, $l->title);
            }
        }

        return $out;
    }

    /**
     * Syllabus units by id; {@see SyllabusNodeInfo::$unitId} equals the id.
     *
     * @param  list<string>  $ids
     * @return array<string, SyllabusNodeInfo>
     */
    public function units(array $ids): array
    {
        $list = $ids === [] ? [] : SyllabusUnit::query()->whereIn('id', array_values(array_unique($ids)))->get()->all();
        $owners = self::syllabi(array_values(array_map(static fn (SyllabusUnit $u): string => $u->syllabus_id, $list)));
        $out = [];
        foreach ($list as $u) {
            if (($s = $owners[$u->syllabus_id] ?? null) !== null) {
                $out[$u->id] = new SyllabusNodeInfo($u->id, $s->id, $u->id, $s->subject_id, $s->grade_node_id, $u->code, $u->title);
            }
        }

        return $out;
    }

    /**
     * Units and lessons of a subject by code, from its syllabi (only the grade's when given; the newest syllabus wins when a
     * code repeats across years). For imports that name syllabus nodes by code.
     */
    public function syllabusNodesByCode(string $subjectId, ?string $gradeNodeId): SyllabusCodes
    {
        $q = Syllabus::query()->where('subject_id', $subjectId)->oldest()->orderBy('id');
        if ($gradeNodeId !== null) {
            $q->where('grade_node_id', $gradeNodeId);
        }
        $units = [];
        $lessons = [];
        foreach ($q->get() as $s) {
            foreach (SyllabusUnit::query()->where('syllabus_id', $s->id)->orderBy('id')->get() as $u) {
                $units[$u->code] = new SyllabusNodeInfo($u->id, $s->id, $u->id, $s->subject_id, $s->grade_node_id, $u->code, $u->title);
            }
            foreach (SyllabusLesson::query()->where('syllabus_id', $s->id)->orderBy('id')->get() as $l) {
                $lessons[$l->code] = new SyllabusNodeInfo($l->id, $s->id, $l->unit_id, $s->subject_id, $s->grade_node_id, $l->code, $l->title);
            }
        }

        return new SyllabusCodes($units, $lessons);
    }

    /**
     * Learning objectives with their lesson (analytics labels mastery by objective).
     *
     * @param  list<string>  $ids
     * @return array<string, ObjectiveInfo>
     */
    public function objectives(array $ids): array
    {
        $out = [];
        if ($ids !== []) {
            foreach (LearningObjective::query()->whereIn('id', array_values(array_unique($ids)))->get() as $o) {
                $out[$o->id] = new ObjectiveInfo($o->id, $o->lesson_id, $o->code, $o->text);
            }
        }

        return $out;
    }

    /**
     * Learning objectives of a lesson, in code order.
     *
     * @return list<ObjectiveInfo>
     */
    public function objectivesOfLesson(string $lessonId): array
    {
        return array_values(LearningObjective::query()->where('lesson_id', $lessonId)->orderBy('code')->get()
            ->map(static fn (LearningObjective $o): ObjectiveInfo => new ObjectiveInfo($o->id, $o->lesson_id, $o->code, $o->text))->all());
    }

    /**
     * Coverage of a teacher's plans as the caller may see them (Kotlin `CurriculumCoverage`; analytics, teacher evaluation).
     *
     * @return list<CoverageInfo>
     */
    public function coverageOf(string $teacherId, CarbonImmutable $asOf): array
    {
        return array_map(static fn (array $r): CoverageInfo => new CoverageInfo(
            $r['classSectionId'], $r['subjectId'], $r['teacherId'], $r['plannedToDate'], $r['taughtToDate'], $r['totalLessons'], $r['status'],
        ), $this->plans->coverage(null, $teacherId, null, $asOf));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Syllabus>
     */
    private static function syllabi(array $ids): array
    {
        return $ids === [] ? [] : Syllabus::query()->whereIn('id', array_values(array_unique($ids)))->get()->keyBy('id')->all();
    }

    private static function info(TeachingAssignment $a): AssignmentInfo
    {
        return new AssignmentInfo($a->id, $a->academic_year_id, $a->teacher_id, $a->subject_id, $a->class_section_id, $a->elective_group_id, $a->role, $a->valid_from, $a->valid_to);
    }
}
