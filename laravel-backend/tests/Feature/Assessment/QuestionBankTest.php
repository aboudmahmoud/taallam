<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Assessment\ExamSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| The question bank (R11) and question pools (Kotlin QuestionPoolIT, without the blueprint draw, which comes with the
| exam builder): per-type rules, versions, review and retirement, who sees what, and pool rules.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('keeps versions, reviews with four eyes and shows a teacher only approved questions of their subjects', function (): void {
    $e = ExamSchool::setup('qbank', 3401, $this->otp, approve: false);
    $math = $e['s']->subjects['MATH'];
    $first = $e['questionIds'][0];

    $q = $this->getJson("/api/v1/questions/{$first}", $e['teacherAuth'])->assertOk();
    expect($q->json('status'))->toBe('DRAFT')->and($q->json('versionNumber'))->toBe(1)->and($q->json('canEdit'))->toBeTrue()
        ->and($q->json('options'))->toHaveCount(4)->and($q->json('options.3.fixed'))->toBeTrue()->and($q->json('authorName.ar'))->toBe('المعلمة سارة');
    // Every common type was accepted; the list pages by id.
    $page = $this->getJson('/api/v1/questions?limit=15', $e['teacherAuth'])->assertOk();
    expect($page->json('items'))->toHaveCount(15)->and($page->json('nextCursor'))->not->toBeNull();
    $rest = $this->getJson('/api/v1/questions?limit=15&cursor='.$page->json('nextCursor'), $e['teacherAuth'])->assertOk();
    expect($rest->json('items'))->toHaveCount(5)->and($rest->json('nextCursor'))->toBeNull();
    expect(collect($this->getJson('/api/v1/questions?type=ESSAY', $e['teacherAuth'])->json('items'))->pluck('rubric.criteria')->first())->toHaveCount(2);

    // Per-type rules name the field at fault.
    $bad = static fn (array $over): array => [...ExamSchool::questionBodies($math)[0], ...$over];
    $this->postJson('/api/v1/questions', $bad(['options' => [['body' => ExamSchool::doc('1'), 'correct' => true], ['body' => ExamSchool::doc('2'), 'correct' => true]]]), $e['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid-question')->assertJsonPath('field', 'options');
    $this->postJson('/api/v1/questions', $bad(['type' => 'TRUE_FALSE', 'options' => []]), $e['teacherAuth'])->assertStatus(422)->assertJsonPath('field', 'answerSpec.value');
    $this->postJson('/api/v1/questions', $bad(['difficulty' => 6]), $e['teacherAuth'])->assertStatus(422)->assertJsonPath('field', 'difficulty');
    $this->postJson('/api/v1/questions', $bad(['stem' => ['type' => 'doc', 'content' => []]]), $e['teacherAuth'])->assertStatus(422)->assertJsonPath('field', 'stem');
    $this->postJson('/api/v1/questions', [...ExamSchool::questionBodies($math)[19], 'defaultMarks' => 5], $e['teacherAuth'])->assertStatus(422)->assertJsonPath('field', 'rubric');

    // Nobody approves their own question; the owner approves (If-Match is checked).
    $this->postJson("/api/v1/questions/{$first}/review", ['action' => 'APPROVE'], $e['teacherAuth'])->assertForbidden();
    $this->postJson("/api/v1/questions/{$first}/review", ['action' => 'APPROVE'], [...$e['ownerAuth'], 'If-Match' => '"9"'])->assertStatus(412);
    $approved = $this->postJson("/api/v1/questions/{$first}/review", ['action' => 'APPROVE'], [...$e['ownerAuth'], ...ExamSchool::ifMatch($q->json())])->assertOk();
    expect($approved->json('status'))->toBe('APPROVED')->and($approved->json('approvedAt'))->not->toBeNull();
    $this->postJson("/api/v1/questions/{$first}/review", ['action' => 'APPROVE'], $e['ownerAuth'])->assertStatus(409)->assertJsonPath('code', 'question-not-draft');

    // Metadata changes in place; a content change is a new version and goes back to draft.
    $body = ExamSchool::questionBodies($math)[0];
    $meta = $this->putJson("/api/v1/questions/{$first}", [...$body, 'difficulty' => 5, 'tags' => ['جمع']], [...$e['teacherAuth'], ...ExamSchool::ifMatch($approved->json())])->assertOk();
    expect($meta->json('versionNumber'))->toBe(1)->and($meta->json('status'))->toBe('APPROVED')->and($meta->json('tags'))->toBe(['جمع']);
    $content = $this->putJson("/api/v1/questions/{$first}", [...$body, 'difficulty' => 5, 'tags' => ['جمع'], 'stem' => ExamSchool::doc('احسب $1+1$')], $e['teacherAuth'])->assertOk();
    expect($content->json('versionNumber'))->toBe(2)->and($content->json('status'))->toBe('DRAFT')->and($content->json('approvedAt'))->toBeNull();
    $history = $this->getJson("/api/v1/questions/{$first}/versions", $e['teacherAuth'])->assertOk()->json();
    expect(array_column($history, 'versionNumber'))->toBe([1, 2])->and($history[0]['stem'])->toEqual($body['stem']);
    // Search finds the new text, Arabic-normalised.
    expect(array_column($this->getJson('/api/v1/questions?q='.urlencode('احسب'), $e['teacherAuth'])->json('items'), 'id'))->toContain($first);

    // A second teacher of the subject sees only approved questions; they cannot change someone else's.
    $other = AttendanceClass::staff($e['s'], 'المعلم سامي', '+2010340108', true);
    $this->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $e['s']->yearId, 'teacherId' => $other, 'subjectId' => $math, 'classSectionId' => $e['s']->classes['G1-B'],
        'validFrom' => AttendanceClass::today()->subDays(30)->toDateString(),
    ], $e['ownerAuth'])->assertCreated();
    $otherAuth = AttendanceClass::teacherAuth($e['s'], $e['tenantId'], $e['code'], $other, '+2010340108', $this->otp);
    $second = $e['questionIds'][1];
    $this->getJson("/api/v1/questions/{$second}", $otherAuth)->assertNotFound();
    $q2 = $this->getJson("/api/v1/questions/{$second}", $e['ownerAuth'])->assertOk();
    $this->postJson("/api/v1/questions/{$second}/review", ['action' => 'APPROVE'], [...$e['ownerAuth'], ...ExamSchool::ifMatch($q2->json())])->assertOk();
    $seen = $this->getJson("/api/v1/questions/{$second}", $otherAuth)->assertOk();
    expect($seen->json('canEdit'))->toBeFalse()->and(array_column($this->getJson('/api/v1/questions', $otherAuth)->json('items'), 'id'))->toBe([$second]);
    $this->putJson("/api/v1/questions/{$second}", ExamSchool::questionBodies($math)[1], $otherAuth)->assertStatus(422)->assertJsonPath('code', 'question-read-only');

    // Retire and reinstate; the author deletes a draft question no exam uses (the delete permission is the department's).
    $retired = $this->postJson("/api/v1/questions/{$second}/review", ['action' => 'RETIRE', 'note' => 'قديم'], $e['ownerAuth'])->assertOk();
    expect($retired->json('status'))->toBe('RETIRED');
    $this->postJson("/api/v1/questions/{$second}/review", ['action' => 'REINSTATE'], $e['ownerAuth'])->assertOk()->assertJsonPath('status', 'APPROVED');
    $this->postJson("/api/v1/questions/{$second}/review", ['action' => 'BURN'], $e['ownerAuth'])->assertStatus(422)->assertJsonPath('code', 'invalid-action');
    $this->deleteJson("/api/v1/questions/{$e['questionIds'][2]}", [], $e['ownerAuth'])->assertNoContent();
    $this->getJson("/api/v1/questions/{$e['questionIds'][2]}", $e['teacherAuth'])->assertNotFound();
    expect(DB::table('audit_audit_event')->where('action', 'question.approve')->count())->toBe(2);
});

it('keeps pools to one subject, the live version and what the caller may see', function (): void {
    $e = ExamSchool::setup('pools', 3301, $this->otp);
    $math = $e['s']->subjects['MATH'];
    $six = array_slice($e['questionIds'], 0, 6);
    $body = static fn (string $name, array $ids): array => ['subjectId' => $math, 'name' => ['ar' => $name], 'questionIds' => $ids];

    $pool = $this->postJson('/api/v1/question-pools', $body('مجموعة الجمع', $six), $e['teacherAuth'])->assertCreated();
    expect($pool->json('questionIds'))->toBe($six)->and($pool->json('approved'))->toBe(6);
    $id = $pool->json('id');
    expect($this->getJson("/api/v1/question-pools?subjectId={$math}", $e['ownerAuth'])->assertOk()->json('0.canEdit'))->toBeTrue();

    // Changes need the live version; unknown questions are refused.
    $changed = $this->putJson("/api/v1/question-pools/{$id}", $body('مجموعة الجمع', array_slice($six, 0, 2)), [...$e['teacherAuth'], ...ExamSchool::ifMatch($pool->json())])->assertOk();
    expect($changed->json('questionIds'))->toHaveCount(2);
    $this->putJson("/api/v1/question-pools/{$id}", $body('قديم', $six), [...$e['teacherAuth'], ...ExamSchool::ifMatch($pool->json())])->assertStatus(412);
    $this->postJson('/api/v1/question-pools', $body('خطأ', [$id]), $e['teacherAuth'])->assertNotFound();

    // Another institution sees nothing of it; a teacher cannot change the department's pool.
    $other = ExamSchool::setup('pools-other', 3302, $this->otp, approve: false);
    $this->getJson("/api/v1/question-pools/{$id}", $other['ownerAuth'])->assertNotFound();
    expect($this->getJson('/api/v1/question-pools', $other['ownerAuth'])->assertOk()->json())->toBe([]);
    $this->postJson('/api/v1/question-pools', ['subjectId' => $other['s']->subjects['MATH'], 'name' => ['ar' => 'x'], 'questionIds' => [$six[0]]], $other['ownerAuth'])->assertNotFound();
    $office = $this->postJson('/api/v1/question-pools', $body('مجموعة القسم', $six), $e['ownerAuth'])->assertCreated();
    $this->deleteJson("/api/v1/question-pools/{$office->json('id')}", [], $e['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'pool-read-only');
    $this->deleteJson("/api/v1/question-pools/{$id}", [], $e['teacherAuth'])->assertNoContent();
    $this->getJson("/api/v1/question-pools/{$id}", $e['teacherAuth'])->assertNotFound();
});
