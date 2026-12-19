<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| Attendance (Kotlin AbsenceNotificationIT, minus the delayed alert and offline ops, which come with P05-T08 and T06):
| excuses, QR arrival, data scope, admin corrections locking records and staff check-in.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

function attToday(): CarbonImmutable
{
    return CarbonImmutable::parse(CarbonImmutable::now('Africa/Cairo')->toDateString(), 'UTC');
}

/**
 * G1-A with three students, each with a guardian (parent phones +2010<base>000 1..3), and a MATH teacher.
 *
 * @return array{s: School, tenantId: string, teacher: string, teacherAuth: array<string, string>, students: list<string>, parents: list<string>}
 */
function attSchool(string $code, int $base, CapturingOtpSender $otp): array
{
    $t = test();
    $tenant = Provisioning::provision($code, "+20100000{$base}");
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, "+20100000{$base}", $otp)];
    $today = attToday();
    $s = School::setup($auth, $today->subDays(30)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
    $names = ['يوسف', 'مريم', 'عمر'];
    $students = [];
    $parents = [];
    foreach ($names as $i => $name) {
        $id = People::createStudent($s, $name);
        People::enroll($s, $id, 'G1-A', $today->subDays(30)->toDateString());
        $phone = "+2010{$base}000".($i + 1);
        $t->postJson("/api/v1/students/{$id}/guardians", ['guardian' => ['fullName' => ['ar' => "ولي أمر {$name}"], 'phone' => $phone], 'relation' => 'FATHER', 'isPrimary' => true], $auth)
            ->assertCreated();
        $students[] = $id;
        $parents[] = $phone;
    }
    $teacher = attStaff($s, 'المعلمة سلمى', "+2010{$base}0009", true);
    $t->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes['G1-A'],
        'validFrom' => $today->subDays(30)->toDateString(),
    ], $auth)->assertCreated();

    return [
        's' => $s, 'tenantId' => $tenant->id, 'teacher' => $teacher, 'teacherAuth' => attTeacherAuth($s, $tenant->id, $code, $teacher, "+2010{$base}0009", $otp),
        'students' => $students, 'parents' => $parents,
    ];
}

function attStaff(School $s, string $name, string $phone, bool $math = false): string
{
    return (string) test()->postJson('/api/v1/staff', [
        'branchId' => $s->branchId, 'fullName' => ['ar' => $name], 'phone' => $phone, 'jobTitle' => 'معلم',
        'teachables' => $math ? [['subjectId' => $s->subjects['MATH']]] : [],
    ], $s->auth)->assertCreated()->json('id');
}

/** @return array<string, string> */
function attTeacherAuth(School $s, string $tenantId, string $code, string $staffId, string $phone, CapturingOtpSender $otp): array
{
    $t = test();
    $userId = $t->getJson("/api/v1/staff/{$staffId}", $s->auth)->assertOk()->json('userId');
    $role = collect($t->getJson('/api/v1/roles', $s->auth)->assertOk()->json())->firstWhere('key', 'teacher');
    $t->postJson("/api/v1/users/{$userId}/role-assignments", ['roleId' => $role['id'], 'scopeType' => 'ASSIGNMENTS', 'scopeId' => $staffId], $s->auth)->assertCreated();

    return ['Authorization' => 'Bearer '.Provisioning::otpToken($tenantId, $code, $phone, $otp)];
}

/**
 * @param  array{s: School, students: list<string>}  $c
 * @param  list<string>  $statuses
 * @return array<string, mixed>
 */
function attSession(array $c, array $statuses, ?CarbonImmutable $day = null): array
{
    return [
        'classSectionId' => $c['s']->classes['G1-A'], 'onDate' => ($day ?? attToday())->toDateString(), 'mode' => 'DAILY',
        'records' => array_map(static fn (string $id, string $st): array => ['studentId' => $id, 'status' => $st], $c['students'], $statuses),
    ];
}

it('turns absences into excuses and late arrivals and keeps each viewer to their scope', function (): void {
    $c = attSchool('abs-beta', 8002, $this->otp);
    $auth = $c['s']->auth;
    $today = attToday();
    $classId = $c['s']->classes['G1-A'];
    $this->postJson('/api/v1/attendance/sessions', attSession($c, ['ABSENT', 'ABSENT', 'PRESENT']), $c['teacherAuth'])->assertCreated()
        ->assertJsonPath('mode', 'DAILY')->assertJsonCount(3, 'records');
    expect(DB::table('platform_delayed_event')->where('status', 'PENDING')->count())->toBe(2);

    // Parent 1 sends an excuse for today: the absence becomes EXCUSED and the alert is cancelled.
    $parent1 = ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], 'abs-beta', $c['parents'][0], $this->otp)];
    $this->postJson('/api/v1/attendance/excuses', ['studentId' => $c['students'][0], 'from' => $today->toDateString(), 'to' => $today->toDateString(), 'reason' => 'موعد طبيب'], $parent1)
        ->assertCreated();
    // A parent cannot excuse someone else's child.
    $this->postJson('/api/v1/attendance/excuses', ['studentId' => $c['students'][1], 'from' => $today->toDateString(), 'to' => $today->toDateString(), 'reason' => 'x'], $parent1)
        ->assertNotFound();

    // Student 2 arrives and is scanned at the gate: absent becomes late, so no alert either.
    $card = $this->getJson("/api/v1/students/{$c['students'][1]}/id-card?format=JSON", $auth)->assertOk()->json();
    $this->postJson('/api/v1/attendance/scan', ['qrPayload' => $card['qrPayload'], 'scannedAt' => CarbonImmutable::now('UTC')->toIso8601ZuluString()], $auth)->assertOk()
        ->assertJsonPath('status', 'LATE')->assertJsonPath('source', 'QR');
    $this->postJson('/api/v1/attendance/scan', ['qrPayload' => 'TA1.forged.sig', 'scannedAt' => CarbonImmutable::now('UTC')->toIso8601ZuluString()], $auth)
        ->assertJsonPath('code', 'invalid-card');
    expect(DB::table('platform_delayed_event')->where('status', 'PENDING')->count())->toBe(0);

    $sessions = $this->getJson("/api/v1/attendance/sessions?classId={$classId}&from={$today->toDateString()}&to={$today->toDateString()}", $auth)->assertOk()->json();
    expect($sessions)->toHaveCount(1)
        ->and(collect($sessions[0]['records'])->pluck('status', 'studentId')->all())
        ->toMatchArray([$c['students'][0] => 'EXCUSED', $c['students'][1] => 'LATE', $c['students'][2] => 'PRESENT']);

    // A parent sees only their own child's row.
    $parentView = $this->getJson("/api/v1/attendance/sessions?from={$today->toDateString()}&to={$today->toDateString()}", $parent1)->assertOk()->json();
    expect($parentView)->toHaveCount(1)->and(array_column($parentView[0]['records'], 'studentId'))->toBe([$c['students'][0]]);

    $summary = collect($this->getJson("/api/v1/attendance/summary?classId={$classId}&from={$today->toDateString()}&to={$today->toDateString()}", $auth)->assertOk()->json())
        ->keyBy('studentId');
    expect($summary[$c['students'][0]]['excused'])->toBe(1)
        ->and($summary[$c['students'][0]]['attendanceRate'])->toBeNull()
        ->and($summary[$c['students'][1]]['late'])->toBe(1)
        ->and($summary[$c['students'][1]]['attendanceRate'])->toBe(1.0);
    $this->getJson("/api/v1/attendance/summary?classId={$classId}", $parent1)->assertNotFound();
    $this->getJson('/api/v1/attendance/summary', $auth)->assertStatus(422)->assertJsonPath('code', 'owner-required');

    // A teacher who does not teach the class cannot take its attendance; nobody records tomorrow.
    $stranger = attStaff($c['s'], 'معلم آخر', '+201080020008', true);
    $strangerAuth = attTeacherAuth($c['s'], $c['tenantId'], 'abs-beta', $stranger, '+201080020008', $this->otp);
    $this->postJson('/api/v1/attendance/sessions', attSession($c, ['PRESENT', 'PRESENT', 'PRESENT']), $strangerAuth)->assertNotFound();
    $this->postJson('/api/v1/attendance/sessions', attSession($c, ['PRESENT', 'PRESENT', 'PRESENT'], $today->addDay()), $c['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'future-date');
    $this->postJson('/api/v1/attendance/sessions', [...attSession($c, ['PRESENT', 'PRESENT', 'PRESENT']), 'mode' => 'PERIOD'], $c['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'period-required');
    $this->postJson('/api/v1/attendance/sessions', [...attSession($c, ['PRESENT', 'PRESENT', 'PRESENT']), 'mode' => 'WEEKLY'], $c['teacherAuth'])->assertStatus(400);
});

it('locks admin corrections against teachers and records staff check-in', function (): void {
    $c = attSchool('abs-gamma', 8003, $this->otp);
    $auth = $c['s']->auth;
    $today = attToday();
    $first = $this->postJson('/api/v1/attendance/sessions', attSession($c, ['PRESENT', 'PRESENT', 'PRESENT']), $c['teacherAuth'])->assertCreated()->json();
    $r1 = collect($first['records'])->firstWhere('studentId', $c['students'][0]);
    expect($r1['version'])->toBe(0)->and($r1['source'])->toBe('MANUAL');

    // The office corrects student 1 to ABSENT: the record is locked against teachers.
    $this->patchJson("/api/v1/attendance/records/{$r1['id']}", ['status' => 'ABSENT'], $auth)->assertOk()->assertJsonPath('status', 'ABSENT')->assertJsonPath('version', 1);
    $this->patchJson("/api/v1/attendance/records/{$r1['id']}", ['status' => 'PRESENT'], $c['teacherAuth'])->assertStatus(409)->assertJsonPath('code', 'record-locked');
    // Stale If-Match → 412.
    $this->patchJson("/api/v1/attendance/records/{$r1['id']}", ['status' => 'LATE'], [...$auth, 'If-Match' => '"0"'])->assertStatus(412);
    // A teacher's resubmission keeps the admin's value; the others change.
    $this->postJson('/api/v1/attendance/sessions', attSession($c, ['PRESENT', 'ABSENT', 'PRESENT']), $c['teacherAuth'])->assertCreated();
    $records = collect($this->getJson("/api/v1/attendance/sessions?classId={$c['s']->classes['G1-A']}&from={$today->toDateString()}&to={$today->toDateString()}", $auth)
        ->assertOk()->json('0.records'))->pluck('status', 'studentId');
    expect($records[$c['students'][0]])->toBe('ABSENT')->and($records[$c['students'][1]])->toBe('ABSENT');
    expect(DB::table('platform_outbox_event')->where('event_type', 'attendance.recorded')->count())->toBeGreaterThanOrEqual(3);

    // Staff check-in: own record; others only by the office.
    $in = $this->postJson('/api/v1/staff-attendance', ['direction' => 'IN'], $c['teacherAuth'])->assertOk()->json();
    expect($in['staffId'])->toBe($c['teacher'])->and($in['checkIn'])->not->toBeNull()->and($in['onDate'])->toBe($today->toDateString());
    $this->postJson('/api/v1/staff-attendance', ['direction' => 'OUT'], $c['teacherAuth'])->assertOk();
    $other = attStaff($c['s'], 'موظف', '+201080030007');
    $this->postJson('/api/v1/staff-attendance', ['staffId' => $other, 'direction' => 'IN'], $c['teacherAuth'])->assertForbidden();
    $this->postJson('/api/v1/staff-attendance', ['staffId' => $other, 'direction' => 'IN'], $auth)->assertOk();
    $this->postJson('/api/v1/staff-attendance', ['direction' => 'IN', 'qrPayload' => 'x'], $auth)->assertStatus(422)->assertJsonPath('code', 'staff-badge-unsupported');
    $list = $this->getJson("/api/v1/staff-attendance?from={$today->toDateString()}&to={$today->toDateString()}", $auth)->assertOk()->json();
    expect(array_column($list, 'staffId'))->toEqualCanonicalizing([$c['teacher'], $other])
        ->and(collect($list)->firstWhere('staffId', $c['teacher'])['checkOut'])->not->toBeNull();
    // Teachers check in but do not list staff attendance.
    $this->getJson('/api/v1/staff-attendance', $c['teacherAuth'])->assertForbidden();
});
