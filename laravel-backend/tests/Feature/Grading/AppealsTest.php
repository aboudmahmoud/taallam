<?php

declare(strict_types=1);

use App\Platform\Outbox\OutboxRelay;
use Illuminate\Support\Facades\DB;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| Appeals (M18, Kotlin ExamLifecycleIT's appeal part): a fee makes the appeal wait for payment, one open appeal per mark,
| re-markers other than the original teacher, four-eyes decisions, and an accepted appeal that amends the mark and the results.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('takes an appeal from filing to an accepted re-mark that amends the mark and the results', function (): void {
    $c = GradingClass::setup('appeals', 7331, $this->otp);
    [$s1, $s2, $s3] = $c['students'];
    $teacher2 = AttendanceClass::staff($c['s'], 'المعلم كريم', '+2010733108', true);
    $teacher2Auth = AttendanceClass::teacherAuth($c['s'], $c['tenantId'], $c['code'], $teacher2, '+2010733108', $this->otp);
    $a = GradingClass::assessment($c, max: 20);
    $sheet = $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 15], ['studentId' => $s2, 'value' => 10], ['studentId' => $s3, 'special' => 'ABS']], $c['teacherAuth'])
        ->assertOk()->json();
    $markId = collect($sheet['rows'])->firstWhere('student.id', $s1)['markId'];
    $parent = GradingClass::parentAuth($c, 0, $this->otp);
    $reason = 'أرى أن إجابة السؤال المقالي تستحق الدرجة كاملة';

    // Not before the marks are published, and only families appeal.
    $this->postJson('/api/v1/appeals', ['markId' => $markId, 'reason' => $reason], $parent)->assertNotFound();
    GradingClass::publish($c, $a);
    $this->postJson('/api/v1/appeals', ['markId' => $markId, 'reason' => $reason], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'learner-only');
    $this->postJson('/api/v1/appeals', ['markId' => $markId, 'reason' => 'قصير'], $parent)->assertStatus(422)->assertJsonPath('code', 'invalid-reason');
    $other = collect($sheet['rows'])->firstWhere('student.id', $s2)['markId'];
    $this->postJson('/api/v1/appeals', ['markId' => $other, 'reason' => $reason], $parent)->assertNotFound();

    // With a fee the appeal waits for payment; the parent withdraws, the school drops the fee, the parent files again.
    $this->putJson('/api/v1/grading/settings', ['appealWindowDays' => 0, 'appealFeeMinor' => 0, 'currency' => 'EGP'], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'invalid-window');
    $this->putJson('/api/v1/grading/settings', ['appealWindowDays' => 7, 'appealFeeMinor' => 5000, 'currency' => 'EGP'], $c['owner'])->assertOk()->assertJsonPath('appealFeeMinor', 5000);
    $this->getJson('/api/v1/grading/settings', $c['owner'])->assertOk()->assertJsonPath('appealWindowDays', 7);
    $paid = $this->postJson('/api/v1/appeals', ['markId' => $markId, 'reason' => $reason], $parent)->assertCreated()
        ->assertJsonPath('status', 'AWAITING_PAYMENT')->assertJsonPath('fee.amountMinor', 5000)->json();
    expect($paid['invoiceId'])->not->toBeNull();
    $this->postJson("/api/v1/appeals/{$paid['id']}/transition", ['action' => 'WITHDRAW'], $parent)->assertOk()->assertJsonPath('status', 'WITHDRAWN');
    $this->putJson('/api/v1/grading/settings', ['appealWindowDays' => 7, 'appealFeeMinor' => 0, 'currency' => 'EGP'], $c['owner'])->assertOk();
    $appeal = $this->postJson('/api/v1/appeals', ['assessmentId' => $a, 'studentId' => $s1, 'reason' => $reason], $parent)->assertCreated()
        ->assertJsonPath('status', 'SUBMITTED')->assertJsonPath('fee', null)->json('id');
    $this->postJson('/api/v1/appeals', ['markId' => $markId, 'reason' => 'تظلم ثانٍ على نفس الدرجة'], $parent)->assertStatus(409)->assertJsonPath('code', 'appeal-exists');

    $step = fn (array $auth, array $body) => $this->postJson("/api/v1/appeals/{$appeal}/transition", $body, $auth);
    $step($c['owner'], ['action' => 'SUBMIT_REMARK', 'remarkValue' => 20])->assertNotFound(); // not a re-marker
    $step($c['owner'], ['action' => 'ASSIGN_REMARKER', 'remarkerIds' => [$teacher2]])->assertStatus(409); // review not started
    $step($c['owner'], ['action' => 'START_REVIEW'])->assertOk()->assertJsonPath('status', 'UNDER_REVIEW');
    $step($c['owner'], ['action' => 'ASSIGN_REMARKER', 'remarkerIds' => [$c['teacher']]])->assertStatus(422)->assertJsonPath('code', 'remarker-is-grader');
    $step($c['owner'], ['action' => 'ASSIGN_REMARKER', 'remarkerIds' => [$teacher2]])->assertOk()->assertJsonPath('remarkerIds', [$teacher2]);
    $step($c['teacherAuth'], ['action' => 'SUBMIT_REMARK', 'remarkValue' => 20])->assertNotFound();
    $step($teacher2Auth, ['action' => 'SUBMIT_REMARK', 'remarkValue' => 21])->assertStatus(422)->assertJsonPath('code', 'out-of-range');
    $step($teacher2Auth, ['action' => 'SUBMIT_REMARK', 'remarkValue' => 20, 'reason' => 'الحل صحيح ومكتمل'])->assertOk()->assertJsonPath('status', 'REMARKED');
    // The re-marker sees the appeal in their list; the parent sees theirs.
    $this->getJson('/api/v1/appeals', $teacher2Auth)->assertOk()->assertJsonCount(1, 'items');
    $this->getJson('/api/v1/appeals?status=WITHDRAWN', $parent)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('nextCursor', null);
    $step($c['owner'], ['action' => 'DECIDE', 'decision' => 'ACCEPTED'])->assertStatus(422)->assertJsonPath('code', 'reason-required');
    $done = $step($c['owner'], ['action' => 'DECIDE', 'decision' => 'ACCEPTED', 'reason' => 'إعادة التصحيح أثبتت استحقاق الدرجة'])->assertOk()
        ->assertJsonPath('status', 'ACCEPTED')->assertJsonPath('currentValue', 20.0)->assertJsonPath('originalValue', 15.0)->json();
    expect(array_column($done['history'], 'to'))->toBe(['SUBMITTED', 'UNDER_REVIEW', 'UNDER_REVIEW', 'REMARKED', 'ACCEPTED']);
    $step($parent, ['action' => 'WITHDRAW'])->assertStatus(409);
    while (resolve(OutboxRelay::class)->relayOnce() > 0);

    // Totals and rank follow the amendment: (100 + 50 + 0) / 3.
    $this->getJson("/api/v1/results?studentId={$s1}&periodKind=EXAM&periodRef={$a}", $parent)->assertOk()
        ->assertJsonPath('0.percent', 100.0)->assertJsonPath('0.classAverage', 50.0)->assertJsonPath('0.classRank', 1);
    $this->getJson("/api/v1/marks/{$markId}/history", $c['owner'])->assertOk()->assertJsonCount(1)->assertJsonPath('0.appealId', $appeal)->assertJsonPath('0.oldValue', 15.0);
    // The parent was told at each step.
    $told = GradingClass::asSystem($c['tenantId'], static fn (): int => DB::table('notification_notification')->where('event_key', 'grading.appeal-updated')->count());
    expect($told)->toBeGreaterThanOrEqual(5);
});

it('closes appeals after the window', function (): void {
    $c = GradingClass::setup('window', 7332, $this->otp);
    [$s1, $s2, $s3] = $c['students'];
    $a = GradingClass::assessment($c);
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 5], ['studentId' => $s2, 'value' => 5], ['studentId' => $s3, 'value' => 5]], $c['teacherAuth'])->assertOk();
    GradingClass::publish($c, $a);
    $this->putJson('/api/v1/grading/settings', ['appealWindowDays' => 1], $c['owner'])->assertOk()->assertJsonPath('currency', 'EGP');
    $this->travel(3)->days();
    $this->postJson('/api/v1/appeals', ['assessmentId' => $a, 'studentId' => $s1, 'reason' => 'أرجو إعادة تصحيح الورقة كاملة'], GradingClass::parentAuth($c, 0, $this->otp))
        ->assertStatus(422)->assertJsonPath('code', 'appeal-window-closed');
});
