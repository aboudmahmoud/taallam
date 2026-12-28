<?php

declare(strict_types=1);

namespace App\Modules\People\Admissions;

use App\Modules\Academic\AcademicApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\People\Models\AdmissionStage;
use App\Modules\People\Models\Application;
use App\Modules\People\Models\Interview;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\People\Students\StudentRecords;
use App\Modules\People\Students\StudentService;
use App\Modules\People\Support\CodeSequences;
use App\Modules\People\Support\NationalIds;
use App\Modules\People\Support\Phones;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * R2.5 admissions pipeline with configurable stages (Kotlin `AdmissionsService`; default:
 * application → interview → accepted → enrolled, plus rejected). The applicant and guardian are
 * stored as AES-GCM encrypted JSON in the Kotlin (Jackson) shape, so either side reads them.
 *
 * @phpstan-type Applicant array{branchId: string, fullName: array{ar: string, en: string|null}, birthDate: string, gender: string, nationalId: string|null, nationality: string|null, religion: string|null, address: string|null}
 * @phpstan-type GuardianData array{fullName: array{ar: string, en: string|null}, phone: string, email: string|null, nationalId: string|null, occupation: string|null}
 * @phpstan-type ApplicationDetail array{application: Application, applicant: Applicant, guardian: GuardianData, interviews: list<Interview>}
 */
final readonly class AdmissionsService
{
    public const string APPLICATION = 'application';

    public const string INTERVIEW = 'interview';

    public const string ACCEPTED = 'accepted';

    public const string ENROLLED = 'enrolled';

    public const string REJECTED = 'rejected';

    public function __construct(
        private StudentService $students,
        private StudentRecords $records,
        private AcademicApi $academic,
        private TenancyApi $tenancy,
        private FilesApi $files,
        private CodeSequences $sequences,
        private NationalIds $nids,
        private FieldEncryptor $enc,
        private ScopeResolver $scope,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /** @return list<AdmissionStage> by ordinal; the default pipeline is created on first use */
    public function listStages(): array
    {
        $existing = array_values(AdmissionStage::query()->orderBy('ordinal')->get()->all());
        if ($existing !== []) {
            return $existing;
        }

        return TenantDB::transaction(static function (): array {
            $out = [];
            foreach ([
                [self::APPLICATION, 'طلب جديد', 'Application', false],
                [self::INTERVIEW, 'مقابلة', 'Interview', false],
                [self::ACCEPTED, 'مقبول', 'Accepted', false],
                [self::ENROLLED, 'مُسجَّل', 'Enrolled', true],
                [self::REJECTED, 'مرفوض', 'Rejected', true],
            ] as $i => [$key, $ar, $en, $terminal]) {
                $out[] = AdmissionStage::query()->create(['stage_key' => $key, 'name' => ['ar' => $ar, 'en' => $en], 'ordinal' => $i + 1, 'terminal' => $terminal]);
            }

            return $out;
        });
    }

    /** @return array{items: list<ApplicationDetail>, nextCursor: string|null} newest first; the cursor is an application number */
    public function list(?string $stageId, ?string $cursor, int $limit): array
    {
        $visible = $this->scope->branches();
        $query = Application::query()->latest('submitted_at')->orderByDesc('id');
        if ($stageId !== null) {
            $query->where('stage_id', $stageId);
        }
        $all = array_values(array_filter($query->get()->all(), static fn (Application $a): bool => $visible === null || in_array($a->branch_id, $visible, true)));
        $start = 0;
        if ($cursor !== null) {
            $start = count($all);
            foreach ($all as $i => $a) {
                if ($a->number === $cursor) {
                    $start = $i + 1;
                    break;
                }
            }
        }
        $page = array_slice($all, $start, max(1, min(200, $limit)));

        return [
            'items' => array_map($this->detail(...), $page),
            'nextCursor' => $start + count($page) < count($all) && $page !== [] ? $page[count($page) - 1]->number : null,
        ];
    }

    /**
     * @param  Applicant  $applicant
     * @param  GuardianData  $guardian
     * @param  list<string>|null  $documentFileIds
     * @return ApplicationDetail
     */
    public function submit(array $applicant, array $guardian, string $yearId, string $gradeId, ?string $previousSchool, ?array $documentFileIds): array
    {
        return TenantDB::transaction(function () use ($applicant, $guardian, $yearId, $gradeId, $previousSchool, $documentFileIds): array {
            if (! in_array($applicant['branchId'], $this->tenancy->branchIds(), true)) {
                throw new NotFoundProblem('Branch', $applicant['branchId']);
            }
            $this->scope->requireBranch($applicant['branchId']);
            $year = $this->academic->year($yearId) ?? throw new NotFoundProblem('AcademicYear', $yearId);
            if ($year->branchId !== $applicant['branchId']) {
                throw new DomainProblem('branch-mismatch', 'The academic year belongs to another branch');
            }
            if ($year->status === 'CLOSED') {
                throw new ConflictProblem('year-closed', 'Applications for a closed year are not accepted');
            }
            $grade = $this->academic->gradeNode($gradeId) ?? throw new NotFoundProblem('StructureNode', $gradeId);
            if ($grade->branchId !== $applicant['branchId']) {
                throw new DomainProblem('branch-mismatch', 'The grade belongs to another branch');
            }
            if (trim($applicant['fullName']['ar']) === '') {
                throw new DomainProblem('name-required', "The applicant's Arabic name is required");
            }
            $nid = $this->nids->normalize($applicant['nationalId']);
            $phone = Phones::require($guardian['phone'], 'guardian phone');
            if (trim($guardian['fullName']['ar']) === '') {
                throw new DomainProblem('name-required', "The guardian's Arabic name is required");
            }
            foreach ($documentFileIds ?? [] as $fileId) {
                $this->files->requireOwnReadyFile($fileId, FilePurpose::Document);
            }
            $first = $this->listStages()[0];
            $number = $this->sequences->generate('application', 'APP-{YY}-{SEQ:5}', '', CarbonImmutable::now('UTC'));
            $a = Application::query()->create([
                'number' => $number, 'branch_id' => $applicant['branchId'], 'academic_year_id' => $yearId, 'target_grade_node_id' => $gradeId,
                'applicant_enc' => $this->enc->encrypt(self::json([...$applicant, 'nationalId' => $nid])), 'applicant_name' => self::stored($applicant['fullName']),
                'guardian_enc' => $this->enc->encrypt(self::json([...$guardian, 'phone' => $phone])), 'guardian_phone' => $phone,
                'previous_school' => $previousSchool === null ? null : trim($previousSchool), 'document_file_ids' => $documentFileIds,
                'stage_id' => $first->id, 'status' => 'OPEN', 'submitted_at' => Instant::now(),
            ]);
            $this->event($a->id, null, $first->id, 'submitted');
            $this->audit->record('admissions.application.submit', 'Application', $a->id, after: ['number' => $number]);

            return $this->detail($a);
        });
    }

    /** @return ApplicationDetail */
    public function transition(string $id, string $toStageId, ?string $note): array
    {
        return TenantDB::transaction(function () use ($id, $toStageId, $note): array {
            $a = $this->load($id);
            if (in_array($a->status, ['ENROLLED', 'WITHDRAWN'], true)) {
                throw new ConflictProblem('application-closed', 'The application is closed');
            }
            $to = null;
            foreach ($this->listStages() as $stage) {
                if ($stage->id === $toStageId) {
                    $to = $stage;
                }
            }
            if ($to === null) {
                throw new NotFoundProblem('AdmissionStage', $toStageId);
            }
            if ($to->stage_key === self::ENROLLED) {
                throw new DomainProblem('use-enroll', 'Use the enroll action to complete an admission');
            }
            if ($to->id === $a->stage_id) {
                return $this->detail($a);
            }
            $from = $a->stage_id;
            $a->stage_id = $to->id;
            $a->status = match ($to->stage_key) {
                self::REJECTED => 'REJECTED',
                self::ACCEPTED => 'ACCEPTED',
                default => 'OPEN',
            };
            $a->save();
            $this->event($a->id, $from, $to->id, $note);
            $this->audit->record('admissions.application.transition', 'Application', $a->id, after: ['to' => $to->stage_key]);

            return $this->detail($a);
        });
    }

    public function scheduleInterview(string $id, CarbonImmutable $at, string $interviewerId, ?string $notes): Interview
    {
        return TenantDB::transaction(function () use ($id, $at, $interviewerId, $notes): Interview {
            $a = $this->load($id);
            if (! in_array($a->status, ['OPEN', 'ACCEPTED'], true)) {
                throw new ConflictProblem('application-closed', 'The application is closed');
            }
            $interviewer = Staff::query()->find($interviewerId) ?? throw new NotFoundProblem('Staff', $interviewerId);
            if ($interviewer->branch_id !== $a->branch_id) {
                throw new DomainProblem('branch-mismatch', 'The interviewer works in another branch');
            }
            if ($at->isBefore(CarbonImmutable::now('UTC')->subSeconds(3600))) {
                throw new DomainProblem('in-past', 'Interviews cannot be scheduled in the past');
            }
            $i = Interview::query()->create([
                'application_id' => $a->id, 'at' => $at, 'interviewer_id' => $interviewerId, 'result' => 'PENDING', 'notes' => $notes === null ? null : trim($notes),
            ]);
            foreach ($this->listStages() as $s) {
                if ($s->stage_key === self::INTERVIEW && $a->stage_id !== $s->id && $a->status === 'OPEN') {
                    $this->event($a->id, $a->stage_id, $s->id, 'interview scheduled');
                    $a->stage_id = $s->id;
                    $a->save();
                }
            }

            return $i;
        });
    }

    /** Creates the student, links the guardian (de-duplicated by phone) and enrols into the class. */
    public function enroll(string $id, string $classId, ?string $feeStructureId, ?string $installmentPlanId): Student
    {
        return TenantDB::transaction(function () use ($id, $classId, $feeStructureId, $installmentPlanId): Student {
            $a = $this->load($id);
            if ($a->status !== 'ACCEPTED') {
                throw new ConflictProblem('not-accepted', 'Only accepted applications can be enrolled');
            }
            $c = $this->academic->classInfo($classId) ?? throw new NotFoundProblem('ClassSection', $classId);
            if ($c->academicYearId !== $a->academic_year_id || $c->gradeNodeId !== $a->target_grade_node_id) {
                throw new DomainProblem('class-mismatch', 'The class is not in the applied grade and year');
            }
            $applicant = $this->applicant($a);
            $guardian = $this->guardian($a);
            $student = $this->students->newStudent([
                'branchId' => $a->branch_id, 'fullName' => self::stored($applicant['fullName']), 'birthDate' => CarbonImmutable::parse($applicant['birthDate'], 'UTC')->startOfDay(),
                'gender' => $applicant['gender'], 'nationalId' => $applicant['nationalId'], 'nationality' => $applicant['nationality'],
                'religion' => $applicant['religion'], 'photoFileId' => null, 'address' => $applicant['address'],
            ]);
            $this->students->link($student->id, [
                'guardianId' => null, 'guardian' => [...$guardian, 'fullName' => self::stored($guardian['fullName'])], 'relation' => 'LEGAL_GUARDIAN',
                'isPrimary' => true, 'financiallyResponsible' => true, 'canPickup' => true, 'canView' => true,
            ]);
            $year = $this->academic->year($a->academic_year_id) ?? throw new NotFoundProblem('AcademicYear', $a->academic_year_id);
            $today = CarbonImmutable::now('UTC')->startOfDay();
            $this->students->enroll($student->id, $a->academic_year_id, $classId, $today->isBefore($year->startsOn) ? $year->startsOn : $today, $feeStructureId, $installmentPlanId);
            $a->student_id = $student->id;
            $a->status = 'ENROLLED';
            $enrolled = array_values(array_filter($this->listStages(), static fn (AdmissionStage $s): bool => $s->stage_key === self::ENROLLED))[0]
                ?? throw new NotFoundProblem('AdmissionStage', self::ENROLLED);
            $this->event($a->id, $a->stage_id, $enrolled->id, 'enrolled');
            $a->stage_id = $enrolled->id;
            foreach ($a->document_file_ids ?? [] as $fileId) {
                $this->records->attach($student->id, 'OTHER', $fileId);
            }
            $a->save();
            $this->audit->record('admissions.application.enroll', 'Application', $a->id, after: ['studentId' => $student->id]);

            return $student->refresh();
        });
    }

    private function load(string $id): Application
    {
        $a = Application::query()->find($id) ?? throw new NotFoundProblem('Application', $id);
        $visible = $this->scope->branches();
        if ($visible !== null && ! in_array($a->branch_id, $visible, true)) {
            throw new NotFoundProblem('Application', $id);
        }

        return $a;
    }

    /** @return ApplicationDetail */
    private function detail(Application $a): array
    {
        return [
            'application' => $a, 'applicant' => $this->applicant($a), 'guardian' => $this->guardian($a),
            'interviews' => array_values(Interview::query()->where('application_id', $a->id)->orderBy('at')->get()->all()),
        ];
    }

    /** @return Applicant */
    private function applicant(Application $a): array
    {
        /** @var Applicant */
        return json_decode((string) $this->enc->decrypt($a->applicant_enc), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return GuardianData */
    private function guardian(Application $a): array
    {
        /** @var GuardianData */
        return json_decode((string) $this->enc->decrypt($a->guardian_enc), true, flags: JSON_THROW_ON_ERROR);
    }

    private function event(string $applicationId, ?string $from, string $to, ?string $note): void
    {
        TenantDB::insert('people_application_event', [
            'id' => (string) Str::uuid7(), 'application_id' => $applicationId, 'from_stage' => $from, 'to_stage' => $to, 'note' => $note,
            'actor_id' => $this->context->require()->userId, 'at' => Instant::toDb(Instant::now()),
        ]);
    }

    /**
     * Jackson's compact form of the stored DTOs.
     *
     * @param  array<string, mixed>  $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array{ar: string, en?: string|null}  $text
     * @return array<string, string>
     */
    private static function stored(array $text): array
    {
        return array_filter(['ar' => $text['ar'], 'en' => $text['en'] ?? null], static fn (?string $v): bool => $v !== null);
    }
}
