<?php

declare(strict_types=1);

use App\Platform\Outbox\OutboxRelay;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Documents\FakePdfEngine;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| Result papers, report cards and transcripts (M17, Kotlin ExamLifecycleIT's report-card part): a job issues one card per
| student, families see their released revisions, the office prints a class in one PDF, and amending a published mark
| issues the next revision.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    $this->pdf = FakePdfEngine::install();
});

function relayAll(): void
{
    while (resolve(OutboxRelay::class)->relayOnce() > 0);
}

it('issues report cards, prints a class in one PDF and reissues a card after an amendment', function (): void {
    $c = GradingClass::setup('cards', 7321, $this->otp);
    [$s1, $s2, $s3] = $c['students'];
    $a = GradingClass::assessment($c);
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 9.5], ['studentId' => $s2, 'value' => 6], ['studentId' => $s3, 'special' => 'ABS']], $c['teacherAuth'])->assertOk();
    GradingClass::publish($c, $a);
    relayAll();
    $parent = GradingClass::parentAuth($c, 0, $this->otp);
    $class = $c['s']->classes['G1-A'];

    // The exam result as a page.
    $this->get("/api/v1/results/exams/{$a}/students/{$s1}/paper", $parent)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($this->pdf->last())->toContain('9.5 / 10')->toContain('95.00%')->toContain('1 / 3');
    $this->get("/api/v1/results/exams/{$a}/students/{$s2}/paper", $parent)->assertNotFound();

    $this->postJson('/api/v1/report-cards', ['gradingPeriodId' => $c['period']], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'students-required');
    $this->postJson('/api/v1/report-cards', ['gradingPeriodId' => $c['period'], 'classIds' => [$class], 'locale' => 'fr'], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'invalid-locale');
    $job = $this->postJson('/api/v1/report-cards', ['gradingPeriodId' => $c['period'], 'classIds' => [$class]], $c['owner'])->assertStatus(202)->json('id');
    $this->getJson("/api/v1/jobs/{$job}", $c['owner'])->assertOk()->assertJsonPath('status', 'SUCCEEDED')->assertJsonPath('result.issued', 3);
    $first = collect($this->pdf->printed)->first(static fn (string $html): bool => str_contains($html, 'الشهادة') && str_contains($html, '95.00'));
    expect($first)->not->toBeNull();

    $cards = $this->getJson("/api/v1/report-cards?studentId={$s1}", $parent)->assertOk()->json();
    expect(array_column($cards, 'revision'))->toBe([1]);
    $this->getJson("/api/v1/files/{$cards[0]['fileId']}", $parent)->assertOk()->assertJsonPath('status', 'READY');
    $this->getJson("/api/v1/files/{$cards[0]['fileId']}", GradingClass::parentAuth($c, 1, $this->otp))->assertNotFound();
    $this->getJson("/api/v1/report-cards?studentId={$s2}", $parent)->assertNotFound();
    $this->getJson('/api/v1/report-cards', $parent)->assertOk()->assertJsonCount(1);

    // The office prints the whole class: one card per student, in name order (desktop 7.10).
    $print = $this->get("/api/v1/report-cards/print?gradingPeriodId={$c['period']}&classId={$class}", $c['owner'])->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Report-Cards', '3')->assertHeader('X-Missing-Students', '');
    expect($this->pdf->merged)->toHaveCount(1)->and($this->pdf->merged[0])->toHaveCount(3)->and((string) $print->getContent())->toStartWith('%PDF-1.7');
    $this->get("/api/v1/report-cards/print?gradingPeriodId={$c['period']}&classId={$class}", $parent)->assertNotFound();

    // An amendment issues revision 2 of the card that covers the assessment.
    $markId = collect($this->getJson("/api/v1/assessments/{$a}/marks", $c['owner'])->json('rows'))->firstWhere('student.id', $s1)['markId'];
    $this->postJson("/api/v1/marks/{$markId}/amendments", ['newValue' => 10, 'reason' => 'خطأ في الجمع'], $c['owner'])->assertCreated();
    relayAll();
    expect(array_column($this->getJson("/api/v1/report-cards?studentId={$s1}", $parent)->assertOk()->json(), 'revision'))->toBe([1, 2])
        ->and($this->pdf->last())->toContain('إصدار رقم 2');
});

it('keeps cards released later from families and prints a transcript of term and year results', function (): void {
    $c = GradingClass::setup('transcript', 7322, $this->otp);
    // The school has months only; a year period makes year results for the transcript.
    $today = AttendanceClass::today();
    $this->postJson("/api/v1/academic-years/{$c['s']->yearId}/grading-periods", [
        'kind' => 'YEAR', 'name' => ['ar' => 'العام الدراسي'], 'startsOn' => $today->subDays(30)->toDateString(), 'endsOn' => $today->addDays(300)->toDateString(),
    ], $c['owner'])->assertCreated();
    [$s1, $s2, $s3] = $c['students'];
    $a = GradingClass::assessment($c);
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 8], ['studentId' => $s2, 'value' => 6], ['studentId' => $s3, 'value' => 4]], $c['teacherAuth'])->assertOk();
    $parent = GradingClass::parentAuth($c, 0, $this->otp);
    $this->get("/api/v1/transcripts/{$s1}", $c['owner'])->assertStatus(422)->assertJsonPath('code', 'no-results');
    GradingClass::publish($c, $a);

    $this->postJson('/api/v1/report-cards', ['studentIds' => [$s1], 'gradingPeriodId' => $c['period'], 'releaseAt' => now('UTC')->addDays(2)->toIso8601ZuluString()], $c['owner'])
        ->assertStatus(202);
    $this->getJson("/api/v1/report-cards?studentId={$s1}", $parent)->assertOk()->assertJsonCount(0);
    $this->getJson("/api/v1/report-cards?studentId={$s1}", $c['owner'])->assertOk()->assertJsonCount(1);
    // No card for the others yet: the class print names them.
    $this->get("/api/v1/report-cards/print?gradingPeriodId={$c['period']}&classId={$c['s']->classes['G1-A']}", $c['owner'])->assertOk()->assertHeader('X-Report-Cards', '1');

    $this->get("/api/v1/transcripts/{$s1}", $parent)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($this->pdf->last())->toContain('السجل الأكاديمي')->toContain('80.00');
    $this->get("/api/v1/transcripts/{$s2}", $parent)->assertNotFound();
});
