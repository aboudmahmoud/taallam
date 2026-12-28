<?php

declare(strict_types=1);

use App\Platform\Outbox\OutboxRelay;
use Illuminate\Support\Facades\DB;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| R27.1 (Kotlin EngagementIT): engagement includes what a student read and the class days on which they used the app,
| and the level of a subject carries the letter of the school's scale. Two items are published to the class; Sara
| opens one of them.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it("brings reading, app use and letters into the student's analytics", function (): void {
    $code = 'anl-engage';
    $tenant = Provisioning::provision($code, '+201000009401');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, '+201000009401', $this->otp)];
    $today = AttendanceClass::today();
    $s = School::setup($owner, $today->subDays(30)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
    $teacher = AttendanceClass::staff($s, 'المعلمة هدى', '+2010930009', true);
    $assignment = $this->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes['G1-A'],
        'validFrom' => $today->subDays(30)->toDateString(),
    ], $owner)->assertCreated()->json('id');
    $teacherAuth = AttendanceClass::teacherAuth($s, $tenant->id, $code, $teacher, '+2010930009', $this->otp);
    $sara = People::createStudent($s, 'سارة');
    $ali = People::createStudent($s, 'علي'); // never signs in
    foreach ([$sara, $ali] as $id) {
        People::enroll($s, $id, 'G1-A', $today->subDays(30)->toDateString());
    }
    $role = collect($this->getJson('/api/v1/roles', $owner)->assertOk()->json())->firstWhere('key', 'student')['id'];
    $this->postJson('/api/v1/users', [
        'displayName' => 'سارة', 'phone' => '+2010930011', 'personType' => 'STUDENT', 'personId' => $sara, 'roles' => [['roleId' => $role, 'scopeType' => 'SELF', 'scopeId' => $sara]],
    ], $owner)->assertCreated();
    $saraAuth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, '+2010930011', $this->otp)];
    Provisioning::otpToken($tenant->id, $code, '+2010930011', $this->otp); // a second sign-in on the same day counts once

    $items = array_map(function (string $title) use ($s, $teacherAuth): string {
        $id = (string) $this->postJson('/api/v1/content', [
            'title' => ['ar' => $title], 'kind' => 'DOC', 'subjectId' => $s->subjects['MATH'],
            'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $title]]]]],
        ], $teacherAuth)->assertCreated()->json('id');
        $this->postJson("/api/v1/content/{$id}/publish", ['classIds' => [$s->classes['G1-A']]], $teacherAuth)->assertOk();

        return $id;
    }, ['الكسور', 'الجمع']);
    $this->getJson("/api/v1/content/{$items[0]}", $saraAuth)->assertOk();
    $this->getJson("/api/v1/content/{$items[0]}", $saraAuth)->assertOk();
    $this->getJson("/api/v1/content/{$items[0]}/offline-package", $saraAuth)->assertOk();
    // Staff opening an item is not a student reading it.
    $this->getJson("/api/v1/content/{$items[1]}", $teacherAuth)->assertOk();
    expect(GradingClass::asSystem($tenant->id, static fn (): array => [DB::table('content_content_view')->count(), DB::table('identity_student_activity')->count()]))->toBe([1, 1]);

    $this->postJson('/api/v1/attendance/sessions', [
        'classSectionId' => $s->classes['G1-A'], 'onDate' => $today->toDateString(), 'mode' => 'DAILY',
        'records' => [['studentId' => $sara, 'status' => 'PRESENT'], ['studentId' => $ali, 'status' => 'PRESENT']],
    ], $owner)->assertCreated();
    // A letter scale for the year: 90 and above is A, 50 to 89.99 is C.
    $this->postJson('/api/v1/grading-schemes', [
        'academicYearId' => $s->yearId, 'scaleKind' => 'LETTER', 'passThreshold' => 50, 'rounding' => 'HALF_UP', 'decimals' => 2,
        'categories' => [['key' => 'QUIZ', 'name' => ['ar' => 'اختبار'], 'weight' => 100, 'aggregation' => 'AVERAGE']],
        'bands' => [['minPct' => 90, 'maxPct' => 100, 'letter' => 'A'], ['minPct' => 50, 'maxPct' => 89.99, 'letter' => 'C'], ['minPct' => 0, 'maxPct' => 49.99, 'letter' => 'F']],
    ], $owner)->assertCreated();
    $period = collect($this->getJson("/api/v1/academic-years/{$s->yearId}/grading-periods", $owner)->assertOk()->json())
        ->first(static fn (array $p): bool => $p['startsOn'] <= $today->toDateString() && $p['endsOn'] >= $today->toDateString())['id'];
    $a = $this->postJson('/api/v1/assessments', [
        'teachingAssignmentId' => $assignment, 'categoryKey' => 'QUIZ', 'gradingPeriodId' => $period, 'title' => ['ar' => 'اختبار'], 'heldOn' => $today->toDateString(), 'maxMarks' => 10,
    ], $teacherAuth)->assertCreated()->json('id');
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $sara, 'value' => 9.5], ['studentId' => $ali, 'value' => 6]], $teacherAuth)->assertOk();
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'SUBMIT'], $teacherAuth)->assertOk();
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'APPROVE'], $owner)->assertOk();
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'PUBLISH'], $owner)->assertOk();
    while (resolve(OutboxRelay::class)->relayOnce() > 0);

    $engagement = fn (string $student): array => $this->getJson("/api/v1/analytics/students/{$student}/engagement?bucket=WEEK", $owner)->assertOk()->json();
    $letter = fn (string $student): string => $this->getJson("/api/v1/analytics/students/{$student}/subjects?periodKind=RANGE", $owner)->assertOk()->json('subjects.0.letter');
    $check = function () use ($engagement, $letter, $sara, $ali): void {
        $e = $engagement($sara);
        expect($e['components']['contentViews'])->toEqual(50.0)->and($e['components']['appUsage'])->toEqual(100.0)->and($e['components']['attendance'])->toEqual(100.0)
            // Attendance 100 (32), exams 100 (24), reading 50 (12), app use 100 (8); no homework was due.
            ->and($e['score'])->toEqualWithDelta((3200 + 2400 + 600 + 800) / 76.0, 0.01);
        $week = $e['series'][count($e['series']) - 1];
        expect($week['contentViews'])->toBe(1)->and($week['appActiveDays'])->toBe(1);
        // Someone who never signed in is not measured on reading or app use: the score rests on the rest.
        $c = $engagement($ali)['components'];
        expect($c['appUsage'])->toBeNull()->and($c['contentViews'])->toBeNull()->and($c['attendance'])->toEqual(100.0)
            ->and($letter($sara))->toBe('A')->and($letter($ali))->toBe('C');
    };
    $check();
    $job = $this->postJson('/api/v1/analytics/rebuild', [], $owner)->assertStatus(202)->json('id');
    $this->getJson("/api/v1/jobs/{$job}", $owner)->assertOk()->assertJsonPath('status', 'SUCCEEDED');
    $check();
});
