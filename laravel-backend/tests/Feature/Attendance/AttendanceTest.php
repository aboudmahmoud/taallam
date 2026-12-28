<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| Attendance (Kotlin AbsenceNotificationIT, minus the delayed alert, which has its own test): excuses, QR arrival,
| data scope, admin corrections locking records, staff check-in and the offline ops and collections.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('turns absences into excuses and late arrivals and keeps each viewer to their scope', function (): void {
    $c = AttendanceClass::setup('abs-beta', 8002, $this->otp);
    $auth = $c['s']->auth;
    $today = AttendanceClass::today();
    $classId = $c['s']->classes['G1-A'];
    $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['ABSENT', 'ABSENT', 'PRESENT']), $c['teacherAuth'])->assertCreated()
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
    $this->getJson('/api/v1/attendance/summary', $parent1)->assertOk()->assertJsonCount(1);
    $this->getJson('/api/v1/attendance/summary', $auth)->assertStatus(422)->assertJsonPath('code', 'owner-required');

    // A teacher who does not teach the class cannot take its attendance; nobody records tomorrow.
    $stranger = AttendanceClass::staff($c['s'], 'معلم آخر', '+201080020008', true);
    $strangerAuth = AttendanceClass::teacherAuth($c['s'], $c['tenantId'], 'abs-beta', $stranger, '+201080020008', $this->otp);
    $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['PRESENT', 'PRESENT', 'PRESENT']), $strangerAuth)->assertNotFound();
    $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['PRESENT', 'PRESENT', 'PRESENT'], $today->addDay()), $c['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'future-date');
    $this->postJson('/api/v1/attendance/sessions', [...AttendanceClass::session($c, ['PRESENT', 'PRESENT', 'PRESENT']), 'mode' => 'PERIOD'], $c['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'period-required');
    $this->postJson('/api/v1/attendance/sessions', [...AttendanceClass::session($c, ['PRESENT', 'PRESENT', 'PRESENT']), 'mode' => 'WEEKLY'], $c['teacherAuth'])->assertStatus(400);
});

it('locks admin corrections against teachers and records staff check-in', function (): void {
    $c = AttendanceClass::setup('abs-gamma', 8003, $this->otp);
    $auth = $c['s']->auth;
    $today = AttendanceClass::today();
    $first = $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['PRESENT', 'PRESENT', 'PRESENT']), $c['teacherAuth'])->assertCreated()->json();
    $r1 = collect($first['records'])->firstWhere('studentId', $c['students'][0]);
    expect($r1['version'])->toBe(0)->and($r1['source'])->toBe('MANUAL');

    // The office corrects student 1 to ABSENT: the record is locked against teachers.
    $this->patchJson("/api/v1/attendance/records/{$r1['id']}", ['status' => 'ABSENT'], $auth)->assertOk()->assertJsonPath('status', 'ABSENT')->assertJsonPath('version', 1);
    $this->patchJson("/api/v1/attendance/records/{$r1['id']}", ['status' => 'PRESENT'], $c['teacherAuth'])->assertStatus(409)->assertJsonPath('code', 'record-locked');
    // Stale If-Match → 412.
    $this->patchJson("/api/v1/attendance/records/{$r1['id']}", ['status' => 'LATE'], [...$auth, 'If-Match' => '"0"'])->assertStatus(412);
    // A teacher's resubmission keeps the admin's value; the others change.
    $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['PRESENT', 'ABSENT', 'PRESENT']), $c['teacherAuth'])->assertCreated();
    $records = collect($this->getJson("/api/v1/attendance/sessions?classId={$c['s']->classes['G1-A']}&from={$today->toDateString()}&to={$today->toDateString()}", $auth)
        ->assertOk()->json('0.records'))->pluck('status', 'studentId');
    expect($records[$c['students'][0]])->toBe('ABSENT')->and($records[$c['students'][1]])->toBe('ABSENT');
    expect(DB::table('platform_outbox_event')->where('event_type', 'attendance.recorded')->count())->toBeGreaterThanOrEqual(3);

    // Staff check-in: own record; others only by the office.
    $in = $this->postJson('/api/v1/staff-attendance', ['direction' => 'IN'], $c['teacherAuth'])->assertOk()->json();
    expect($in['staffId'])->toBe($c['teacher'])->and($in['checkIn'])->not->toBeNull()->and($in['onDate'])->toBe($today->toDateString());
    $this->postJson('/api/v1/staff-attendance', ['direction' => 'OUT'], $c['teacherAuth'])->assertOk();
    $other = AttendanceClass::staff($c['s'], 'موظف', '+201080030007');
    $this->postJson('/api/v1/staff-attendance', ['staffId' => $other, 'direction' => 'IN'], $c['teacherAuth'])->assertForbidden();
    $this->postJson('/api/v1/staff-attendance', ['staffId' => $other, 'direction' => 'IN'], $auth)->assertOk();
    $this->postJson('/api/v1/staff-attendance', ['direction' => 'IN', 'qrPayload' => 'x'], $auth)->assertStatus(422)->assertJsonPath('code', 'staff-badge-unsupported');
    $list = $this->getJson("/api/v1/staff-attendance?from={$today->toDateString()}&to={$today->toDateString()}", $auth)->assertOk()->json();
    expect(array_column($list, 'staffId'))->toEqualCanonicalizing([$c['teacher'], $other])
        ->and(collect($list)->firstWhere('staffId', $c['teacher'])['checkOut'])->not->toBeNull();
    // Teachers check in but do not list staff attendance.
    $this->getJson('/api/v1/staff-attendance', $c['teacherAuth'])->assertForbidden();
});

it('replays offline attendance ops once and serves rosters and sessions for offline use', function (): void {
    $c = AttendanceClass::setup('abs-delta', 8004, $this->otp);
    $auth = $c['s']->auth;
    $today = AttendanceClass::today();
    $now = static fn (): string => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'); // microseconds, like Instant.now()
    $first = $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['PRESENT', 'PRESENT', 'PRESENT']), $c['teacherAuth'])->assertCreated()->json();
    $r1 = collect($first['records'])->firstWhere('studentId', $c['students'][0]);
    // The office corrects student 1 to ABSENT: the record is locked against teachers.
    $this->patchJson("/api/v1/attendance/records/{$r1['id']}", ['status' => 'ABSENT'], $auth)->assertOk();

    // Offline ops from the teacher's phone.
    $submitOp = ['opId' => (string) Str::uuid7(), 'type' => 'attendance.submit', 'createdAt' => $now(), 'payload' => AttendanceClass::session($c, ['PRESENT', 'ABSENT', 'PRESENT'])];
    $updateOp = ['opId' => (string) Str::uuid7(), 'type' => 'attendance.update', 'createdAt' => $now(), 'payload' => ['recordId' => $r1['id'], 'status' => 'PRESENT']];
    $forbiddenOp = ['opId' => (string) Str::uuid7(), 'type' => 'payment.cash', 'createdAt' => $now(), 'payload' => new stdClass];
    $checkOp = ['opId' => (string) Str::uuid7(), 'type' => 'staff.check', 'createdAt' => $now(), 'payload' => ['direction' => 'IN']];
    $results = $this->postJson('/api/v1/sync/ops', [$submitOp, $updateOp, $forbiddenOp, $checkOp], $c['teacherAuth'])->assertOk()->json();
    expect(array_column($results, 'status'))->toBe(['APPLIED', 'CONFLICT', 'REJECTED', 'APPLIED'])
        ->and($results[0]['opId'])->toBe($submitOp['opId'])
        ->and($results[1]['serverVersion']['status'])->toBe('ABSENT') // the admin's value stands
        ->and($results[2]['problem'])->toBe(['status' => 422, 'code' => 'unsupported-op', 'detail' => 'Operation payment.cash is not supported'])
        ->and($results[3]['result']['staffId'])->toBe($c['teacher']);

    // Replaying the batch (lost response) answers DUPLICATE with the first outcome.
    $replay = $this->postJson('/api/v1/sync/ops', [$submitOp], $c['teacherAuth'])->assertOk()->json();
    expect($replay[0]['status'])->toBe('DUPLICATE')->and($replay[0]['result']['records'])->toHaveCount(3);
    $records = collect($this->getJson("/api/v1/attendance/sessions?classId={$c['s']->classes['G1-A']}&from={$today->toDateString()}&to={$today->toDateString()}", $auth)
        ->assertOk()->json('0.records'))->pluck('status', 'studentId');
    expect($records[$c['students'][0]])->toBe('ABSENT')->and($records[$c['students'][1]])->toBe('ABSENT');
    // A payload that does not bind is rejected, not a server error; a batch over 100 ops is refused whole.
    $bad = ['opId' => (string) Str::uuid7(), 'type' => 'attendance.update', 'createdAt' => $now(), 'payload' => ['recordId' => 'nope']];
    $this->postJson('/api/v1/sync/ops', [$bad], $c['teacherAuth'])->assertOk()->assertJsonPath('0.problem.code', 'malformed-payload')->assertJsonPath('0.problem.status', 400);
    $this->postJson('/api/v1/sync/ops', array_fill(0, 101, $bad), $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'too-many-ops');
    // Op ids are per user: the office may use the same id for its own op.
    $this->postJson('/api/v1/sync/ops', [[...$submitOp, 'payload' => AttendanceClass::session($c, ['ABSENT', 'ABSENT', 'ABSENT'])]], $auth)->assertOk()->assertJsonPath('0.status', 'APPLIED');

    // Rosters for offline use: a snapshot with a content hash as the cursor.
    $rosters = $this->getJson('/api/v1/sync/rosters', $c['teacherAuth'])->assertOk()->json();
    expect($rosters['items'])->toHaveCount(1)
        ->and(array_column($rosters['items'][0]['students'], 'id'))->toEqualCanonicalizing($c['students'])
        ->and($rosters['items'][0]['onDate'])->toBe($today->toDateString());
    $this->getJson("/api/v1/sync/rosters?since={$rosters['nextCursor']}", $c['teacherAuth'])->assertOk()->assertJsonPath('items', []);
    // The office has no teacher scope: nothing to sync.
    $this->getJson('/api/v1/sync/rosters', $auth)->assertOk()->assertJsonPath('items', []);

    // Sessions changed since the cursor.
    $sessions = $this->getJson('/api/v1/sync/attendance', $c['teacherAuth'])->assertOk()->json();
    expect($sessions['items'])->toHaveCount(1)->and($sessions['items'][0]['records'])->toHaveCount(3);
    $this->getJson("/api/v1/sync/attendance?since={$sessions['nextCursor']}", $c['teacherAuth'])->assertOk()->assertJsonPath('items', []);
    // A parent has no attendance:record:create.
    $parent = ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], 'abs-delta', $c['parents'][0], $this->otp)];
    $this->getJson('/api/v1/sync/rosters', $parent)->assertForbidden();
    $this->postJson('/api/v1/sync/ops', [$submitOp], $parent)->assertOk()->assertJsonPath('0.status', 'REJECTED')->assertJsonPath('0.problem.code', 'forbidden');
});
