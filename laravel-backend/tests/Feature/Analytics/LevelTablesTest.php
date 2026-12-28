<?php

declare(strict_types=1);

use App\Modules\Analytics\Levels\LevelPeriods;
use App\Modules\Analytics\Levels\LevelTables;
use App\Platform\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| The level tables: students by subject, students by attendance, and teachers, week by week or month by month. The class
| has two tests (this week and last week) and two registers; expected figures are worked out by hand.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array<string, mixed> */
function levelsClass(string $code, int $base, CapturingOtpSender $otp): array
{
    $c = GradingClass::setup($code, $base, $otp);
    $today = AttendanceClass::today();
    [$s1, $s2, $s3] = $c['students'];
    // Last week 20, 10 and 5 of 20; this week 9, 8 of 10 and one excused.
    foreach ([[$today->subWeek(), 20, [20, 10, 5]], [$today, 10, [9, 8, null]]] as [$day, $max, $marks]) {
        $a = GradingClass::assessment($c, 'QUIZ', $max, ['heldOn' => $day->toDateString()]);
        test()->putJson("/api/v1/assessments/{$a}/marks", array_map(static fn (string $s, ?int $v): array => $v === null ? ['studentId' => $s, 'special' => 'EXC'] : ['studentId' => $s, 'value' => $v],
            [$s1, $s2, $s3], $marks), $c['teacherAuth'])->assertOk();
        GradingClass::publish($c, $a);
    }
    test()->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['PRESENT', 'ABSENT', 'EXCUSED'], $today->subWeek()), $c['owner'])->assertCreated();
    test()->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['PRESENT', 'LATE', 'ABSENT'], $today), $c['owner'])->assertCreated();
    while (resolve(OutboxRelay::class)->relayOnce() > 0);

    return [...$c, 'class' => $c['s']->classes['G1-A'], 'from' => $today->subWeek()->toDateString(), 'to' => $today->toDateString()];
}

it('shows the level of every student of a class by week', function (): void {
    $c = levelsClass('lvl-marks', 7401, $this->otp);
    [$s1, $s2, $s3] = $c['students'];
    $url = "/api/v1/analytics/levels/student-subjects?classId={$c['class']}&subjectId={$c['s']->subjects['MATH']}&bucket=WEEK&from={$c['from']}&to={$c['to']}";
    $r = $this->assertMatchesOpenApi($this->getJson($url, $c['owner']))->assertOk()->json();

    expect($r['periods'])->toHaveCount(2)->and(CarbonImmutable::parse($r['periods'][0]['startsOn'])->isSaturday())->toBeTrue()
        ->and(array_column($r['rows'], 'id'))->toBe([$s1, $s2, $s3]);
    [$first, $second, $third] = $r['rows'];
    expect(array_column($first['cells'], 'percent'))->toEqual([100.0, 90.0])->and($first['overall']['percent'])->toEqual(96.67)->and($first['overall']['level'])->toBe('EXCELLENT')->and($first['direction'])->toBe('DOWN')
        ->and(array_column($second['cells'], 'percent'))->toEqual([50.0, 80.0])->and($second['overall']['percent'])->toEqual(60.0)->and($second['overall']['level'])->toBe('ACCEPTABLE')->and($second['direction'])->toBe('UP')
        ->and($third['cells'][1])->toBe(['percent' => null, 'level' => null, 'marks' => null, 'attendance' => null, 'count' => 0])->and($third['overall']['level'])->toBe('WEAK')
        ->and(array_column($r['average']['cells'], 'percent'))->toEqual([58.33, 85.0]);

    // The teacher of the class sees the same; a parent only their own child, by subject.
    $this->getJson($url, $c['teacherAuth'])->assertOk()->assertJsonCount(3, 'rows');
    $parent = GradingClass::parentAuth($c, 0, $this->otp);
    $this->getJson($url, $parent)->assertNotFound();
    $this->assertMatchesOpenApi($this->getJson("/api/v1/analytics/levels/student-subjects?studentId={$s1}&bucket=MONTH", $parent))->assertOk()->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.id', $c['s']->subjects['MATH'])->assertJsonPath('rows.0.overall.percent', 96.67);
    $this->getJson("/api/v1/analytics/levels/student-subjects?studentId={$s2}", $parent)->assertNotFound();
});

it('shows the attendance of every student of a class', function (): void {
    $c = levelsClass('lvl-attend', 7402, $this->otp);
    [$s1, $s2, $s3] = $c['students'];
    $url = "/api/v1/analytics/levels/student-attendance?bucket=WEEK&from={$c['from']}&to={$c['to']}";
    $rows = array_column($this->assertMatchesOpenApi($this->getJson("{$url}&classId={$c['class']}", $c['owner']))->assertOk()->json('rows'), null, 'id');

    expect($rows[$s1]['overall'])->toMatchArray(['level' => 'EXCELLENT', 'count' => 2])->and(array_column($rows[$s2]['cells'], 'percent'))->toEqual([0.0, 100.0])
        ->and($rows[$s2]['overall']['percent'])->toEqual(50.0)->and($rows[$s2]['overall']['level'])->toBe('WEAK')
        // The excused day is not counted.
        ->and(array_column($rows[$s3]['cells'], 'percent'))->toEqual([null, 0.0])->and($rows[$s3]['overall']['count'])->toBe(1);
    $parent = GradingClass::parentAuth($c, 1, $this->otp);
    $this->getJson("{$url}&studentId={$s2}", $parent)->assertOk()->assertJsonCount(1, 'rows');
    $this->getJson("{$url}&studentId={$s1}", $parent)->assertNotFound();
    $this->getJson($url, $c['owner'])->assertStatus(422)->assertJsonPath('code', 'choose-class-or-student');
});

it('shows a student their own levels without asking who they are', function (): void {
    $c = levelsClass('lvl-self', 7409, $this->otp);
    $me = $c['students'][0];
    $role = collect($this->getJson('/api/v1/roles', $c['owner'])->assertOk()->json())->firstWhere('key', 'student')['id'];
    $this->postJson('/api/v1/users', [
        'displayName' => 'Student', 'phone' => '+2010740999', 'personType' => 'STUDENT', 'personId' => $me, 'roles' => [['roleId' => $role, 'scopeType' => 'SELF', 'scopeId' => $me]],
    ], $c['owner'])->assertCreated();
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], $c['code'], '+2010740999', $this->otp)];

    $this->getJson('/api/v1/analytics/levels/student-subjects', $auth)->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $c['s']->subjects['MATH']);
    $this->getJson('/api/v1/analytics/levels/student-attendance', $auth)->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $me);
    $this->getJson("/api/v1/analytics/levels/student-subjects?studentId={$c['students'][1]}", $auth)->assertNotFound();
});

it('works out the level of a teacher from marks and attendance', function (): void {
    $c = levelsClass('lvl-teacher', 7403, $this->otp);
    $url = "/api/v1/analytics/levels/teachers?bucket=WEEK&from={$c['from']}&to={$c['to']}";
    $r = $this->assertMatchesOpenApi($this->getJson($url, $c['owner']))->assertOk()->assertJsonCount(1, 'rows')->json('rows.0');

    // Last week 35 of 60 marks and 1 of 2 days; this week 17 of 20 and 2 of 3; altogether 52 of 80 and 3 of 5.
    expect($r['id'])->toBe($c['teacher'])
        ->and(array_column($r['cells'], 'marks'))->toEqual([58.33, 85.0])->and(array_column($r['cells'], 'attendance'))->toEqual([50.0, 66.67])
        ->and(array_column($r['cells'], 'percent'))->toEqual([55.83, 79.5])->and($r['overall']['percent'])->toEqual(63.5)->and($r['overall']['level'])->toBe('ACCEPTABLE');
    $this->getJson($url, $c['teacherAuth'])->assertOk()->assertJsonPath('rows.0.id', $c['teacher']);
    $this->getJson($url, GradingClass::parentAuth($c, 0, $this->otp))->assertForbidden();

    $other = AttendanceClass::staff($c['s'], 'معلم آخر', '+20107403111', true);
    $this->postJson('/api/v1/teaching-assignments', ['academicYearId' => $c['s']->yearId, 'teacherId' => $other, 'subjectId' => $c['s']->subjects['MATH'], 'classSectionId' => $c['class'], 'role' => 'ASSISTANT',
        'validFrom' => AttendanceClass::today()->toDateString()], $c['owner'])->assertCreated();
    $this->getJson($url, $c['owner'])->assertOk()->assertJsonCount(2, 'rows');
    $this->getJson($url, $c['teacherAuth'])->assertOk()->assertJsonCount(1, 'rows');

    $this->get("{$url}&format=XLSX", $c['owner'])->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('refuses a wrong bucket, an upside-down range and one that is too long', function (): void {
    $c = GradingClass::setup('lvl-range', 7404, $this->otp);
    foreach (['bucket=DAY' => 'invalid-bucket', 'from=2026-05-02&to=2026-05-01' => 'invalid-range', 'from=2020-01-01&to=2026-05-01' => 'range-too-long'] as $query => $code) {
        $this->getJson("/api/v1/analytics/levels/teachers?{$query}", $c['owner'])->assertStatus(422)->assertJsonPath('code', $code);
    }
});

it('has whole weeks from Saturday and whole months, and a level for every percentage', function (): void {
    $day = static fn (string $d): CarbonImmutable => CarbonImmutable::parse($d);
    expect((new LevelPeriods('WEEK', $day('2026-12-16'), $day('2026-12-19')))->all())->toBe([
        ['key' => '2026-12-12', 'startsOn' => '2026-12-12', 'endsOn' => '2026-12-18'], ['key' => '2026-12-19', 'startsOn' => '2026-12-19', 'endsOn' => '2026-12-25'],
    ])->and((new LevelPeriods('MONTH', $day('2026-01-31'), $day('2026-02-01')))->all())->toBe([
        ['key' => '2026-01-01', 'startsOn' => '2026-01-01', 'endsOn' => '2026-01-31'], ['key' => '2026-02-01', 'startsOn' => '2026-02-01', 'endsOn' => '2026-02-28'],
    ])->and(array_map(static fn (?float $p): ?string => LevelTables::level($p), [100.0, 85.0, 84.99, 65.0, 50.0, 49.99, null]))
        ->toBe(['EXCELLENT', 'EXCELLENT', 'VERY_GOOD', 'GOOD', 'ACCEPTABLE', 'WEAK', null]);
});
