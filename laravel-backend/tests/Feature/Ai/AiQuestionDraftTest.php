<?php

declare(strict_types=1);

use App\Modules\Ai\Internal\PiiScrubber;
use App\Modules\Tenancy\TenancyService;
use Tests\Support\Ai\FakeAi;
use Tests\Support\Assessment\ExamSchool;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| AI question drafts (Kotlin AiQuestionDraftIT, AT-12.AI): generated questions are saved as DRAFT with source AI and stay
| out of every exam until a person approves them; what is sent to the model holds no personal data; nothing is sent before
| the institution accepts the terms. The provider is a fake: no request leaves the machine.
*/

uses(RefreshDatabase::class);

it('keeps AI drafts waiting for a person and sends no personal data', function (): void {
    $otp = CapturingOtpSender::install();
    $ai = FakeAi::install();
    $c = ExamSchool::setup('ad-ai', 9401, $otp, approve: false);
    $s = $c['s'];
    $name = static fn (string $ar): array => ['ar' => $ar];
    $syllabus = $this->postJson('/api/v1/syllabi', [
        'subjectId' => $s->subjects['MATH'], 'gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId,
        'units' => [['code' => 'U1', 'title' => $name('الأعداد'), 'lessons' => [[
            'code' => 'L1', 'title' => $name('الجمع (للاستفسار 01012345678)'), 'plannedPeriods' => 2,
            'objectives' => [['code' => 'O1', 'text' => $name('يجمع عددين'), 'bloomLevel' => 'APPLY']],
        ]]]],
    ], $c['ownerAuth'])->assertCreated()->json();
    $lesson = $syllabus['units'][0]['lessons'][0]['id'];
    $ask = fn (?array $auth = null) => $this->postJson('/api/v1/questions/ai-drafts', ['lessonId' => $lesson, 'count' => 3, 'language' => 'ar', 'types' => ['SINGLE_CHOICE', 'TRUE_FALSE']], $auth ?? $c['teacherAuth']);

    // Off by default; switched on it still needs the owner's agreement.
    $ask()->assertNotFound();
    Accounts::in($c['tenantId'], fn () => resolve(TenancyService::class)->setFlags(['ai' => true]));
    $ask()->assertStatus(422)->assertJsonPath('code', 'ai-agreement-required');
    expect($this->getJson('/api/v1/ai/settings', $c['teacherAuth'])->assertOk()->json())->toMatchArray(['configured' => true, 'termsVersion' => '2026-12', 'accepted' => false, 'dailyLimit' => 50]);
    $this->putJson('/api/v1/ai/settings', ['termsVersion' => '2026-12'], $c['teacherAuth'])->assertForbidden();
    $this->putJson('/api/v1/ai/settings', ['termsVersion' => '1999'], $c['ownerAuth'])->assertStatus(422)->assertJsonPath('code', 'terms-outdated');
    expect($this->putJson('/api/v1/ai/settings', ['termsVersion' => '2026-12', 'dailyLimit' => 1], $c['ownerAuth'])->assertOk()->json('accepted'))->toBeTrue()
        ->and($ai->sent)->toBe([]);

    $draft = static fn (string $type, string $stem, array $options = [], bool $truth = false): array => [
        'type' => $type, 'difficulty' => 2, 'bloomLevel' => 'APPLY', 'objectiveCode' => 'O1', 'stem' => $stem, 'options' => $options, 'trueFalseAnswer' => $truth,
        'numericAnswer' => 0, 'acceptedAnswers' => [], 'blanks' => [], 'pairs' => [], 'orderedItems' => [],
    ];
    $ai->answer = (string) json_encode(['questions' => [
        $draft('SINGLE_CHOICE', 'ما ناتج $2+3$؟', [['text' => '5', 'correct' => true], ['text' => '6', 'correct' => false], ['text' => '4', 'correct' => false], ['text' => '7', 'correct' => false]]),
        $draft('SINGLE_CHOICE', 'سؤال بإجابتين', [['text' => '1', 'correct' => true], ['text' => '2', 'correct' => true]]),
        $draft('TRUE_FALSE', 'مجموع ١ و١ يساوي ٢', truth: true),
    ]], JSON_UNESCAPED_UNICODE);
    $job = $ask()->assertStatus(202);
    $done = $this->getJson('/api/v1/jobs/'.$job->json('id'), $c['teacherAuth'])->assertOk()->json();
    expect($done['status'])->toBe('SUCCEEDED')->and($done['result']['created'])->toBe(2)->and($done['result']['dropped'])->toBe(1);

    // What left the server: the lesson and its objective, nobody's data.
    expect($ai->sent)->toHaveCount(1);
    expect($ai->sent[0])->toContain('يجمع عددين')->toContain('الجمع')->not->toContain('01012345678')->not->toContain('سارة')->not->toContain($c['tenantId'])->not->toContain('pdf');

    $id = $done['result']['questionIds'][0];
    $q = $this->getJson("/api/v1/questions/{$id}", $c['teacherAuth'])->assertOk()->json();
    expect([$q['status'], $q['source']])->toBe(['DRAFT', 'AI'])->and(json_encode($q['stem']))->toContain('mathInline');

    // Not into an exam, not even by its author, until someone else approves it.
    $exam = $this->postJson('/api/v1/exams', [
        'title' => $name('اختبار'), 'subjectId' => $s->subjects['MATH'], 'gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId, 'durationMin' => 30,
        'variantCount' => 1, 'mode' => 'PAPER', 'heldOn' => now()->addDays(5)->toDateString(),
    ], $c['teacherAuth'])->assertCreated()->json();
    $use = fn () => $this->putJson("/api/v1/exams/{$exam['id']}/structure", ['sections' => [['title' => $name('أول'), 'questions' => [['questionId' => $id]]]]], [...$c['teacherAuth'], ...ExamSchool::ifMatch($exam)]);
    $use()->assertStatus(422)->assertJsonPath('code', 'ai-question-not-approved');
    $this->postJson("/api/v1/questions/{$id}/review", ['action' => 'APPROVE'], [...$c['ownerAuth'], ...ExamSchool::ifMatch($q)])->assertOk();
    $use()->assertOk();

    $ask()->assertStatus(422)->assertJsonPath('code', 'ai-daily-limit');
    $this->deleteJson('/api/v1/ai/settings', [], $c['ownerAuth'])->assertNoContent();
    $ask()->assertStatus(422)->assertJsonPath('code', 'ai-agreement-required');
    expect($ai->sent)->toHaveCount(1);
});

it('removes personal identifiers from text and keeps the numbers of a lesson', function (): void {
    expect(PiiScrubber::clean('اتصل ٠١٠١٢٣٤٥٦٧٨ أو +20 101 234 5678 أو a.b@school.edu.eg، قومي 30101011234567'))
        ->toBe('اتصل [removed] أو [removed] أو [removed]، قومي [removed]')
        ->and(PiiScrubber::clean('احسب 1250 + 3400 وقرّب 3.14159265 إلى منزلتين'))->toBe('احسب 1250 + 3400 وقرّب 3.14159265 إلى منزلتين');
});
