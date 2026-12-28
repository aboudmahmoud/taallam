<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Assessment\ExamFixture;
use Tests\Support\Assessment\ExamSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| P13-T05: exam autosave answers in p95 ≤ 150 ms (06 §P13). A student saves one answer at a time, as the client does
| every few seconds, 400 times across the 20 questions; each request goes through the whole stack (auth, tenant, device
| check, journal ordering, write). Requests run one after another in one PHP process (the k6 `exam-5000` script measures
| concurrency, which is a matter of workers and the database). Runs only with TAALLAM_LOAD_TESTS=1: it measures the
| machine as much as the code.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (getenv('TAALLAM_LOAD_TESTS') !== '1') {
        $this->markTestSkipped('load test: set TAALLAM_LOAD_TESTS=1');
    }
    $this->otp = CapturingOtpSender::install();
});

it('saves exam answers in p95 within 150 ms', function (): void {
    $x = ExamSchool::setup('autosave-load', 9411, $this->otp);
    $exam = ExamFixture::build($x, mode: 'BOTH');
    $student = People::createStudent($x['s'], 'سارة أحمد');
    People::enroll($x['s'], $student, 'G1-A', AttendanceClass::today()->subDays(20)->toDateString());
    $role = collect($this->getJson('/api/v1/roles', $x['ownerAuth'])->assertOk()->json())->firstWhere('key', 'student')['id'];
    $phone = '+20109411001';
    $this->postJson('/api/v1/users', ['displayName' => 'سارة', 'phone' => $phone, 'personType' => 'STUDENT', 'personId' => $student,
        'roles' => [['roleId' => $role, 'scopeType' => 'SELF', 'scopeId' => $student]]], $x['ownerAuth'])->assertCreated();
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($x['tenantId'], 'autosave-load', $phone, $this->otp)];
    $now = CarbonImmutable::now('UTC');
    $iso = static fn (CarbonImmutable $t): string => $t->utc()->format('Y-m-d\TH:i:s.v\Z');
    $sitting = $this->postJson("/api/v1/exams/{$exam['id']}/sittings", ['classIds' => [$x['s']->classes['G1-A']], 'windowStart' => $iso($now->subMinute()),
        'windowEnd' => $iso($now->addHours(2))], $x['teacherAuth'])->assertCreated()->json('id');
    $paper = $this->postJson("/api/v1/sittings/{$sitting}/attempts", ['deviceId' => 'tablet-1', 'clientTime' => $iso($now)], $auth)->assertCreated()->json();
    $questions = array_merge(...array_column($paper['sections'], 'questions'));
    $headers = [...$auth, 'X-Device-Id' => 'tablet-1'];

    $times = [];
    for ($seq = 1; $seq <= 400; $seq++) {
        $q = $questions[$seq % count($questions)];
        $started = hrtime(true);
        $this->postJson("/api/v1/attempts/{$paper['attemptId']}/answers", [[
            'examQuestionId' => $q['examQuestionId'], 'clientSeq' => $seq, 'clientSavedAt' => $iso($now->addSeconds($seq)), 'response' => ['text' => "إجابة {$seq}"],
        ]], $headers)->assertStatus(202);
        $times[] = (hrtime(true) - $started) / 1e6;
    }
    sort($times);
    $p95 = $times[(int) ceil(0.95 * count($times)) - 1];
    fwrite(STDERR, sprintf("autosave: p50 %.1f ms, p95 %.1f ms, max %.1f ms\n", $times[intdiv(count($times), 2)], $p95, end($times)));

    expect($p95)->toBeLessThanOrEqual(150.0);
});
