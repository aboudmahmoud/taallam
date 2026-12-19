<?php

declare(strict_types=1);

use App\Modules\Assessment\Online\AnswerText;
use App\Modules\Assessment\Online\AutoGrader;
use App\Modules\Assessment\Online\OnlineExamService;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Assessment\ExamFixture;
use Tests\Support\Assessment\ExamSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| Online exams (M14, Kotlin ExamLifecycleIT, the parts up to essay marking): a phone client with a device id and a local
| journal replayed after reconnecting, the single-session rule and its two-minute takeover, extra time, the auto-submit
| sweep, the monitor and blind essay marking. Gradebook, publishing and appeals follow with the grading module (P08).
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/**
 * The exam school with three G1-A students who can sign in, a parent of the first and a second MATH teacher without classes.
 *
 * @return array<string, mixed>
 */
function onlineClass(string $code, int $base, CapturingOtpSender $otp): array
{
    $t = test();
    $x = ExamSchool::setup($code, $base, $otp);
    $exam = ExamFixture::build($x, mode: 'BOTH');
    $s = $x['s'];
    $today = AttendanceClass::today();
    $studentRole = collect($t->getJson('/api/v1/roles', $x['ownerAuth'])->assertOk()->json())->firstWhere('key', 'student')['id'];
    $students = [];
    $tokens = [];
    foreach (['أحمد محمود', 'مريم حسن', 'يوسف علي'] as $i => $n) {
        $id = People::createStudent($s, $n);
        People::enroll($s, $id, 'G1-A', $today->subDays(20)->toDateString());
        $phone = "+2010{$base}00".($i + 1).'1';
        $t->postJson('/api/v1/users', [
            'displayName' => $n, 'phone' => $phone, 'personType' => 'STUDENT', 'personId' => $id, 'roles' => [['roleId' => $studentRole, 'scopeType' => 'SELF', 'scopeId' => $id]],
        ], $x['ownerAuth'])->assertCreated();
        $students[] = $id;
        $tokens[] = ['Authorization' => 'Bearer '.Provisioning::otpToken($x['tenantId'], $code, $phone, $otp)];
    }
    $parentPhone = "+2010{$base}0077";
    $t->postJson("/api/v1/students/{$students[0]}/guardians", [
        'guardian' => ['fullName' => ['ar' => 'والدة أحمد'], 'phone' => $parentPhone], 'relation' => 'MOTHER', 'isPrimary' => true,
    ], $x['ownerAuth'])->assertCreated();
    $teacher2 = AttendanceClass::staff($s, 'المعلم كريم', "+2010{$base}0008", true);

    return [
        'x' => $x, 'exam' => $exam, 'students' => $students, 'studentAuth' => $tokens,
        'parentAuth' => ['Authorization' => 'Bearer '.Provisioning::otpToken($x['tenantId'], $code, $parentPhone, $otp)],
        'teacher2Auth' => AttendanceClass::teacherAuth($s, $x['tenantId'], $code, $teacher2, "+2010{$base}0008", $otp),
    ];
}

/**
 * The right response for every printed question of a variant, from its answer key.
 *
 * @param  list<array<string, mixed>>  $key
 * @return array<string, array<string, mixed>>
 */
function correctAnswers(array $key): array
{
    $out = [];
    foreach ($key as $k) {
        $out[$k['examQuestionId']] = match ($k['type']) {
            'SINGLE_CHOICE', 'MULTIPLE_CHOICE' => ['keys' => array_map(strval(...), $k['correct'])],
            'TRUE_FALSE' => ['value' => $k['answer']['value']],
            'MATCHING' => ['pairs' => (object) array_combine(array_map(strval(...), array_keys($k['sequence'])), $k['sequence'])],
            'ORDERING' => ['order' => $k['sequence']],
            'NUMERIC' => ['number' => (int) $k['answer']['value']],
            default => ['text' => 'نوحّد المقامات: ١/٢ = ٣/٦ و ١/٣ = ٢/٦ فيكون الناتج ٥/٦'],
        };
    }

    return $out;
}

/**
 * @param  array<string, string>  $auth
 * @param  list<array<string, mixed>>  $items
 */
function saveAnswers(array $auth, string $attempt, string $device, array $items): TestResponse
{
    return test()->postJson("/api/v1/attempts/{$attempt}/answers", $items, [...$auth, 'X-Device-Id' => $device]);
}

/** @param array<string, mixed> $c */
function variantKey(array $c, string $label): array
{
    return collect(test()->getJson("/api/v1/exams/{$c['exam']['id']}/variants", $c['x']['teacherAuth'])->assertOk()->json())->firstWhere('label', $label)['answerKey'];
}

function iso(CarbonImmutable $t): string
{
    return $t->utc()->format('Y-m-d\TH:i:s.v\Z');
}

it('marks typed answers like Kotlin', function (): void {
    expect(AnswerText::normalize('  أَحْمَد. '))->toBe('احمد')->and(AnswerText::normalize('مدرسة'))->toBe(AnswerText::normalize('مدرسه'))
        ->and(AnswerText::normalize('«٣٤»؟'))->toBe('34')->and(AnswerText::matchesAny('القاهرة', ['القاهره', 'Cairo']))->toBeTrue()
        ->and(AnswerText::matchesAny('  ', ['']))->toBeFalse();
    $mc = ['type' => 'MULTIPLE_CHOICE', 'marks' => 2.0, 'correct' => [0, 2]];
    expect(AutoGrader::grade($mc, ['keys' => ['2', '0']]))->toBe('2.00')->and(AutoGrader::grade($mc, ['keys' => ['0']]))->toBe('0.00')
        ->and(AutoGrader::grade(['type' => 'SINGLE_CHOICE', 'marks' => 1, 'correct' => [1]], ['keys' => ['1', '2']]))->toBe('0.00')
        ->and(AutoGrader::grade(['type' => 'FILL_BLANK', 'marks' => 2.0, 'answer' => ['blanks' => [['أ'], ['ب'], ['ج']]]], ['blanks' => ['أ', 'x', 'ج']]))->toBe('1.33')
        ->and(AutoGrader::grade(['type' => 'MATCHING', 'marks' => 3.0, 'sequence' => [2, 0, 1]], ['pairs' => ['0' => 2, '1' => '0', '2' => 2]]))->toBe('2.00')
        ->and(AutoGrader::grade(['type' => 'NUMERIC', 'marks' => 1, 'answer' => ['value' => 2.5, 'tolerance' => 0.1]], ['number' => '٢.٤٥']))->toBe('1.00')
        ->and(AutoGrader::grade(['type' => 'SHORT_ANSWER', 'marks' => 1, 'answer' => ['accepted' => []]], ['text' => 'x']))->toBeNull()
        ->and(AutoGrader::grade(['type' => 'ESSAY', 'marks' => 4], ['text' => ' ']))->toBe('0.00')
        ->and(AutoGrader::grade(['type' => 'ESSAY', 'marks' => 4], null))->toBe('0.00')
        // Kotlin seed mixing for the variant of a student (sitting seed xor uuid bits).
        ->and(OnlineExamService::variantSeed(1, '00000000-0000-0001-0000-000000000002'))->toBe(1 ^ 1 ^ 62)
        ->and(OnlineExamService::anonymous('x'))->toBe('#'.strtoupper(substr(hash('sha256', 'x'), 0, 6)));
});

it('takes an online exam from a phone, sweeps late attempts and marks the essay blind', function (): void {
    $c = onlineClass('online-alpha', 9301, $this->otp);
    $x = $c['x'];
    $examId = $c['exam']['id'];
    $now = CarbonImmutable::now('UTC');

    $paperOnly = ExamFixture::build($x);
    $this->postJson("/api/v1/exams/{$paperOnly['id']}/sittings", ['classIds' => [$x['s']->classes['G1-A']], 'windowStart' => iso($now), 'windowEnd' => iso($now->addHour())], $x['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'exam-not-online');
    $this->postJson("/api/v1/exams/{$examId}/sittings", ['classIds' => [$x['s']->classes['G1-A']], 'windowStart' => iso($now), 'windowEnd' => iso($now->addDays(15))], $x['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid-window');
    $sitting = $this->postJson("/api/v1/exams/{$examId}/sittings", [
        'classIds' => [$x['s']->classes['G1-A']], 'windowStart' => iso($now->subMinute()), 'windowEnd' => iso($now->addHours(2)), 'showResultsAt' => iso($now->subSecond()),
    ], $x['teacherAuth'])->assertCreated()->json();
    $sittingId = $sitting['id'];
    expect($sitting['durationMinutes'])->toBe(60)->and($sitting['maxAttempts'])->toBe(1)->and($sitting['offlineGraceSeconds'])->toBe(120)
        ->and($this->getJson("/api/v1/exams/{$examId}/sittings", $x['teacherAuth'])->assertOk()->json('0.id'))->toBe($sittingId);
    $mine = $this->getJson('/api/v1/me/exams', $c['studentAuth'][0])->assertOk()->json();
    expect(array_column($mine, 'id'))->toBe([$sittingId])->and($mine[0]['myAttemptStatus'])->toBe('NOT_STARTED');

    // The parent sees the child's exam without a way into it; another family's child does not exist for them.
    $child = $this->getJson("/api/v1/students/{$c['students'][0]}/exams", $c['parentAuth'])->assertOk()->json();
    expect($child)->toHaveCount(1)->and($child[0]['id'])->toBe($sittingId)->and($child[0]['myAttemptId'])->toBeNull();
    $this->getJson("/api/v1/students/{$c['students'][1]}/exams", $c['parentAuth'])->assertNotFound();

    // ── Student 1 on a phone.
    $phone = 'android-7f3a';
    $paper = $this->postJson("/api/v1/sittings/{$sittingId}/attempts", ['deviceId' => $phone, 'clientTime' => iso($now)], $c['studentAuth'][0])->assertCreated()->json();
    $attempt = $paper['attemptId'];
    $questions = array_merge(...array_column($paper['sections'], 'questions'));
    expect($questions)->toHaveCount(20)->and(json_encode($paper))->not->toContain('"correct"')
        ->and(CarbonImmutable::parse($paper['deadlineAt'])->between($now->addMinutes(59), $now->addMinutes(61)))->toBeTrue();
    // Single active session: a laptop cannot open the same attempt.
    $this->postJson("/api/v1/sittings/{$sittingId}/attempts", ['deviceId' => 'laptop'], $c['studentAuth'][0])->assertStatus(409)->assertJsonPath('code', 'attempt-active-elsewhere');

    $answers = correctAnswers(variantKey($c, $paper['variantLabel']));
    $ids = array_column($questions, 'examQuestionId');
    $typeOf = array_combine($ids, array_column($questions, 'type'));
    $q1 = array_values(array_filter($ids, static fn (string $id): bool => $typeOf[$id] === 'SINGLE_CHOICE'))[0];
    $essay = array_values(array_filter($ids, static fn (string $id): bool => $typeOf[$id] === 'ESSAY'))[0];
    $wrongQ1 = ['keys' => [(string) ((((int) $answers[$q1]['keys'][0]) + 1) % 4)]];
    // The local journal: a wrong first answer to Q1 (seq 1), then the right one (seq 2), in one batch.
    $first = saveAnswers($c['studentAuth'][0], $attempt, $phone, [
        ['examQuestionId' => $q1, 'clientSeq' => 1, 'clientSavedAt' => iso($now), 'response' => $wrongQ1],
        ['examQuestionId' => $q1, 'clientSeq' => 2, 'clientSavedAt' => iso($now->addSecond()), 'response' => $answers[$q1]],
    ])->assertStatus(202);
    expect($first->json("acknowledged.{$q1}"))->toBe(2);
    // Reconnecting, the phone replays an older entry: it does not overwrite the newer answer.
    expect(saveAnswers($c['studentAuth'][0], $attempt, $phone, [['examQuestionId' => $q1, 'clientSeq' => 1, 'clientSavedAt' => iso($now), 'response' => $wrongQ1]])
        ->assertStatus(202)->json("acknowledged.{$q1}"))->toBe(2);
    $seq = 10;
    foreach (array_chunk(array_values(array_filter($ids, static fn (string $id): bool => $id !== $q1 && $id !== $essay)), 9) as $chunk) {
        saveAnswers($c['studentAuth'][0], $attempt, $phone, array_map(function (string $id) use (&$seq, $answers): array {
            return ['examQuestionId' => $id, 'clientSeq' => $seq++, 'clientSavedAt' => iso(CarbonImmutable::now()), 'response' => $answers[$id]];
        }, $chunk))->assertStatus(202);
    }
    $this->postJson("/api/v1/attempts/{$attempt}/events", [['kind' => 'APP_BACKGROUNDED', 'at' => iso(CarbonImmutable::now())], ['kind' => 'FOCUS_RETURNED', 'at' => iso(CarbonImmutable::now())]],
        [...$c['studentAuth'][0], 'X-Device-Id' => $phone])->assertNoContent();
    // Resuming shows the saved answers.
    $resumed = $this->getJson("/api/v1/attempts/{$attempt}", $c['studentAuth'][0])->assertOk()->json();
    expect(count(array_filter(array_merge(...array_column($resumed['sections'], 'questions')), static fn (array $q): bool => $q['savedResponse'] !== null)))->toBe(19);
    // Submit carries the last unacknowledged journal entry (the essay); submitting again is harmless; later saves are refused.
    $submitted = $this->postJson("/api/v1/attempts/{$attempt}/submit", [['examQuestionId' => $essay, 'clientSeq' => 99, 'clientSavedAt' => iso(CarbonImmutable::now()), 'response' => $answers[$essay]]],
        [...$c['studentAuth'][0], 'X-Device-Id' => $phone])->assertOk()->json();
    expect($submitted['status'])->toBe('SUBMITTED')->and($submitted['answered'])->toBe(20)
        ->and($this->postJson("/api/v1/attempts/{$attempt}/submit", [], $c['studentAuth'][0])->assertOk()->json('status'))->toBe('SUBMITTED');
    saveAnswers($c['studentAuth'][0], $attempt, $phone, [['examQuestionId' => $q1, 'clientSeq' => 500, 'clientSavedAt' => iso(CarbonImmutable::now()), 'response' => $wrongQ1]])
        ->assertStatus(409)->assertJsonPath('code', 'attempt-closed');

    // ── Student 3 answers one question and leaves: the sweep submits after the deadline and grace.
    $p3 = $this->postJson("/api/v1/sittings/{$sittingId}/attempts", ['deviceId' => 'tablet-9'], $c['studentAuth'][2])->assertCreated()->json();
    $key3 = correctAnswers(variantKey($c, $p3['variantLabel']));
    $firstQ3 = array_values(array_filter(array_merge(...array_column($p3['sections'], 'questions')), static fn (array $q): bool => $q['type'] === 'SINGLE_CHOICE'))[0]['examQuestionId'];
    saveAnswers($c['studentAuth'][2], $p3['attemptId'], 'tablet-9', [['examQuestionId' => $firstQ3, 'clientSeq' => 1, 'clientSavedAt' => iso(CarbonImmutable::now()), 'response' => $key3[$firstQ3]]])->assertStatus(202);
    $tenant = (string) resolve(TenancyApi::class)->findTenantIdByCode('online-alpha');
    $swept = resolve(SystemAccess::class)->asSystem($tenant, 'test', static fn (): int => resolve(OnlineExamService::class)->autoSubmitDue(CarbonImmutable::now('UTC')->addMinutes(62)));
    expect($swept)->toBe(1);

    // Monitor: student 1 submitted with one flag, student 2 never started, student 3 graded automatically.
    $monitor = collect($this->getJson("/api/v1/sittings/{$sittingId}/monitor", $x['teacherAuth'])->assertOk()->json())->keyBy('studentId');
    expect($monitor[$c['students'][0]]['integrityFlags'])->toBe(1)->and($monitor[$c['students'][0]]['status'])->toBe('SUBMITTED')
        ->and($monitor[$c['students'][1]]['status'])->toBe('NOT_STARTED')->and($monitor[$c['students'][2]]['status'])->toBe('GRADED')
        ->and($monitor[$c['students'][2]]['score'])->toEqual(1);

    // ── Blind essay marking: one item waiting, without the student's id.
    $queue = $this->getJson("/api/v1/grading-queue?sittingId={$sittingId}", $x['teacherAuth'])->assertOk()->json();
    expect($queue)->toHaveCount(1)->and($queue[0]['anonymizedStudentLabel'])->toStartWith('#')->and(json_encode($queue))->not->toContain($c['students'][0])
        ->and($this->getJson('/api/v1/grading-queue', $x['teacherAuth'])->assertOk()->json())->toHaveCount(1);
    $this->postJson("/api/v1/attempts/{$attempt}/essay-grades", ['examQuestionId' => $essay, 'marks' => 5], $x['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'invalid-marks');
    $this->postJson("/api/v1/attempts/{$attempt}/essay-grades", ['examQuestionId' => $essay, 'marks' => 3, 'rubricScores' => (object) ['0' => 2, '1' => 1], 'feedback' => 'الناتج غير مبسط'], $x['teacherAuth'])->assertOk();
    expect($this->getJson("/api/v1/grading-queue?sittingId={$sittingId}", $x['teacherAuth'])->json())->toBe([]);
    // 29 marks in all: 25 objective + 3 for the essay = 28; the student sees marks and feedback once results are shown.
    $done = $this->getJson("/api/v1/attempts/{$attempt}", $c['studentAuth'][0])->assertOk()->json();
    $essayRow = array_values(array_filter(array_merge(...array_column($done['sections'], 'questions')), static fn (array $q): bool => $q['examQuestionId'] === $essay))[0];
    expect($done['status'])->toBe('GRADED')->and($done['score'])->toEqual(28)->and($done['maxScore'])->toEqual(29)
        ->and($essayRow['awarded'])->toEqual(3)->and($essayRow['feedback'])->toBe('الناتج غير مبسط');
    $this->assertDatabaseHas('platform_outbox_event', ['event_type' => 'assessment.attempt-graded', 'aggregate_id' => $attempt]);
    $graded = json_decode((string) DB::table('platform_outbox_event')->where('event_type', 'assessment.attempt-graded')->where('aggregate_id', $attempt)->latest('occurred_at')->value('payload'), true);
    expect($graded['score'])->toEqual(28)->and($graded['items'])->toHaveCount(20)->and($graded['sittingId'])->toBe($sittingId);

    foreach (['exams.sitting.schedule', 'exams.attempt.start', 'exams.attempt.submit', 'exams.attempt.auto-submit', 'exams.attempt.essay-grade'] as $action) {
        expect($this->getJson("/api/v1/audit-events?action={$action}&limit=200", $x['ownerAuth'])->assertOk()->json('items'))->not->toBe([], $action);
    }
});

it('lets a device silent for two minutes take the attempt over and refuses late answers', function (): void {
    $c = onlineClass('online-beta', 9302, $this->otp);
    $x = $c['x'];
    $now = CarbonImmutable::now('UTC');
    $sitting = $this->postJson("/api/v1/exams/{$c['exam']['id']}/sittings", [
        'classIds' => [$x['s']->classes['G1-A']], 'windowStart' => iso($now->subMinute()), 'windowEnd' => iso($now->addHour()), 'durationMinutes' => 30, 'offlineGraceSeconds' => 60,
    ], $x['teacherAuth'])->assertCreated()->json('id');
    // Extra time for student 2: 30 + 15 minutes. A student outside the classes is refused.
    $this->putJson("/api/v1/sittings/{$sitting}/accommodations", [['studentId' => $c['x']['questionIds'][0], 'extraMinutes' => 15]], $x['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'student-not-in-sitting');
    $this->putJson("/api/v1/sittings/{$sitting}/accommodations", [['studentId' => $c['students'][1], 'extraMinutes' => 15]], $x['teacherAuth'])->assertNoContent();
    $p2 = $this->postJson("/api/v1/sittings/{$sitting}/attempts", ['deviceId' => 'a'], $c['studentAuth'][1])->assertCreated()->json();
    expect(CarbonImmutable::parse($p2['deadlineAt'])->gt($now->addMinutes(44)))->toBeTrue();

    $p1 = $this->postJson("/api/v1/sittings/{$sitting}/attempts", ['deviceId' => 'phone'], $c['studentAuth'][0])->assertCreated()->json();
    $attempt = $p1['attemptId'];
    $this->postJson("/api/v1/sittings/{$sitting}/attempts", ['deviceId' => 'laptop'], $c['studentAuth'][0])->assertStatus(409);
    DB::table('assessment_attempt')->where('id', $attempt)->update(['last_seen_at' => $now->subMinutes(3)->format('Y-m-d H:i:s.u')]);
    expect($this->postJson("/api/v1/sittings/{$sitting}/attempts", ['deviceId' => 'laptop'], $c['studentAuth'][0])->assertCreated()->json('attemptId'))->toBe($attempt);
    // The phone is now superseded.
    $q = $p1['sections'][0]['questions'][0]['examQuestionId'];
    saveAnswers($c['studentAuth'][0], $attempt, 'phone', [['examQuestionId' => $q, 'clientSeq' => 1, 'clientSavedAt' => iso($now), 'response' => ['keys' => ['0']]]])
        ->assertStatus(409)->assertJsonPath('code', 'session-superseded');
    expect(collect($this->getJson("/api/v1/sittings/{$sitting}/monitor", $x['teacherAuth'])->assertOk()->json())->firstWhere('studentId', $c['students'][0])['integrityFlags'])->toBe(1);
    // Past the deadline and grace, a save closes the attempt instead.
    DB::table('assessment_attempt')->where('id', $attempt)->update(['deadline_at' => $now->subMinutes(2)->format('Y-m-d H:i:s.u')]);
    saveAnswers($c['studentAuth'][0], $attempt, 'laptop', [['examQuestionId' => $q, 'clientSeq' => 2, 'clientSavedAt' => iso(CarbonImmutable::now()), 'response' => ['keys' => ['0']]]])->assertStatus(409);
    expect($this->getJson("/api/v1/attempts/{$attempt}", $c['studentAuth'][0])->assertOk()->json('status'))->toBeIn(['AUTO_SUBMITTED', 'GRADED']);
    // No second attempt; a parent cannot sit the exam; a teacher without the class does not see the monitor; others' attempts do not exist.
    $this->postJson("/api/v1/sittings/{$sitting}/attempts", ['deviceId' => 'laptop'], $c['studentAuth'][0])->assertStatus(409)->assertJsonPath('code', 'no-attempts-left');
    $this->postJson("/api/v1/sittings/{$sitting}/attempts", ['deviceId' => 'p'], $c['parentAuth'])->assertForbidden();
    $this->getJson("/api/v1/sittings/{$sitting}/monitor", $c['teacher2Auth'])->assertNotFound();
    $this->getJson("/api/v1/attempts/{$attempt}", $c['studentAuth'][1])->assertNotFound();
});
