<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Http\Controllers;

use App\Modules\Curriculum\Assignments\AssignmentService;
use App\Modules\Curriculum\Models\ElectiveGroup;
use App\Modules\Curriculum\Models\TeachingAssignment;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Teaching assignments and elective groups (Kotlin `CurriculumController`). */
final readonly class AssignmentsController
{
    public function __construct(private AssignmentService $service, private PeopleApi $people) {}

    /** @return list<array<string, mixed>> */
    public function index(Request $request): array
    {
        return $this->views($this->service->list(
            Binding::optionalUuid($request->query('academicYearId')), Binding::optionalUuid($request->query('teacherId')),
            Binding::optionalUuid($request->query('classId')), Binding::optionalDate($request->query('asOf')),
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $a = $this->service->create([
            'academicYearId' => Binding::uuid($b['academicYearId'] ?? null), 'teacherId' => Binding::uuid($b['teacherId'] ?? null),
            'subjectId' => Binding::uuid($b['subjectId'] ?? null), 'classSectionId' => Binding::optionalUuid($b['classSectionId'] ?? null),
            'electiveGroupId' => Binding::optionalUuid($b['electiveGroupId'] ?? null),
            'role' => ($b['role'] ?? null) === null ? 'PRIMARY' : Binding::enum($b['role'], AssignmentService::ROLES),
            'validFrom' => Binding::date($b['validFrom'] ?? null), 'validTo' => Binding::optionalDate($b['validTo'] ?? null),
        ]);

        return response()->json($this->views([$a])[0], 201);
    }

    /** @return array<string, mixed> */
    public function reassign(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());

        return $this->views([$this->service->reassign(Binding::uuid($id), Binding::uuid($b['newTeacherId'] ?? null), Binding::date($b['effectiveFrom'] ?? null))])[0];
    }

    /** @return list<StudentSummary> */
    public function roster(Request $request, string $id): array
    {
        $list = $this->people->studentSummaries($this->service->rosterIds(Binding::uuid($id), Binding::optionalDate($request->query('asOf')) ?? AssignmentService::today()));
        usort($list, static fn (StudentSummary $a, StudentSummary $b): int => strcmp($a->fullName['ar'] ?? '', $b->fullName['ar'] ?? ''));

        return $list;
    }

    /** @return list<array<string, mixed>> */
    public function groups(Request $request): array
    {
        return array_map(static fn (array $g): array => self::group($g[0], $g[1]), $this->service->listGroups(Binding::optionalUuid($request->query('academicYearId'))));
    }

    public function createGroup(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $ids = ($b['studentIds'] ?? null) === null ? [] : array_map(Binding::uuid(...), Binding::list($b['studentIds']));
        [$g, $members] = $this->service->createGroup(
            Binding::uuid($b['academicYearId'] ?? null), Binding::uuid($b['subjectId'] ?? null), Binding::store(Binding::text($b['name'] ?? null)),
            Binding::optionalInt($b['weeklyPeriods'] ?? null), $ids,
        );

        return response()->json(self::group($g, $members), 201);
    }

    /**
     * @param  list<string>  $members
     * @return array<string, mixed>
     */
    private static function group(ElectiveGroup $g, array $members): array
    {
        return [
            'id' => $g->id, 'academicYearId' => $g->academic_year_id, 'subjectId' => $g->subject_id, 'name' => Binding::show($g->name),
            'weeklyPeriods' => $g->weekly_periods, 'studentIds' => $members,
        ];
    }

    /**
     * @param  list<TeachingAssignment>  $list
     * @return list<array<string, mixed>>
     */
    private function views(array $list): array
    {
        [$teachers, $subjects, $classes] = $this->service->names($list);

        return array_map(static fn (TeachingAssignment $a): array => [
            'id' => $a->id, 'academicYearId' => $a->academic_year_id, 'teacherId' => $a->teacher_id, 'subjectId' => $a->subject_id,
            'classSectionId' => $a->class_section_id, 'electiveGroupId' => $a->elective_group_id, 'role' => $a->role,
            'validFrom' => $a->valid_from->toDateString(), 'validTo' => $a->valid_to?->toDateString(),
            'teacherName' => Binding::show($teachers[$a->teacher_id] ?? null), 'subjectName' => Binding::show($subjects[$a->subject_id] ?? null),
            'className' => Binding::show($classes[$a->class_section_id ?? $a->elective_group_id ?? ''] ?? null),
        ], $list);
    }
}
