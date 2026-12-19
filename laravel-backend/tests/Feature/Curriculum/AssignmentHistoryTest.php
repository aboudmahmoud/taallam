<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| AT-2.3 (Kotlin AssignmentHistoryIT): a teacher change mid-year closes the old assignment; rosters and assignments as of
| an earlier date show the past; the ASSIGNMENTS data scope and the teacher's workload follow the current assignment.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @param list<string> $subjectCodes */
function curriculumStaff(School $s, string $name, string $phone, array $subjectCodes): string
{
    return (string) test()->postJson('/api/v1/staff', [
        'branchId' => $s->branchId, 'fullName' => ['ar' => $name], 'phone' => $phone, 'jobTitle' => 'معلم',
        'teachables' => array_map(static fn (string $c): array => ['subjectId' => $s->subjects[$c]], $subjectCodes),
    ], $s->auth)->assertCreated()->json('id');
}

/** @return array<string, string> the teacher's auth header after granting the teacher role with ASSIGNMENTS scope */
function curriculumTeacher(School $s, string $tenantId, string $code, string $staffId, string $phone, CapturingOtpSender $otp): array
{
    $t = test();
    $userId = $t->getJson("/api/v1/staff/{$staffId}", $s->auth)->assertOk()->json('userId');
    $role = collect($t->getJson('/api/v1/roles', $s->auth)->assertOk()->json())->firstWhere('key', 'teacher');
    $t->postJson("/api/v1/users/{$userId}/role-assignments", ['roleId' => $role['id'], 'scopeType' => 'ASSIGNMENTS', 'scopeId' => $staffId], $s->auth)->assertCreated();

    return ['Authorization' => 'Bearer '.Provisioning::otpToken($tenantId, $code, $phone, $otp)];
}

it('keeps history when the teacher changes and moves the data scope', function (): void {
    $tenant = Provisioning::provision('assign-alpha', '+201000004001');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'assign-alpha', '+201000004001', $this->otp)];
    $today = CarbonImmutable::now('UTC')->startOfDay();
    $start = $today->subDays(60);
    $s = School::setup($owner, $start->toDateString(), $today->addDays(250)->toDateString(), ['G1'], ['MATH']);

    $early = People::createStudent($s, 'طالب قديم');
    People::enroll($s, $early, 'G1-A', $start->toDateString());
    $late = People::createStudent($s, 'طالب جديد', gender: 'FEMALE');
    People::enroll($s, $late, 'G1-A', $today->subDays(5)->toDateString());

    $teacherA = curriculumStaff($s, 'المعلم أ', '+201000004101', ['MATH']);
    $teacherB = curriculumStaff($s, 'المعلم ب', '+201000004102', ['MATH']);
    $body = ['academicYearId' => $s->yearId, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes['G1-A']];
    $a = $this->postJson('/api/v1/teaching-assignments', [...$body, 'teacherId' => $teacherA, 'validFrom' => $start->toDateString()], $owner)->assertCreated()->json();
    expect($a['role'])->toBe('PRIMARY')->and($a['validTo'])->toBeNull()->and($a['subjectName']['ar'])->toBe('الرياضيات');
    // A second primary for the same subject and class is a conflict: use reassign.
    $this->postJson('/api/v1/teaching-assignments', [...$body, 'teacherId' => $teacherB, 'validFrom' => $today->toDateString()], $owner)
        ->assertStatus(409)->assertJsonPath('code', 'primary-exists');
    $this->postJson('/api/v1/teaching-assignments', [...$body, 'teacherId' => $teacherB, 'electiveGroupId' => $s->yearId, 'validFrom' => $today->toDateString()], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'target-required');

    $change = $today->subDays(10);
    $b = $this->postJson("/api/v1/teaching-assignments/{$a['id']}/reassign", ['newTeacherId' => $teacherB, 'effectiveFrom' => $change->toDateString()], $owner)->assertOk()->json();
    expect($b['teacherName']['ar'])->toBe('المعلم ب')->and($b['validFrom'])->toBe($change->toDateString());

    $history = $this->getJson("/api/v1/teaching-assignments?classId={$s->classes['G1-A']}", $owner)->assertOk()->json();
    expect($history)->toHaveCount(2)
        ->and(collect($history)->firstWhere('teacherId', $teacherA)['validTo'])->toBe($change->subDay()->toDateString());
    $before = $this->getJson("/api/v1/teaching-assignments?classId={$s->classes['G1-A']}&asOf={$today->subDays(30)->toDateString()}", $owner)->assertOk()->json();
    expect(array_column($before, 'teacherId'))->toBe([$teacherA]);
    $now = $this->getJson("/api/v1/teaching-assignments?classId={$s->classes['G1-A']}&asOf={$today->toDateString()}", $owner)->assertOk()->json();
    expect(array_column($now, 'teacherId'))->toBe([$teacherB]);

    // Roster as of an earlier date: only the student enrolled then.
    expect(array_column($this->getJson("/api/v1/teaching-assignments/{$b['id']}/roster?asOf={$today->subDays(30)->toDateString()}", $owner)->assertOk()->json(), 'id'))->toBe([$early])
        ->and(array_column($this->getJson("/api/v1/teaching-assignments/{$b['id']}/roster", $owner)->assertOk()->json(), 'id'))->toEqualCanonicalizing([$early, $late]);

    // The ASSIGNMENTS data scope follows the current assignment: B sees the class, A no longer does.
    $tokenB = curriculumTeacher($s, $tenant->id, 'assign-alpha', $teacherB, '+201000004102', $this->otp);
    $tokenA = curriculumTeacher($s, $tenant->id, 'assign-alpha', $teacherA, '+201000004101', $this->otp);
    expect($this->getJson('/api/v1/students', $tokenB)->assertOk()->json('items'))->toHaveCount(2);
    $this->getJson("/api/v1/students/{$early}", $tokenB)->assertOk();
    expect($this->getJson('/api/v1/students', $tokenA)->assertOk()->json('items'))->toBe([]);
    $this->getJson("/api/v1/students/{$early}", $tokenA)->assertNotFound();
    // Teachers see only their own assignments.
    expect(array_unique(array_column($this->getJson('/api/v1/teaching-assignments', $tokenB)->assertOk()->json(), 'teacherId')))->toBe([$teacherB]);
    $this->getJson("/api/v1/teaching-assignments/{$a['id']}/roster", $tokenB)->assertNotFound();

    // Workload: G1 math has 4 weekly periods in the fixture.
    expect($this->getJson("/api/v1/staff/{$teacherB}", $owner)->assertOk()->json('currentWeeklyPeriods'))->toBe(4)
        ->and($this->getJson("/api/v1/staff/{$teacherA}", $owner)->assertOk()->json('currentWeeklyPeriods'))->toBe(0);
});

it('lets elective groups span classes and scope their teacher', function (): void {
    $tenant = Provisioning::provision('assign-beta', '+201000004002');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'assign-beta', '+201000004002', $this->otp)];
    $today = CarbonImmutable::now('UTC')->startOfDay();
    $from = $today->subDays(30)->toDateString();
    $s = School::setup($owner, $from, $today->addDays(250)->toDateString(), ['G1'], ['FRE', 'GER']);
    $s1 = People::createStudent($s, 'طالب 1');
    People::enroll($s, $s1, 'G1-A', $from);
    $s2 = People::createStudent($s, 'طالب 2');
    People::enroll($s, $s2, 'G1-B', $from);
    People::enroll($s, People::createStudent($s, 'طالب 3'), 'G1-C', $from);
    $outsider = People::createStudent($s, 'غير مقيد');

    $groupBody = ['academicYearId' => $s->yearId, 'subjectId' => $s->subjects['FRE'], 'name' => ['ar' => 'فرنسي'], 'weeklyPeriods' => 3];
    $this->postJson('/api/v1/elective-groups', [...$groupBody, 'studentIds' => [$s1, $outsider]], $owner)->assertStatus(422)->assertJsonPath('code', 'student-not-enrolled');
    $group = $this->postJson('/api/v1/elective-groups', [...$groupBody, 'studentIds' => [$s1, $s2]], $owner)->assertCreated()->json();
    expect($group['studentIds'])->toBe([$s1, $s2])
        ->and($this->getJson("/api/v1/elective-groups?academicYearId={$s->yearId}", $owner)->assertOk()->json())->toBe([$group]);
    $teacher = curriculumStaff($s, 'معلمة الفرنسي', '+201000004201', ['FRE']);
    $a = $this->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['FRE'], 'electiveGroupId' => $group['id'], 'validFrom' => $from,
    ], $owner)->assertCreated()->json();
    expect($a['className']['ar'])->toBe('فرنسي');
    // The group is for French; assigning German to it is rejected.
    $this->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['GER'], 'electiveGroupId' => $group['id'], 'validFrom' => $today->toDateString(),
    ], $owner)->assertStatus(422)->assertJsonPath('code', 'subject-mismatch');
    expect(array_column($this->getJson("/api/v1/teaching-assignments/{$a['id']}/roster", $owner)->assertOk()->json(), 'id'))->toEqualCanonicalizing([$s1, $s2]);

    $t = curriculumTeacher($s, $tenant->id, 'assign-beta', $teacher, '+201000004201', $this->otp);
    expect(array_column($this->getJson('/api/v1/students', $t)->assertOk()->json('items'), 'id'))->toEqualCanonicalizing([$s1, $s2])
        ->and($this->getJson("/api/v1/staff/{$teacher}", $owner)->assertOk()->json('currentWeeklyPeriods'))->toBe(3);
});
