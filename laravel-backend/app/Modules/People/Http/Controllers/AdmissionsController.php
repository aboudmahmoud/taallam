<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Controllers;

use App\Modules\People\Admissions\AdmissionsService;
use App\Modules\People\Models\AdmissionStage;
use App\Modules\People\Models\Interview;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Admissions pipeline (Kotlin `AdmissionsController`).
 *
 * @phpstan-import-type ApplicationDetail from AdmissionsService
 */
final readonly class AdmissionsController
{
    public function __construct(private AdmissionsService $service, private StudentsController $students) {}

    /** @return list<array<string, mixed>> */
    public function stages(): array
    {
        return array_map(static fn (AdmissionStage $s): array => [
            'id' => $s->id, 'key' => $s->stage_key, 'name' => Binding::show($s->name), 'ordinal' => $s->ordinal, 'terminal' => $s->terminal,
        ], $this->service->listStages());
    }

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function index(Request $request): array
    {
        $limit = $request->query('limit');
        $page = $this->service->list(
            Binding::optionalUuid($request->query('stageId')), Binding::optionalString($request->query('cursor')),
            is_string($limit) && preg_match('/^-?\d+$/', $limit) === 1 ? (int) $limit : (Binding::optionalInt($limit) ?? 50),
        );

        return ['items' => array_map(self::view(...), $page['items']), 'nextCursor' => $page['nextCursor']];
    }

    public function store(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $branchId = Binding::uuid($b['branchId'] ?? null);
        $yearId = Binding::uuid($b['academicYearId'] ?? null);
        $gradeId = Binding::uuid($b['targetGradeNodeId'] ?? null);
        $a = StudentsController::studentFields(Binding::object($b['applicant'] ?? null));
        $g = StudentsController::guardianInput(Binding::object($b['guardian'] ?? null));
        $docs = ($b['documentFileIds'] ?? null) === null ? null : array_map(Binding::uuid(...), Binding::list($b['documentFileIds']));
        if ($a['branchId'] !== $branchId) {
            throw new DomainProblem('branch-mismatch', 'applicant.branchId must equal branchId');
        }
        $detail = $this->service->submit(
            [
                'branchId' => $branchId, 'fullName' => self::text($a['fullName']), 'birthDate' => $a['birthDate']->toDateString(), 'gender' => $a['gender'],
                'nationalId' => $a['nationalId'], 'nationality' => $a['nationality'], 'religion' => $a['religion'], 'address' => $a['address'],
            ],
            [...$g, 'fullName' => self::text($g['fullName'])],
            $yearId, $gradeId, Binding::optionalString($b['previousSchool'] ?? null), $docs,
        );

        return response()->json(self::view($detail), 201);
    }

    /** @return array<string, mixed> */
    public function transition(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());

        return self::view($this->service->transition(strtolower($id), Binding::uuid($b['toStageId'] ?? null), Binding::optionalString($b['note'] ?? null)));
    }

    public function interview(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        $i = $this->service->scheduleInterview(strtolower($id), self::instant($b['at'] ?? null), Binding::uuid($b['interviewerId'] ?? null), Binding::optionalString($b['notes'] ?? null));

        return response()->json(self::interviewView($i), 201);
    }

    /** @return array<string, mixed> the enrolled student */
    public function enroll(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());
        $s = $this->service->enroll(
            strtolower($id), Binding::uuid($b['classSectionId'] ?? null), Binding::optionalUuid($b['feeStructureId'] ?? null), Binding::optionalUuid($b['installmentPlanId'] ?? null),
        );

        return $this->students->show($s->id);
    }

    /**
     * @param  ApplicationDetail  $d
     * @return array<string, mixed> contract `Application`
     */
    private static function view(array $d): array
    {
        $a = $d['application'];
        $ap = $d['applicant'];
        $g = $d['guardian'];

        return [
            'id' => $a->id, 'number' => $a->number, 'branchId' => $a->branch_id, 'academicYearId' => $a->academic_year_id, 'targetGradeNodeId' => $a->target_grade_node_id,
            'applicant' => [
                'branchId' => $ap['branchId'], 'fullName' => self::text($ap['fullName']), 'birthDate' => $ap['birthDate'], 'gender' => $ap['gender'], 'nationalId' => null,
                'nationality' => $ap['nationality'] ?? null, 'religion' => $ap['religion'] ?? null, 'photoFileId' => null, 'address' => $ap['address'] ?? null,
            ],
            'guardian' => [
                'id' => null, 'fullName' => self::text($g['fullName']), 'phone' => $g['phone'], 'email' => $g['email'] ?? null, 'nationalId' => null,
                'occupation' => $g['occupation'] ?? null, 'userId' => null,
            ],
            'previousSchool' => $a->previous_school, 'documentFileIds' => $a->document_file_ids, 'stageId' => $a->stage_id, 'status' => $a->status,
            'studentId' => $a->student_id, 'interviews' => array_map(self::interviewView(...), $d['interviews']), 'submittedAt' => Instant::toJson($a->submitted_at),
        ];
    }

    /** @return array<string, mixed> */
    private static function interviewView(Interview $i): array
    {
        return ['id' => $i->id, 'at' => Instant::toJson($i->at), 'interviewerId' => $i->interviewer_id, 'result' => $i->result, 'notes' => $i->notes];
    }

    /**
     * @param  array<string, string|null>  $t
     * @return array{ar: string, en: string|null}
     */
    private static function text(array $t): array
    {
        return ['ar' => (string) ($t['ar'] ?? ''), 'en' => $t['en'] ?? null];
    }

    /** ISO-8601 instant with an offset or Z (Jackson `Instant`). */
    private static function instant(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            throw new MalformedBodyProblem;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            throw new MalformedBodyProblem;
        }
    }
}
