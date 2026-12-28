<?php

declare(strict_types=1);

/*
 * Ports of PrerequisiteIT (AT-11.2) and OnboardingIT's university part (AT-11.1): a university onboarded with its template
 * alone runs registration with prerequisites, credit limits, clashes, a waitlist, letters and standing.
 */

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Backoffice\Onboarding;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('blocks registration until the and/or prerequisites are met with the required grades', function (): void {
    $owner = Onboarding::onboard(Onboarding::operator($this->otp), 'pre-uni', 'UNIVERSITY', '+201000099040', $this->otp);
    $s = Onboarding::seeded($owner);
    $terms = $s->termIds;
    $course = fn (string $code, ?array $pre = null, int $credits = 3): TestResponse => $this->postJson('/api/v1/university/courses', [
        'departmentNodeId' => $s->grades['CS'], 'code' => $code, 'title' => ['ar' => $code], 'creditHours' => $credits, 'prerequisite' => $pre,
    ], $owner);
    $ids = [];
    foreach (['MATH101', 'CS101', 'CS102'] as $c) {
        $ids[$c] = (string) $course($c)->assertCreated()->json('id');
    }
    $rule = ['all' => [['course' => 'MATH101', 'minGrade' => 'C'], ['any' => [['course' => 'CS101'], ['course' => 'CS102']]]]];
    $course('CS200', ['course' => 'NOPE1'])->assertStatus(422)->assertJsonPath('code', 'unknown-course');
    $course('CS200', ['al' => []])->assertStatus(422)->assertJsonPath('code', 'invalid-prerequisite');
    $course('cs101')->assertStatus(409)->assertJsonPath('code', 'duplicate-code');
    $advanced = (string) $course('CS201', $rule)->assertCreated()->json('id');
    expect($this->getJson('/api/v1/university/courses?q=cs2', $owner)->assertOk()->json('*.code'))->toBe(['CS201']);
    // A prerequisite may not lead back to its own course.
    $this->putJson("/api/v1/university/courses/{$ids['CS101']}", [
        'departmentNodeId' => $s->grades['CS'], 'code' => 'CS101', 'title' => ['ar' => 'x'], 'creditHours' => 3, 'prerequisite' => ['course' => 'CS201'],
    ], $owner)->assertStatus(422)->assertJsonPath('code', 'prerequisite-cycle');

    $section = fn (string $courseId, string $term, string $code = '01', ?int $day = null): string => (string) $this->postJson('/api/v1/university/sections', [
        'courseId' => $courseId, 'termId' => $term, 'code' => $code, 'capacity' => 30,
        'meetings' => $day === null ? [] : [['dayOfWeek' => $day, 'startsAt' => '09:00', 'endsAt' => '11:00']],
    ], $owner)->assertCreated()->json('id');
    $student = People::createStudent($s, 'سلمى عادل', '2006-01-01');
    $register = fn (string $sectionId): TestResponse => $this->postJson('/api/v1/university/registrations', ['sectionId' => $sectionId, 'studentId' => $student],
        $owner + ['Idempotency-Key' => (string) Str::uuid()]);
    $finish = function (string $sectionId, string $letter) use ($register, $student, $owner): void {
        $register($sectionId)->assertCreated();
        $this->postJson("/api/v1/university/sections/{$sectionId}/grades", [['studentId' => $student, 'letter' => $letter]], $owner)->assertOk();
    };
    $target = $section($advanced, $terms[1]);

    expect($register($target)->assertStatus(422)->json('missing'))->toBe(['MATH101 (C)', 'CS101 / CS102']);
    $finish($section($ids['MATH101'], $terms[0]), 'D');
    $finish($section($ids['CS102'], $terms[0]), 'B');
    expect($register($target)->assertStatus(422)->json('missing'))->toBe(['MATH101 (C)']);

    // Repeating the course with a C opens it.
    $finish($section($ids['MATH101'], $terms[1]), 'C');
    expect($register($target)->assertCreated()->json('status'))->toBe('REGISTERED');

    // Credit limit and clashes are checked too.
    $heavy = (string) $course('CS300', credits: 16)->assertCreated()->json('id');
    $register($section($heavy, $terms[1]))->assertStatus(422)->assertJsonPath('code', 'credit-limit')->assertJsonPath('limit', 18);
    $a = (string) $course('CS301')->assertCreated()->json('id');
    $b = (string) $course('CS302')->assertCreated()->json('id');
    $register($section($a, $terms[1], day: 2))->assertCreated();
    $register($section($b, $terms[1], day: 2))->assertStatus(422)->assertJsonPath('code', 'time-clash')->assertJsonPath('course', 'CS301');

    // The record: repeat policy LATEST counts the C, not the D.
    $standing = $this->getJson("/api/v1/university/students/{$student}/standing", $owner)->assertOk()->json();
    expect($standing['terms'])->toHaveCount(2)->and($standing['creditsAttempted'])->toBe(9.0)->and($standing['creditsEarned'])->toBe(6.0)
        ->and($standing['standing'])->toBe('GOOD')->and($standing['maxCredits'])->toBe(18);
});

it('registers with a waitlist, enters letters and computes the standing', function (): void {
    $op = Onboarding::operator($this->otp);
    $owner = Onboarding::onboard($op, 'ob-uni', 'UNIVERSITY', '+201000099020', $this->otp);
    $s = Onboarding::seeded($owner);
    $tenantId = Onboarding::tenantId('ob-uni');
    $today = CarbonImmutable::now('Africa/Cairo')->toDateString();
    $term = collect($this->getJson("/api/v1/academic-years/{$s->yearId}/terms", $owner)->assertOk()->json())->first(static fn (array $t): bool => $t['endsOn'] >= $today)['id'];
    expect($this->getJson('/api/v1/university/rules', $owner)->assertOk()->json('maxCredits'))->toBe(18);
    $doctor = AttendanceClass::staff($s, 'د. هالة', '+201000099021');
    $instructor = AttendanceClass::teacherAuth($s, $tenantId, 'ob-uni', $doctor, '+201000099021', $this->otp);
    $course = $this->postJson('/api/v1/university/courses', ['departmentNodeId' => $s->grades['MATH'], 'code' => 'math101', 'title' => ['ar' => 'تفاضل 1'], 'creditHours' => 3], $owner)
        ->assertCreated();
    expect($course->json('code'))->toBe('MATH101')->and($course->json('creditHours'))->toBe(3.0);
    $section = fn (string $code, int $day = 1): TestResponse => $this->postJson('/api/v1/university/sections', [
        'courseId' => $course->json('id'), 'termId' => $term, 'code' => $code, 'instructorId' => $doctor, 'capacity' => 1,
        'meetings' => [['dayOfWeek' => $day, 'startsAt' => '09:00', 'endsAt' => '10:30']],
    ], $owner);
    $sec = (string) $section('01')->assertCreated()->json('id');
    $section('02')->assertStatus(409)->assertJsonPath('code', 'instructor-busy');
    $section('01', 3)->assertStatus(409)->assertJsonPath('code', 'duplicate-code');
    expect($this->getJson("/api/v1/university/sections?termId={$term}", $owner)->assertOk()->json('0.instructorName.ar'))->toBe('د. هالة');

    $role = collect($this->getJson('/api/v1/roles', $owner)->assertOk()->json())->firstWhere('key', 'student')['id'];
    $students = [];
    foreach ([['كريم سامي', '+201000099022'], ['نورا حسن', '+201000099023']] as [$name, $phone]) {
        $id = People::createStudent($s, $name, '2006-03-01');
        $this->postJson('/api/v1/users', [
            'displayName' => $name, 'phone' => $phone, 'personType' => 'STUDENT', 'personId' => $id, 'roles' => [['roleId' => $role, 'scopeType' => 'SELF', 'scopeId' => $id]],
        ], $owner)->assertCreated();
        $students[] = [$id, ['Authorization' => 'Bearer '.Provisioning::otpToken($tenantId, 'ob-uni', $phone, $this->otp)]];
    }
    $register = fn (array $auth): TestResponse => $this->postJson('/api/v1/university/registrations', ['sectionId' => $sec], $auth + ['Idempotency-Key' => (string) Str::uuid()]);
    // A student may not read the academic years, only choose among their terms.
    $this->getJson('/api/v1/academic-years', $students[0][1])->assertForbidden();
    expect(array_column($this->getJson('/api/v1/university/terms', $students[0][1])->assertOk()->json(), 'id'))->toContain($term);
    $register($students[0][1])->assertStatus(422)->assertJsonPath('code', 'registration-closed');
    $now = CarbonImmutable::now('UTC');
    $this->putJson("/api/v1/university/registration-windows/{$term}", [
        'opensAt' => $now->subMinute()->toIso8601ZuluString(), 'closesAt' => $now->addDay()->toIso8601ZuluString(), 'withdrawUntil' => $now->addDays(2)->toIso8601ZuluString(),
    ], $owner)->assertOk();
    $this->putJson("/api/v1/university/registration-windows/{$term}", [
        'opensAt' => $now->toIso8601ZuluString(), 'closesAt' => $now->subDay()->toIso8601ZuluString(), 'withdrawUntil' => $now->toIso8601ZuluString(),
    ], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-dates');
    $first = $register($students[0][1])->assertCreated();
    expect($first->json('status'))->toBe('REGISTERED');
    $register($students[0][1])->assertStatus(409);
    $second = $register($students[1][1])->assertCreated();
    expect($second->json('status'))->toBe('WAITLISTED')->and($second->json('waitlistPosition'))->toBe(1);
    $this->postJson("/api/v1/university/registrations/{$first->json('id')}/drop", [], $students[1][1])->assertNotFound();

    expect($this->postJson("/api/v1/university/registrations/{$first->json('id')}/drop", [], $students[0][1])->assertOk()->json('status'))->toBe('DROPPED');
    expect($this->getJson('/api/v1/university/registrations', $students[1][1])->assertOk()->json('*.status'))->toBe(['REGISTERED']);
    Onboarding::drain();
    expect(json_encode($this->getJson('/api/v1/notifications', $students[1][1])->assertOk()->json(), JSON_UNESCAPED_UNICODE))->toContain('تفاضل 1');

    $grades = [['studentId' => $students[1][0], 'letter' => 'B']];
    $this->postJson("/api/v1/university/sections/{$sec}/grades", $grades, $students[1][1])->assertForbidden();
    $this->postJson("/api/v1/university/sections/{$sec}/grades", [['studentId' => $students[1][0], 'letter' => 'Q']], $instructor)->assertStatus(422)->assertJsonPath('code', 'invalid-letter');
    expect($this->postJson("/api/v1/university/sections/{$sec}/grades", $grades, $instructor)->assertOk()->json('0.finalLetter'))->toBe('B');
    $standing = $this->getJson("/api/v1/university/students/{$students[1][0]}/standing", $students[1][1])->assertOk()->json();
    expect($standing['cumulativeGpa'])->toBe(3.0)->and($standing['creditsEarned'])->toBe(3.0)->and($standing['standing'])->toBe('GOOD');
    $this->getJson("/api/v1/university/students/{$students[1][0]}/standing", $students[0][1])->assertNotFound();
    expect($this->getJson("/api/v1/university/students/{$students[1][0]}/standing", $instructor)->assertOk()->json('standing'))->toBe('GOOD');

    // The rules are the university's own.
    $this->putJson('/api/v1/university/rules', ['maxCredits' => 10, 'probationMaxCredits' => 12], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-credits');
    expect($this->putJson('/api/v1/university/rules', ['maxCredits' => 21, 'repeatPolicy' => 'BEST'], $owner)->assertOk()->json('maxCredits'))->toBe(21)
        ->and($this->getJson('/api/v1/university/rules', $owner)->assertOk()->json('repeatPolicy'))->toBe('BEST');
    $this->putJson('/api/v1/university/rules', ['maxCredits' => 21], $students[0][1])->assertForbidden();
});
