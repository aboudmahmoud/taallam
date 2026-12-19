<?php

declare(strict_types=1);

namespace App\Modules\Curriculum;

use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\Api\ElectiveGroupInfo;
use App\Modules\Curriculum\Assignments\AssignmentService;
use App\Modules\Curriculum\Models\ElectiveGroup;
use App\Modules\Curriculum\Models\ElectiveMember;
use App\Modules\Curriculum\Models\TeachingAssignment;
use Carbon\CarbonImmutable;

/** Public interface of the curriculum module (Kotlin `CurriculumApi`, M4/M5) for scheduling, attendance, homework and grading. */
final readonly class CurriculumApi
{
    public function __construct(private AssignmentService $assignments) {}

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

    private static function info(TeachingAssignment $a): AssignmentInfo
    {
        return new AssignmentInfo($a->id, $a->academic_year_id, $a->teacher_id, $a->subject_id, $a->class_section_id, $a->elective_group_id, $a->role, $a->valid_from, $a->valid_to);
    }
}
