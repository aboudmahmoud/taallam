<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Controllers;

use App\Modules\People\Api\StudentSummary;
use App\Modules\People\Models\Enrollment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\StudentGuardian;
use App\Modules\People\PeopleApi;
use App\Modules\People\Students\StudentService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Students, guardians, enrolments and rosters (Kotlin `StudentsController`). */
final readonly class StudentsController
{
    public function __construct(private StudentService $service, private PeopleApi $people, private TenantContext $context) {}

    /** @return array{items: list<StudentSummary>, nextCursor: string|null} */
    public function index(Request $request): array
    {
        $status = $request->query('status');

        return $this->service->list(
            Binding::optionalString($request->query('q')),
            Binding::optionalUuid($request->query('classId')),
            $status === null ? null : Binding::enum($status, StudentService::STATUSES),
            Binding::optionalString($request->query('cursor')),
            self::limit($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->view($this->service->create(self::studentInput($request))->id), 201);
    }

    /** @return array<string, mixed> */
    public function show(string $id): array
    {
        return $this->view(strtolower($id));
    }

    /** @return array<string, mixed> */
    public function update(Request $request, string $id): array
    {
        return $this->view($this->service->update(strtolower($id), self::studentInput($request), Versioning::expected($request))->id);
    }

    /** @return list<array<string, mixed>> */
    public function guardians(string $id): array
    {
        return array_map(static fn (array $p): array => self::link($p[0], $p[1]), $this->service->guardiansOf(strtolower($id)));
    }

    public function linkGuardian(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $g = ($b['guardian'] ?? null) === null ? null : self::guardianInput(Binding::object($b['guardian']));
        [$link, $guardian] = $this->service->link(strtolower($id), [
            'guardianId' => Binding::optionalUuid($b['guardianId'] ?? null), 'guardian' => $g,
            'relation' => Binding::enum($b['relation'] ?? null, StudentService::RELATIONS),
            'isPrimary' => Binding::optionalBool($b['isPrimary'] ?? null), 'financiallyResponsible' => Binding::optionalBool($b['financiallyResponsible'] ?? null),
            'canPickup' => Binding::optionalBool($b['canPickup'] ?? null), 'canView' => Binding::optionalBool($b['canView'] ?? null),
        ]);

        return response()->json(self::link($link, $guardian), 201);
    }

    /** @return list<array<string, mixed>> */
    public function enrollments(string $id): array
    {
        return array_map(self::enrollment(...), $this->service->enrollmentsOf(strtolower($id)));
    }

    public function enroll(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $e = $this->service->enroll(strtolower($id), Binding::uuid($b['academicYearId'] ?? null), Binding::uuid($b['classSectionId'] ?? null), Binding::date($b['enrolledOn'] ?? null));

        return response()->json(self::enrollment($e), 201);
    }

    /** @return array<string, mixed> */
    public function lifecycle(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());
        $s = $this->service->lifecycle(
            strtolower($id), Binding::enum($b['action'] ?? null, StudentService::LIFECYCLE_ACTIONS), Binding::date($b['effectiveOn'] ?? null),
            Binding::optionalUuid($b['targetClassId'] ?? null), Binding::optionalUuid($b['targetBranchId'] ?? null), Binding::optionalString($b['reason'] ?? null),
        );

        return $this->view($s->id);
    }

    /**
     * Class roster as of a date (defaults to today), from enrolment history.
     *
     * @return list<StudentSummary>
     */
    public function classStudents(Request $request, string $id): array
    {
        $id = strtolower($id);
        $asOf = Binding::optionalDate($request->query('asOf')) ?? StudentService::today();
        $visible = [];
        foreach ($this->people->rosters([$id], $asOf)[$id] ?? [] as $studentId) {
            try {
                $this->service->visible($studentId);
                $visible[] = $studentId;
            } catch (NotFoundProblem) {
                // out of the caller's scope
            }
        }
        $summaries = $this->service->summaries($visible);
        usort($summaries, static fn (StudentSummary $a, StudentSummary $b): int => strcmp($a->fullName['ar'] ?? '', $b->fullName['ar'] ?? ''));

        return $summaries;
    }

    /**
     * Parents: their viewable children; students: themselves.
     *
     * @return list<StudentSummary>
     */
    public function myChildren(): array
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::CHILDREN => $this->service->summaries(self::sorted($s->studentIds)),
            AccessScope::SELF => $s->personId === null ? [] : $this->service->summaries([$s->personId]),
            default => [],
        };
    }

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function listGuardians(Request $request): array
    {
        $page = $this->service->listGuardians(Binding::optionalString($request->query('q')), Binding::optionalString($request->query('cursor')), self::limit($request));

        return ['items' => array_map(self::guardian(...), $page['items']), 'nextCursor' => $page['nextCursor']];
    }

    public function createGuardian(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);

        return response()->json(self::guardian($this->service->createGuardian(self::guardianInput($b))), 201);
    }

    /** @return array<string, mixed> contract `Student` */
    private function view(string $id): array
    {
        $d = $this->service->detail($id);
        $s = $d['student'];

        return [
            'id' => $s->id, 'branchId' => $s->branch_id, 'studentCode' => $s->student_code, 'fullName' => Binding::show($s->full_name),
            'birthDate' => $s->birth_date->toDateString(), 'gender' => $s->gender, 'nationality' => $s->nationality, 'religion' => $s->religion,
            'photoFileId' => $s->photo_file_id, 'address' => $s->address, 'status' => $s->status, 'nationalIdMasked' => $this->service->nationalIdMasked($s),
            'currentEnrollment' => $d['current'] === null ? null : self::enrollment($d['current']),
            'guardians' => array_map(static fn (array $p): array => self::link($p[0], $p[1]), $d['guardians']),
            'siblings' => $d['siblings'], 'userId' => $s->user_id, 'version' => $s->currentVersion(),
        ];
    }

    /** @return array{branchId: string, fullName: array<string, string>, birthDate: CarbonImmutable, gender: string, nationalId: string|null, nationality: string|null, religion: string|null, photoFileId: string|null, address: string|null} */
    public static function studentInput(Request $request): array
    {
        return self::studentFields(Binding::object($request->json()->all()));
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array{branchId: string, fullName: array<string, string>, birthDate: CarbonImmutable, gender: string, nationalId: string|null, nationality: string|null, religion: string|null, photoFileId: string|null, address: string|null}
     */
    public static function studentFields(array $b): array
    {
        return [
            'branchId' => Binding::uuid($b['branchId'] ?? null), 'fullName' => Binding::store(Binding::text($b['fullName'] ?? null)),
            'birthDate' => Binding::date($b['birthDate'] ?? null), 'gender' => Binding::enum($b['gender'] ?? null, StudentService::GENDERS),
            'nationalId' => Binding::optionalString($b['nationalId'] ?? null), 'nationality' => Binding::optionalString($b['nationality'] ?? null),
            'religion' => Binding::optionalString($b['religion'] ?? null), 'photoFileId' => Binding::optionalUuid($b['photoFileId'] ?? null),
            'address' => Binding::optionalString($b['address'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array{fullName: array<string, string>, phone: string, email: string|null, nationalId: string|null, occupation: string|null}
     */
    public static function guardianInput(array $b): array
    {
        return [
            'fullName' => Binding::store(Binding::text($b['fullName'] ?? null)), 'phone' => Binding::string($b['phone'] ?? null),
            'email' => Binding::optionalString($b['email'] ?? null), 'nationalId' => Binding::optionalString($b['nationalId'] ?? null),
            'occupation' => Binding::optionalString($b['occupation'] ?? null),
        ];
    }

    /** @return array<string, mixed> contract `Guardian`; the national ID is write-only */
    public static function guardian(Guardian $g): array
    {
        return [
            'id' => $g->id, 'fullName' => Binding::show($g->full_name), 'phone' => $g->phone_e164, 'email' => $g->email,
            'nationalId' => null, 'occupation' => $g->occupation, 'userId' => $g->user_id,
        ];
    }

    /** @return array<string, mixed> contract `GuardianLink` */
    public static function link(StudentGuardian $l, Guardian $g): array
    {
        return [
            'guardianId' => $l->guardian_id, 'guardian' => self::guardian($g), 'relation' => $l->relation, 'isPrimary' => $l->is_primary,
            'financiallyResponsible' => $l->financially_responsible, 'canPickup' => $l->can_pickup, 'canView' => $l->can_view,
        ];
    }

    /** @return array<string, mixed> contract `Enrollment` */
    public static function enrollment(Enrollment $e): array
    {
        return [
            'id' => $e->id, 'academicYearId' => $e->academic_year_id, 'classSectionId' => $e->class_section_id, 'status' => $e->status,
            'enrolledOn' => $e->enrolled_on->toDateString(), 'leftOn' => $e->left_on?->toDateString(), 'reason' => $e->reason,
        ];
    }

    private static function limit(Request $request): int
    {
        return Binding::optionalInt(self::intQuery($request->query('limit'))) ?? 50;
    }

    private static function intQuery(mixed $raw): mixed
    {
        return is_string($raw) && preg_match('/^-?\d+$/', $raw) === 1 ? (int) $raw : $raw;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
