<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\School;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| AT-9.3 (Kotlin DashboardLoadIT): dashboards and reports answer in p95 < 2 s for a school of 5,000 students. The read
| models are filled directly: 8 subjects × 8 assessments per class (320,000 marks) and 120 school days of attendance
| (600,000 rows). Dashboards are kept for 5 seconds here instead of 30, so the run includes recomputations.
|
| PHP serves one request per worker, so the requests run one after another here (the Kotlin test runs 50 virtual users);
| concurrency is a matter of workers and the database. Seeding takes about a minute, so the test only runs with
| TAALLAM_LOAD_TESTS=1: a measurement of the machine as much as of the code (ADR-0020).
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (getenv('TAALLAM_LOAD_TESTS') !== '1') {
        $this->markTestSkipped('load test: set TAALLAM_LOAD_TESTS=1');
    }
    $this->otp = CapturingOtpSender::install();
    config(['taallam.analytics.result_cache' => 'PT5S']);
});

it('answers dashboards within two seconds for 5000 students', function (): void {
    $code = 'anl-load';
    $tenant = Provisioning::provision($code, '+201000009301');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, '+201000009301', $this->otp)];
    $today = AttendanceClass::today();
    $s = School::setup($owner, $today->subDays(200)->toDateString(), $today->addDays(160)->toDateString(), ['G1']);
    $subject = array_values($s->subjects)[0];
    $realClass = array_values($s->classes)[0];
    $day = $today->toDateString();

    [$marks, $attendance] = GradingClass::asSystem($tenant->id, static function () use ($tenant, $s, $subject, $realClass, $day): array {
        // MySQL cannot open one temporary table twice in a query, so the digits are a CTE.
        DB::statement('create temporary table load_n (n int primary key)');
        DB::insert('insert into load_n with d (n) as (select 0 union all select 1 union all select 2 union all select 3 union all select 4 union all select 5
            union all select 6 union all select 7 union all select 8 union all select 9)
            select a.n + 10 * b.n + 100 * c.n + 1000 * e.n from d a, d b, d c, d e');
        DB::statement('create temporary table load_class (n int primary key, id char(36))');
        DB::insert('insert into load_class select n, if(n = 0, ?, uuid()) from load_n where n < 200', [$realClass]);
        DB::statement('create temporary table load_student (n int primary key, id char(36), class_id char(36), key (class_id))');
        DB::insert('insert into load_student select g.n, uuid(), c.id from load_n g join load_class c on c.n = g.n % 200 where g.n < 5000');
        DB::statement('create temporary table load_subject (n int primary key, id char(36))');
        DB::insert('insert into load_subject select n, if(n = 0, ?, uuid()) from load_n where n < 8', [$subject]);
        DB::insert("insert into analytics_assessment_fact (tenant_id, assessment_id, subject_id, group_id, class_section_id, branch_id, academic_year_id, grading_period_id,
                category, held_on, effective_on, max_marks)
            select ?, uuid(), s.id, c.id, c.id, ?, ?, uuid(), 'QUIZ', date_sub(?, interval k.n * 20 day), date_sub(?, interval k.n * 20 day), 10
            from load_class c cross join load_subject s cross join (select n from load_n where n < 8) k", [$tenant->id, $s->branchId, $s->yearId, $day, $day]);
        $marks = DB::affectingStatement('insert into analytics_mark_fact (tenant_id, assessment_id, student_id, subject_id, group_id, effective_on, academic_year_id, earned,
                possible, counted)
            select a.tenant_id, a.assessment_id, st.id, a.subject_id, a.group_id, a.effective_on, a.academic_year_id, round(rand() * 10, 1), 10, true
            from analytics_assessment_fact a join load_student st on st.class_id = a.group_id where a.tenant_id = ?', [$tenant->id]);
        $attendance = DB::affectingStatement("insert into analytics_attendance_fact (tenant_id, session_id, student_id, on_date, class_section_id, branch_id, status)
            select ?, d.sid, st.id, d.day, st.class_id, ?, if(rand() < 0.93, 'PRESENT', 'ABSENT')
            from load_student st join (select c.id class_id, date_sub(?, interval k.n day) day, uuid() sid from load_class c cross join load_n k where k.n < 120) d
                on d.class_id = st.class_id", [$tenant->id, $s->branchId, $day]);
        DB::statement('analyze table analytics_mark_fact, analytics_attendance_fact, analytics_assessment_fact');

        return [$marks, $attendance];
    });
    expect($marks)->toBe(320_000)->and($attendance)->toBe(600_000);
    $students = GradingClass::asSystem($tenant->id, static fn (): array => DB::table('analytics_mark_fact')->where('tenant_id', $tenant->id)->distinct()->limit(200)->pluck('student_id')->all());

    $mix = [
        'dashboard-branch' => "/api/v1/dashboards/branch?scopeId={$s->branchId}",
        'dashboard-institution' => '/api/v1/dashboards/institution',
        'dashboard-class' => "/api/v1/dashboards/class?scopeId={$realClass}",
        'subject-analytics' => "/api/v1/analytics/subjects?subjectId={$subject}&periodKind=RANGE",
        'student-subjects' => static fn (): string => '/api/v1/analytics/students/'.$students[array_rand($students)].'/subjects?periodKind=RANGE',
        'early-warnings' => "/api/v1/analytics/early-warnings?classId={$realClass}",
    ];
    // Seeding can outlast the 10-minute access token on a slow machine: sign in again for the measured part.
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, '+201000009301', $this->otp)];
    $times = [];
    for ($round = 0; $round < 8; $round++) {
        foreach ($mix as $name => $path) {
            $url = is_string($path) ? $path : $path();
            $start = hrtime(true);
            $this->getJson($url, $owner)->assertOk();
            $times[$name][] = intdiv(hrtime(true) - $start, 1_000_000);
        }
        if ($round === 3) {
            Sleep::sleep(6); // past the kept results: the second half recomputes
        }
    }
    $report = [];
    foreach ($times as $name => $v) {
        sort($v);
        $p95 = $v[max(0, intdiv(count($v) * 95 + 99, 100) - 1)];
        $report[$name] = $p95;
        fwrite(STDERR, sprintf("AT-9.3 %s n=%d p50=%dms p95=%dms max=%dms\n", $name, count($v), $v[intdiv(count($v), 2)], $p95, max($v)));
    }
    expect(array_filter($report, static fn (int $p95): bool => $p95 >= 2000))->toBe([]);
});
