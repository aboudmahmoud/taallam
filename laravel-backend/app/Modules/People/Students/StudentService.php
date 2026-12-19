<?php

declare(strict_types=1);

namespace App\Modules\People\Students;

use App\Modules\Academic\AcademicApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\PersonType;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\IdentityApi;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\Events\StudentEnrolled;
use App\Modules\People\Events\StudentLeft;
use App\Modules\People\Models\Enrollment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\MedicalProfile;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentGuardian;
use App\Modules\People\Support\CodeSequences;
use App\Modules\People\Support\NationalIds;
use App\Modules\People\Support\Phones;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;

/**
 * Students, guardians, links and enrolments (Kotlin `StudentService`, R2.1–R2.7). Every read of
 * a single student goes through {@see visible()}: out-of-scope records are 404, never 403.
 */
final class StudentService
{
    /** @var array<string, array{pattern: string, branch: string}> tenant|branch → the code pattern and branch code (bulk imports ask for every row) */
    private array $codeParts = [];

    public const array STATUSES = ['APPLICANT', 'ACTIVE', 'WITHDRAWN', 'TRANSFERRED', 'GRADUATED', 'ALUMNI'];

    public const array GENDERS = ['MALE', 'FEMALE'];

    public const array RELATIONS = ['FATHER', 'MOTHER', 'GRANDPARENT', 'SIBLING', 'UNCLE', 'AUNT', 'LEGAL_GUARDIAN', 'OTHER'];

    public const array LIFECYCLE_ACTIONS = ['TRANSFER_CLASS', 'TRANSFER_BRANCH', 'TRANSFER_OUT', 'WITHDRAW', 'GRADUATE', 'REACTIVATE'];

    public function __construct(
        private readonly AcademicApi $academic,
        private readonly TenancyApi $tenancy,
        private readonly IdentityApi $identity,
        private readonly FilesApi $files,
        private readonly CodeSequences $sequences,
        private readonly NationalIds $nids,
        private readonly StudentScopes $scopes,
        private readonly ScopeResolver $dataScope,
        private readonly OutboxWriter $outbox,
        private readonly AuditTrail $audit,
        private readonly TenantContext $context,
    ) {}

    // ---- students ----

    /** @return array{items: list<StudentSummary>, nextCursor: string|null} */
    public function list(?string $q, ?string $classId, ?string $status, ?string $cursor, int $limit): array
    {
        $scope = $this->scopes->current();
        $empty = ['items' => [], 'nextCursor' => null];
        if ($scope->kind === StudentScope::NOTHING) {
            return $empty;
        }
        $query = TenantDB::table('people_student', 's')
            ->leftJoin('people_enrollment as e', static function ($j): void {
                $j->on('e.student_id', '=', 's.id')->on('e.tenant_id', '=', 's.tenant_id')->whereNull('e.left_on')->whereNull('e.deleted_at');
            })
            ->whereNull('s.deleted_at');
        if ($status !== null) {
            $query->where('s.status', $status);
        }
        if ($classId !== null) {
            $query->where('e.class_section_id', $classId);
        }
        $term = $q === null ? '' : trim($q);
        if ($term !== '') {
            $like = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term)).'%';
            $query->where(static function ($w) use ($like): void {
                $w->whereRaw("lower(json_unquote(json_extract(s.full_name, '$.ar'))) like ?", [$like])
                    ->orWhereRaw("lower(json_unquote(json_extract(s.full_name, '$.en'))) like ?", [$like])
                    ->orWhereRaw('lower(s.student_code) like ?', [$like]);
            });
        }
        switch ($scope->kind) {
            case StudentScope::BRANCHES:
                if ($scope->branchIds === []) {
                    return $empty;
                }
                $query->whereIn('s.branch_id', $scope->branchIds);
                break;
            case StudentScope::STUDENTS:
                if ($scope->studentIds === []) {
                    return $empty;
                }
                $query->whereIn('s.id', $scope->studentIds);
                break;
            case StudentScope::TEACHING:
                if ($scope->classIds === [] && $scope->studentIds === []) {
                    return $empty;
                }
                $query->where(static function ($w) use ($scope): void {
                    $w->whereIn('e.class_section_id', $scope->classIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $scope->classIds)
                        ->orWhereIn('s.id', $scope->studentIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $scope->studentIds);
                });
                break;
        }
        if ($cursor !== null) {
            $query->where('s.id', '>', Binding::uuid($cursor));
        }
        $n = max(1, min(200, $limit));
        /** @var list<string> $ids */
        $ids = $query->orderBy('s.id')->limit($n + 1)->pluck('s.id')->all();
        $page = array_slice($ids, 0, $n);

        return ['items' => $this->summaries($page), 'nextCursor' => count($ids) > $n ? $page[$n - 1] : null];
    }

    /** @param array{branchId: string, fullName: array<string, string>, birthDate: CarbonImmutable, gender: string, nationalId: string|null, nationality: string|null, religion: string|null, photoFileId: string|null, address: string|null} $input */
    public function create(array $input): Student
    {
        return TenantDB::transaction(function () use ($input): Student {
            $this->requireBranch($input['branchId']);
            $s = $this->newStudent($input);
            $this->audit->record('people.student.create', 'Student', $s->id, after: ['studentCode' => $s->student_code, 'branchId' => $s->branch_id]);

            return $s;
        });
    }

    /**
     * Creates the student with a generated code and a (not yet activated) student login. Used by
     * the API, admissions and imports.
     *
     * @param  array{branchId: string, fullName: array<string, string>, birthDate: CarbonImmutable, gender: string, nationalId: string|null, nationality: string|null, religion: string|null, photoFileId: string|null, address: string|null}  $input
     */
    public function newStudent(array $input, ?string $explicitCode = null): Student
    {
        return TenantDB::transaction(function () use ($input, $explicitCode): Student {
            $this->validate($input);
            $nid = $this->nids->normalize($input['nationalId']);
            if ($nid !== null && Student::query()->where('national_id_hash', $this->nids->hash($nid))->exists()) {
                throw new ConflictProblem('duplicate-national-id', 'A student with this national ID exists');
            }
            if ($explicitCode !== null) {
                $code = trim($explicitCode);
                if (preg_match('/^[A-Za-z0-9-]{3,32}$/', $code) !== 1) {
                    throw new DomainProblem('invalid-code', 'Student code must be 3-32 letters, digits or dashes');
                }
                if (Student::query()->withTrashed()->where('student_code', $code)->exists()) {
                    throw new ConflictProblem('duplicate-code', "Student code {$code} exists");
                }
            } else {
                $code = $this->generateCode($input['branchId']);
            }
            $s = new Student(['branch_id' => $input['branchId'], 'student_code' => $code, 'status' => 'ACTIVE']);
            $this->apply($s, $input, $nid);
            // The account first, so the student row is written once with its user (one insert instead of insert + update).
            $s->id = $s->newUniqueId();
            $s->user_id = $this->identity->ensureUser(new EnsureUser(
                displayName: $input['fullName']['ar'], loginCode: $code, personType: PersonType::Student, personId: $s->id,
            ));
            $this->identity->grantSystemRole($s->user_id, 'student', ScopeType::Self, $s->id);
            $s->save();

            return $s;
        });
    }

    /** @param array{branchId: string, fullName: array<string, string>, birthDate: CarbonImmutable, gender: string, nationalId: string|null, nationality: string|null, religion: string|null, photoFileId: string|null, address: string|null} $input */
    public function update(string $id, array $input, ?int $expectedVersion): Student
    {
        return TenantDB::transaction(function () use ($id, $input, $expectedVersion): Student {
            $s = $this->visible($id);
            Versioning::checkModel($s, $expectedVersion);
            if ($input['branchId'] !== $s->branch_id) {
                throw new DomainProblem('branch-immutable', 'Use a branch transfer to move a student between branches');
            }
            $this->validate($input);
            $nid = $this->nids->normalize($input['nationalId']);
            if ($nid !== null) {
                $other = Student::query()->where('national_id_hash', $this->nids->hash($nid))->first();
                if ($other !== null && $other->id !== $s->id) {
                    throw new ConflictProblem('duplicate-national-id', 'A student with this national ID exists');
                }
            }
            $before = ['fullName' => $s->full_name, 'birthDate' => $s->birth_date->toDateString(), 'gender' => $s->gender];
            $this->apply($s, $input, $nid);
            $this->audit->record('people.student.update', 'Student', $s->id, $before, ['fullName' => $s->full_name, 'birthDate' => $s->birth_date->toDateString(), 'gender' => $s->gender]);
            $s->save();

            return $s;
        });
    }

    /** @param array{branchId: string, fullName: array<string, string>, birthDate: CarbonImmutable, gender: string, nationalId: string|null, nationality: string|null, religion: string|null, photoFileId: string|null, address: string|null} $input */
    private function validate(array $input): void
    {
        if (trim($input['fullName']['ar'] ?? '') === '') {
            throw new DomainProblem('name-required', 'The Arabic name is required');
        }
        $today = self::today();
        if ($input['birthDate']->isAfter($today) || $input['birthDate']->isBefore($today->subYearsNoOverflow(80))) {
            throw new DomainProblem('invalid-birth-date', 'Birth date is not plausible');
        }
        if ($input['photoFileId'] !== null) {
            $this->files->requireOwnReadyFile($input['photoFileId'], FilePurpose::Avatar);
        }
    }

    /** @param array{branchId: string, fullName: array<string, string>, birthDate: CarbonImmutable, gender: string, nationalId: string|null, nationality: string|null, religion: string|null, photoFileId: string|null, address: string|null} $input */
    private function apply(Student $s, array $input, ?string $nid): void
    {
        $s->full_name = $input['fullName'];
        $s->birth_date = $input['birthDate'];
        $s->gender = $input['gender'];
        $s->nationality = self::blankToNull($input['nationality']);
        $s->religion = self::blankToNull($input['religion']);
        $s->address = self::blankToNull($input['address']);
        if ($input['photoFileId'] !== null) {
            $s->photo_file_id = $input['photoFileId'];
        }
        if ($nid !== null) {
            $s->national_id_enc = $this->nids->encrypt($nid);
            $s->national_id_hash = $this->nids->hash($nid);
            $s->national_id_last4 = substr($nid, -4);
        }
    }

    private function generateCode(string $branchId): string
    {
        $tenantId = $this->context->require()->requireTenant();
        $parts = $this->codeParts[$tenantId.'|'.$branchId] ??= $this->codeParts($tenantId, $branchId);

        return $this->sequences->generate('student', $parts['pattern'], $parts['branch'], self::today());
    }

    /** @return array{pattern: string, branch: string} */
    private function codeParts(string $tenantId, string $branchId): array
    {
        $tenant = $this->tenancy->tenantInfo($tenantId) ?? throw new \RuntimeException('Tenant not found');
        foreach ($this->tenancy->branches() as $branch) {
            if ($branch->id === $branchId) {
                return ['pattern' => $tenant->settings->studentCodePattern, 'branch' => $branch->code];
            }
        }

        throw new NotFoundProblem('Branch', $branchId);
    }

    /** @return array{student: Student, current: Enrollment|null, guardians: list<array{0: StudentGuardian, 1: Guardian}>, siblings: list<StudentSummary>} */
    public function detail(string $id): array
    {
        $s = $this->visible($id);
        $current = $this->openEnrollment($id);
        $links = $this->guardianLinks($id);
        $guardianIds = array_map(static fn (array $l): string => $l[0]->guardian_id, $links);
        $siblingIds = $guardianIds === [] ? [] : array_values(array_unique(array_filter(
            StudentGuardian::query()->whereIn('guardian_id', $guardianIds)->pluck('student_id')->all(),
            static fn (string $sid): bool => $sid !== $id,
        )));
        $scope = $this->scopes->current();
        $currentClasses = $this->currentClasses($siblingIds);
        $visible = [];
        if ($siblingIds !== []) {
            foreach (Student::query()->whereIn('id', $siblingIds)->get() as $sib) {
                if ($scope->allows($sib, $currentClasses[$sib->id] ?? null)) {
                    $visible[$sib->id] = true;
                }
            }
        }

        return [
            'student' => $s, 'current' => $current, 'guardians' => $links,
            'siblings' => $this->summaries(array_values(array_filter($siblingIds, static fn (string $sid): bool => isset($visible[$sid])))),
        ];
    }

    public function nationalIdMasked(Student $s): ?string
    {
        return $this->nids->mask($s->national_id_last4);
    }

    // ---- guardians ----

    /** @return list<array{0: StudentGuardian, 1: Guardian}> */
    public function guardiansOf(string $studentId): array
    {
        $this->visible($studentId);

        return $this->guardianLinks($studentId);
    }

    /**
     * @param  array{guardianId: string|null, guardian: array{fullName: array<string, string>, phone: string, email: string|null, nationalId: string|null, occupation: string|null}|null, relation: string, isPrimary: bool|null, financiallyResponsible: bool|null, canPickup: bool|null, canView: bool|null}  $input
     * @return array{0: StudentGuardian, 1: Guardian}
     */
    public function link(string $studentId, array $input): array
    {
        return TenantDB::transaction(function () use ($studentId, $input): array {
            $s = $this->visible($studentId);
            if ($input['guardianId'] !== null) {
                $g = Guardian::query()->find($input['guardianId']) ?? throw new NotFoundProblem('Guardian', $input['guardianId']);
            } elseif ($input['guardian'] !== null) {
                $g = $this->findOrCreateGuardian($input['guardian']);
            } else {
                throw new DomainProblem('guardian-required', 'Give guardianId or guardian');
            }
            $existing = StudentGuardian::query()->where('student_id', $s->id)->get();
            $link = $existing->first(static fn (StudentGuardian $l): bool => $l->guardian_id === $g->id)
                ?? new StudentGuardian(['student_id' => $s->id, 'guardian_id' => $g->id, 'is_primary' => false, 'financially_responsible' => false, 'can_pickup' => false, 'can_view' => true]);
            $link->relation = $input['relation'];
            foreach (['isPrimary' => 'is_primary', 'financiallyResponsible' => 'financially_responsible', 'canPickup' => 'can_pickup', 'canView' => 'can_view'] as $key => $column) {
                if ($input[$key] !== null) {
                    $link->{$column} = $input[$key];
                }
            }
            $others = $existing->filter(static fn (StudentGuardian $l): bool => $l->id !== $link->id);
            if ($others->every(static fn (StudentGuardian $l): bool => ! $l->is_primary)) {
                $link->is_primary = true;
            }
            if ($link->is_primary) {
                foreach ($others as $o) {
                    if ($o->is_primary) {
                        $o->is_primary = false;
                        $o->save();
                    }
                }
            }
            $link->save();
            if ($link->can_view) {
                $this->grantParentAccess($g);
            }
            $this->audit->record('people.guardian.link', 'Student', $s->id, after: ['guardianId' => $g->id, 'relation' => $link->relation, 'canView' => $link->can_view]);

            return [$link, $g];
        });
    }

    /**
     * Guardians are de-duplicated by phone (R2.1 / AT-2.2): the same parent of several children is one record.
     *
     * @param  array{fullName: array<string, string>, phone: string, email: string|null, nationalId: string|null, occupation: string|null}  $input
     */
    public function findOrCreateGuardian(array $input): Guardian
    {
        $phone = Phones::require($input['phone'], 'phone');
        $existing = Guardian::query()->where('phone_e164', $phone)->first();
        if ($existing !== null) {
            return $existing;
        }
        if (trim($input['fullName']['ar'] ?? '') === '') {
            throw new DomainProblem('name-required', "The guardian's Arabic name is required");
        }
        if ($input['email'] !== null && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/u', $input['email']) !== 1) {
            throw new DomainProblem('invalid-email', 'Invalid email');
        }
        $nid = $this->nids->normalize($input['nationalId']);
        $g = Guardian::query()->create([
            'full_name' => $input['fullName'], 'phone_e164' => $phone,
            'email' => $input['email'] === null ? null : mb_strtolower(trim($input['email'])),
            'occupation' => $input['occupation'] === null ? null : trim($input['occupation']),
            'national_id_enc' => $nid === null ? null : $this->nids->encrypt($nid),
        ]);
        $this->audit->record('people.guardian.create', 'Guardian', $g->id);

        return $g;
    }

    private function grantParentAccess(Guardian $g): void
    {
        if ($g->user_id === null) {
            $g->user_id = $this->identity->ensureUser(new EnsureUser(
                displayName: $g->full_name['ar'], phone: $g->phone_e164, email: $g->email, personType: PersonType::Guardian, personId: $g->id,
            ));
            $g->save();
        }
        $this->identity->grantSystemRole($g->user_id, 'parent', ScopeType::Children, $g->id);
    }

    /** @return array{items: list<Guardian>, nextCursor: string|null} */
    public function listGuardians(?string $q, ?string $cursor, int $limit): array
    {
        $query = Guardian::query();
        $term = $q === null ? '' : trim($q);
        if ($term !== '') {
            $like = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term)).'%';
            $query->where(static function ($w) use ($like): void {
                $w->whereRaw("lower(json_unquote(json_extract(full_name, '$.ar'))) like ?", [$like])
                    ->orWhereRaw("lower(json_unquote(json_extract(full_name, '$.en'))) like ?", [$like])
                    ->orWhere('phone_e164', 'like', $like);
            });
        }
        $branches = $this->dataScope->branches();
        if ($branches !== null) {
            if ($branches === []) {
                return ['items' => [], 'nextCursor' => null];
            }
            $query->whereIn('id', StudentGuardian::query()->select('guardian_id')
                ->whereIn('student_id', Student::query()->select('id')->whereIn('branch_id', $branches)));
        }
        if ($cursor !== null) {
            $query->where('id', '>', Binding::uuid($cursor));
        }
        $n = max(1, min(200, $limit));
        $rows = array_values($query->orderBy('id')->limit($n + 1)->get()->all());
        $page = array_slice($rows, 0, $n);

        return ['items' => $page, 'nextCursor' => count($rows) > $n ? $page[$n - 1]->id : null];
    }

    /** @param array{fullName: array<string, string>, phone: string, email: string|null, nationalId: string|null, occupation: string|null} $input */
    public function createGuardian(array $input): Guardian
    {
        return TenantDB::transaction(function () use ($input): Guardian {
            $phone = Phones::require($input['phone'], 'phone');
            if (Guardian::query()->where('phone_e164', $phone)->exists()) {
                throw new ConflictProblem('duplicate-phone', 'A guardian with this phone exists');
            }

            return $this->findOrCreateGuardian($input);
        });
    }

    // ---- enrollments ----

    /** @return list<Enrollment> newest first */
    public function enrollmentsOf(string $studentId): array
    {
        $this->visible($studentId);

        return array_values(Enrollment::query()->where('student_id', $studentId)->latest('enrolled_on')->orderByDesc('id')->get()->all());
    }

    public function enroll(string $studentId, string $yearId, string $classId, CarbonImmutable $on, ?string $feeStructureId = null, ?string $installmentPlanId = null): Enrollment
    {
        return TenantDB::transaction(function () use ($studentId, $yearId, $classId, $on, $feeStructureId, $installmentPlanId): Enrollment {
            $s = $this->visible($studentId);
            if (! in_array($s->status, ['ACTIVE', 'APPLICANT'], true)) {
                throw new ConflictProblem('student-inactive', 'Only active students can be enrolled');
            }
            if ($this->openEnrollment($studentId) !== null) {
                throw new ConflictProblem('already-enrolled', 'The student is already enrolled; use a class transfer');
            }
            $e = $this->open($s, $yearId, $classId, $on, $feeStructureId, $installmentPlanId);
            $s->status = 'ACTIVE';
            $s->save();

            return $e;
        });
    }

    private function open(Student $s, string $yearId, string $classId, CarbonImmutable $on, ?string $feeStructureId = null, ?string $installmentPlanId = null): Enrollment
    {
        $c = $this->academic->classInfo($classId) ?? throw new NotFoundProblem('ClassSection', $classId);
        if ($c->academicYearId !== $yearId) {
            throw new DomainProblem('year-mismatch', 'The class belongs to another academic year');
        }
        if ($c->branchId !== $s->branch_id) {
            throw new DomainProblem('branch-mismatch', 'The class belongs to another branch');
        }
        $year = $this->academic->year($yearId) ?? throw new NotFoundProblem('AcademicYear', $yearId);
        if ($year->status === 'CLOSED') {
            throw new ConflictProblem('year-closed', 'The academic year is closed');
        }
        if ($on->isBefore($year->startsOn) || $on->isAfter($year->endsOn)) {
            throw new DomainProblem('outside-year', 'The enrollment date is outside the academic year');
        }
        if ($c->capacity !== null && Enrollment::query()->where('class_section_id', $classId)->whereNull('left_on')->count() >= $c->capacity) {
            throw new ConflictProblem('class-full', "The class has reached its capacity of {$c->capacity}");
        }
        $e = Enrollment::query()->create([
            'student_id' => $s->id, 'academic_year_id' => $yearId, 'class_section_id' => $classId, 'enrolled_on' => $on, 'status' => 'ENROLLED',
        ]);
        $this->outbox->record(new StudentEnrolled($this->context->require()->requireTenant(), $s->id, $e->id, $yearId, $classId, $s->branch_id, $on, $feeStructureId, $installmentPlanId));
        $this->audit->record('people.enrollment.create', 'Student', $s->id, after: ['classId' => $classId, 'on' => $on->toDateString()]);

        return $e;
    }

    /** R2.7: class/branch transfers, transfer out, withdrawal, graduation and reactivation, effective on a date. */
    public function lifecycle(string $studentId, string $action, CarbonImmutable $on, ?string $targetClassId, ?string $targetBranchId, ?string $reason): Student
    {
        return TenantDB::transaction(function () use ($studentId, $action, $on, $targetClassId, $targetBranchId, $reason): Student {
            $s = $this->visible($studentId);
            $current = $this->openEnrollment($studentId);
            $tenant = $this->context->require()->requireTenant();
            switch ($action) {
                case 'TRANSFER_CLASS':
                    $e = $current ?? throw new ConflictProblem('not-enrolled', 'The student has no current enrollment');
                    $target = $targetClassId ?? throw new DomainProblem('target-required', 'targetClassId is required');
                    if ($target === $e->class_section_id) {
                        throw new DomainProblem('same-class', 'The student is already in this class');
                    }
                    $e->close($on->subDay(), 'ENROLLED', $reason ?? 'TRANSFER_CLASS');
                    $e->save();
                    $this->open($s, $e->academic_year_id, $target, $on);
                    break;
                case 'TRANSFER_BRANCH':
                    $branch = $targetBranchId ?? throw new DomainProblem('target-required', 'targetBranchId is required');
                    $this->requireBranch($branch);
                    if ($branch === $s->branch_id) {
                        throw new DomainProblem('same-branch', 'The student is already in this branch');
                    }
                    if ($current !== null) {
                        $current->close($on->subDay(), 'TRANSFERRED_OUT', $reason ?? 'TRANSFER_BRANCH');
                        $current->save();
                    }
                    $s->branch_id = $branch;
                    $s->save();
                    if ($targetClassId !== null) {
                        $c = $this->academic->classInfo($targetClassId) ?? throw new NotFoundProblem('ClassSection', $targetClassId);
                        $this->open($s, $c->academicYearId, $targetClassId, $on);
                    }
                    break;
                case 'TRANSFER_OUT':
                case 'WITHDRAW':
                case 'GRADUATE':
                    if ($s->status !== 'ACTIVE') {
                        throw new ConflictProblem('student-inactive', 'The student is not active');
                    }
                    [$es, $ss] = match ($action) {
                        'TRANSFER_OUT' => ['TRANSFERRED_OUT', 'TRANSFERRED'],
                        'WITHDRAW' => ['WITHDRAWN', 'WITHDRAWN'],
                        default => ['GRADUATED', 'GRADUATED'],
                    };
                    if ($current !== null) {
                        $current->close($on, $es, $reason ?? $action);
                        $current->save();
                    }
                    $s->status = $ss;
                    $s->save();
                    $this->outbox->record(new StudentLeft($tenant, $s->id, $action, $on));
                    break;
                default: // REACTIVATE
                    if ($s->status === 'ACTIVE') {
                        throw new ConflictProblem('student-active', 'The student is already active');
                    }
                    $s->status = 'ACTIVE';
                    $s->save();
                    if ($targetClassId !== null) {
                        $c = $this->academic->classInfo($targetClassId) ?? throw new NotFoundProblem('ClassSection', $targetClassId);
                        $this->open($s, $c->academicYearId, $targetClassId, $on);
                    }
            }
            $this->audit->record('people.student.lifecycle', 'Student', $s->id, after: ['action' => $action, 'on' => $on->toDateString(), 'reason' => $reason]);

            return $s;
        });
    }

    // ---- read helpers shared with other services ----

    /**
     * @param  list<string>  $ids
     * @return list<StudentSummary> in the order of `$ids`; unknown ids are skipped
     */
    public function summaries(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $byId = Student::query()->whereIn('id', array_values(array_unique($ids)))->get()->keyBy('id');
        $keys = array_values(array_map(strval(...), $byId->keys()->all()));
        $current = $this->currentClasses($keys);
        $classes = $this->academic->classes(array_values(array_unique(array_values($current))));
        $alerts = $keys === [] ? [] : array_fill_keys(MedicalProfile::query()->whereIn('student_id', $keys)->whereNotNull('alert_summary')
            ->where('alert_summary', '<>', '')->pluck('student_id')->all(), true);
        $out = [];
        foreach ($ids as $id) {
            $s = $byId->get($id);
            if (! $s instanceof Student) {
                continue;
            }
            $cid = $current[$id] ?? null;
            $out[] = new StudentSummary(
                $s->id, $s->student_code, $s->full_name, $s->photo_file_id === null ? null : $this->files->signedUrl($s->photo_file_id),
                $cid, $cid === null ? null : ($classes[$cid]->name ?? null), $s->status, isset($alerts[$id]),
            );
        }

        return $out;
    }

    /**
     * @param  list<string>  $studentIds
     * @return array<string, string> student id => current class id
     */
    public function currentClasses(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        /** @var array<string, string> */
        return Enrollment::query()->whereIn('student_id', $studentIds)->whereNull('left_on')->pluck('class_section_id', 'student_id')->all();
    }

    /** Loads a student the caller may see, or 404 (never reveals that an out-of-scope record exists). */
    public function visible(string $id): Student
    {
        $s = Student::query()->find($id) ?? throw new NotFoundProblem('Student', $id);
        $scope = $this->scopes->current();
        $currentClass = $scope->kind === StudentScope::TEACHING ? ($this->currentClasses([$id])[$id] ?? null) : null;
        if (! $scope->allows($s, $currentClass)) {
            throw new NotFoundProblem('Student', $id);
        }

        return $s;
    }

    public function openEnrollment(string $studentId): ?Enrollment
    {
        return Enrollment::query()->where('student_id', $studentId)->whereNull('left_on')->first();
    }

    /** @return list<array{0: StudentGuardian, 1: Guardian}> */
    private function guardianLinks(string $studentId): array
    {
        $links = StudentGuardian::query()->where('student_id', $studentId)->oldest()->orderBy('id')->get();
        $guardians = $links->isEmpty() ? collect() : Guardian::query()->whereIn('id', $links->pluck('guardian_id')->all())->get()->keyBy('id');
        $out = [];
        foreach ($links as $l) {
            $g = $guardians->get($l->guardian_id);
            if ($g instanceof Guardian) {
                $out[] = [$l, $g];
            }
        }

        return $out;
    }

    private function requireBranch(string $branchId): void
    {
        if (! in_array($branchId, $this->tenancy->branchIds(), true)) {
            throw new NotFoundProblem('Branch', $branchId);
        }
        $this->dataScope->requireBranch($branchId);
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay();
    }

    private static function blankToNull(?string $value): ?string
    {
        $v = $value === null ? '' : trim($value);

        return $v === '' ? null : $v;
    }
}
