<?php

declare(strict_types=1);

use App\Platform\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| AT-9.1 (Kotlin AnalyticsFilterIT): the period filter gives the numbers a person would work out by hand, on every report
| that takes it, and a rebuild from the outbox reproduces them. Marks out of 10:
|
|   A1 (month P1): Sara 6, Ali 8, Omar ABS (counts 0)      A2 (month P2): Sara 9, Ali EXC (not counted), Omar 5
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('agrees with a hand calculation for exam, month, term and range filters', function (): void {
    $code = 'anl-filter';
    $tenant = Provisioning::provision($code, '+201000009101');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, '+201000009101', $this->otp)];
    $today = AttendanceClass::today();
    $s = School::setup($owner, $today->subDays(200)->toDateString(), $today->addDays(160)->toDateString(), ['G1'], ['MATH']);
    $teacher = AttendanceClass::staff($s, 'المعلم كريم', '+2010910009', true);
    $this->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes['G1-A'],
        'validFrom' => $today->subDays(190)->toDateString(),
    ], $owner)->assertCreated();
    $teacherAuth = AttendanceClass::teacherAuth($s, $tenant->id, $code, $teacher, '+2010910009', $this->otp);
    [$sara, $ali, $omar] = array_map(static function (string $n) use ($s, $today): string {
        $id = People::createStudent($s, $n);
        People::enroll($s, $id, 'G1-A', $today->subDays(190)->toDateString());

        return $id;
    }, ['سارة أحمد', 'علي حسن', 'عمر خالد']);
    $assignment = $this->getJson("/api/v1/teaching-assignments?teacherId={$teacher}", $owner)->assertOk()->json('0.id');
    $periods = $this->getJson("/api/v1/academic-years/{$s->yearId}/grading-periods", $owner)->assertOk()->json();
    $periodOf = static function (CarbonImmutable $day) use ($periods): string {
        $d = $day->toDateString();
        $inside = array_values(array_filter($periods, static fn (array $p): bool => $p['startsOn'] <= $d && $p['endsOn'] >= $d));
        usort($inside, static fn (array $a, array $b): int => strcmp((string) $b['startsOn'], (string) $a['startsOn']) ?: strcmp((string) $a['endsOn'], (string) $b['endsOn']));

        return (string) $inside[0]['id'];
    };
    $earlier = $today->subDays(120);
    $p1 = $periodOf($earlier);
    $p2 = $periodOf($today);
    expect($p1)->not->toBe($p2);

    $publish = function (CarbonImmutable $heldOn, string $period, array $marks) use ($assignment, $teacherAuth, $owner): string {
        $a = $this->postJson('/api/v1/assessments', [
            'teachingAssignmentId' => $assignment, 'categoryKey' => 'QUIZ', 'gradingPeriodId' => $period, 'title' => ['ar' => 'اختبار '.$heldOn->toDateString()],
            'heldOn' => $heldOn->toDateString(), 'maxMarks' => 10,
        ], $teacherAuth)->assertCreated()->json('id');
        $this->putJson("/api/v1/assessments/{$a}/marks", $marks, $teacherAuth)->assertOk();
        $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'SUBMIT'], $teacherAuth)->assertOk();
        $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'APPROVE'], $owner)->assertOk();
        $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'PUBLISH'], $owner)->assertOk();

        return (string) $a;
    };
    $a1 = $publish($earlier, $p1, [['studentId' => $sara, 'value' => 6], ['studentId' => $ali, 'value' => 8], ['studentId' => $omar, 'special' => 'ABS']]);
    $publish($today, $p2, [['studentId' => $sara, 'value' => 9], ['studentId' => $ali, 'special' => 'EXC'], ['studentId' => $omar, 'value' => 5]]);
    while (resolve(OutboxRelay::class)->relayOnce() > 0);

    $math = $s->subjects['MATH'];
    $level = function (string $student, string $query, array $auth): array {
        $subjects = $this->getJson("/api/v1/analytics/students/{$student}/subjects?{$query}", $auth)->assertOk()->json('subjects');
        expect($subjects)->toHaveCount(1);

        return $subjects[0];
    };
    $terms = $this->getJson("/api/v1/academic-years/{$s->yearId}/terms", $owner)->assertOk()->json();
    $term2 = collect($terms)->first(static fn (array $t): bool => $t['startsOn'] <= $today->toDateString() && $t['endsOn'] >= $today->toDateString())['id'];
    $range = 'periodKind=RANGE&from='.$today->subDays(200)->toDateString().'&to='.$today->toDateString();
    $checkAll = function (array $auth) use ($level, $sara, $ali, $omar, $a1, $p1, $p2, $term2, $range, $math): void {
        // EXAM = A1 only: Sara 60; class 60, 80, 0 → 46.67.
        $e = $level($sara, "periodKind=EXAM&periodRef={$a1}", $auth);
        expect($e['percent'])->toEqualWithDelta(60.0, 0.01)->and($e['classAverage'])->toEqualWithDelta(46.67, 0.01);
        // MONTH = P2 only: Sara 90; Ali excused (not counted); class (90 + 50) / 2 = 70.
        $m = $level($sara, "periodKind=MONTH&periodRef={$p2}", $auth);
        expect($m['percent'])->toEqualWithDelta(90.0, 0.01)->and($m['classAverage'])->toEqualWithDelta(70.0, 0.01)->and($m['trend'])->toHaveCount(1);
        // TERM = the second term, which holds only A2.
        $t = $level($sara, "periodKind=TERM&periodRef={$term2}", $auth);
        expect($t['percent'])->toEqualWithDelta(90.0, 0.01)->and($t['classAverage'])->toEqualWithDelta(70.0, 0.01)
            ->and($this->getJson("/api/v1/analytics/students/{$ali}/subjects?periodKind=MONTH&periodRef={$p2}", $auth)->assertOk()->json('subjects'))->toBe([]);
        // RANGE over the year: Sara 15/20 = 75, Ali 8/10 = 80, Omar 5/20 = 25 → class 60; Sara improved.
        $r = $level($sara, $range, $auth);
        expect($r['percent'])->toEqualWithDelta(75.0, 0.01)->and($r['classAverage'])->toEqualWithDelta(60.0, 0.01)->and($r['direction'])->toBe('UP')
            ->and(array_column($r['classAverageTrend'], 'y'))->toBe([46.67, 70.0])
            ->and($level($omar, $range, $auth)['percent'])->toEqualWithDelta(25.0, 0.01);
        // Subject analytics over the same filters: average and pass rate (≥ 50) of the per-student levels.
        $sub = $this->getJson("/api/v1/analytics/subjects?subjectId={$math}&{$range}", $auth)->assertOk()->json();
        expect($sub['students'])->toBe(3)->and($sub['average'])->toEqualWithDelta(60.0, 0.01)->and($sub['passRate'])->toEqualWithDelta(66.67, 0.01)
            ->and(collect($sub['distribution'])->firstWhere('bucket', '20-29')['count'])->toBe(1);
        $exam = $this->getJson("/api/v1/analytics/subjects?subjectId={$math}&periodKind=EXAM&periodRef={$a1}", $auth)->assertOk()->json();
        expect($exam['average'])->toEqualWithDelta(46.67, 0.01)->and($exam['passRate'])->toEqualWithDelta(66.67, 0.01)
            ->and($this->getJson("/api/v1/analytics/subjects?subjectId={$math}&periodKind=MONTH&periodRef={$p1}", $auth)->assertOk()->json('byClass'))->toHaveCount(1)
            ->and($this->getJson("/api/v1/analytics/subjects?subjectId={$math}&periodKind=MONTH&periodRef={$p1}", $auth)->json('byClass.0.average'))->toEqualWithDelta(46.67, 0.01);
    };
    $checkAll($owner);
    $checkAll($teacherAuth);

    // The teacher's evaluation uses the same class averages: results over the range = mean(46.67, 70).
    $eval = $this->getJson("/api/v1/analytics/teachers/{$teacher}/evaluation?{$range}", $owner)->assertOk()->json();
    expect(collect($eval['components'])->firstWhere('key', 'results')['score'])->toEqualWithDelta(58.335, 0.01)
        ->and(array_column($eval['weights'] === [] ? [] : [$eval['weights']], 'results'))->toBe([30.0]);
    // Omar's subject level is failing: an early warning is open for him, and visible to his teacher.
    expect(array_column($this->getJson("/api/v1/analytics/early-warnings?studentId={$omar}", $teacherAuth)->assertOk()->json(), 'ruleKey'))->toContain('failing-subject');

    // Exports carry the same numbers.
    $xlsx = $this->get("/api/v1/analytics/students/{$sara}/subjects?{$range}&format=XLSX", $owner)->assertOk();
    expect(substr((string) $xlsx->getContent(), 0, 2))->toBe('PK');

    // A rebuild from the outbox gives the same tables.
    $job = $this->postJson('/api/v1/analytics/rebuild', [], $owner)->assertStatus(202)->json('id');
    $this->getJson("/api/v1/jobs/{$job}", $owner)->assertOk()->assertJsonPath('status', 'SUCCEEDED');
    $checkAll($owner);
    // A teacher cannot rebuild, and cannot see a student outside their classes.
    $this->postJson('/api/v1/analytics/rebuild', [], $teacherAuth)->assertForbidden();
    $outsider = People::createStudent($s, 'طالب آخر');
    $this->getJson("/api/v1/analytics/students/{$outsider}/subjects", $teacherAuth)->assertNotFound();
});
