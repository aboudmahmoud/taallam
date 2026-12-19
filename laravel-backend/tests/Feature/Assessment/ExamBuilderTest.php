<?php

declare(strict_types=1);

use Tests\Support\Assessment\ExamFixture;
use Tests\Support\Assessment\ExamSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| AT-6.1 and the exam workflow (Kotlin ExamVariantsIT, first two tests; QuestionPoolIT's blueprint part): three frozen
| variants whose keys match their permutations, question versions kept by the exam, blueprints, review and copies.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('freezes three variants whose keys match their permutations', function (): void {
    $c = ExamSchool::setup('exv-alpha', 9101, $this->otp);
    $exam = ExamFixture::build($c);
    $examId = $exam['id'];
    expect($exam['status'])->toBe('APPROVED')->and($exam['questionCount'])->toBe(20)->and((int) $exam['totalMarks'])->toBe(12 + 4 + 2 + 3 + 2 + 2 + 4)
        ->and($exam['canPrint'])->toBeTrue();

    $questions = [];
    foreach ($exam['sections'] as $s) {
        foreach ($s['questions'] as $q) {
            $questions[$q['id']] = $q;
        }
    }
    $variants = $this->getJson("/api/v1/exams/{$examId}/variants", $c['teacherAuth'])->assertOk()->json();
    expect(array_column($variants, 'label'))->toBe(['A', 'B', 'C'])->and(array_unique(array_column($variants, 'frozen')))->toBe([true]);
    foreach ($variants as $v) {
        expect(array_column($v['questions'], 'number'))->toBe(range(1, 20));
        // Sections keep their order: the 14 choice questions come first on every variant.
        foreach (array_slice($v['questions'], 0, 14) as $q) {
            expect($questions[$q['examQuestionId']]['type'])->toEndWith('CHOICE');
        }
        foreach ($v['questions'] as $i => $q) {
            $k = $v['answerKey'][$i];
            $source = $questions[$q['examQuestionId']];
            switch ($source['type']) {
                case 'SINGLE_CHOICE':
                case 'MULTIPLE_CHOICE':
                    foreach ($k['correct'] as $printed) {
                        expect($source['options'][$q['options'][$printed]]['correct'])->toBeTrue();
                    }
                    expect($k['correct'])->toHaveCount(count(array_filter(array_column($source['options'], 'correct'))));
                    // "لا شيء مما سبق" is fixed in last place.
                    if ($source['type'] === 'SINGLE_CHOICE') {
                        expect($q['options'][3])->toBe(3);
                    }
                    break;
                case 'MATCHING':
                    foreach ($k['sequence'] as $left => $letter) {
                        expect($q['items'][$letter])->toBe($left);
                    }
                    break;
                case 'ORDERING':
                    expect(array_map(static fn (int $p): int => $q['items'][$p], $k['sequence']))->toBe([0, 1, 2]);
                    break;
                case 'TRUE_FALSE':
                    expect($k['answer']['value'])->toBeBool();
                    break;
                case 'NUMERIC':
                    expect($k['answer']['value'])->toBe(4);
                    break;
            }
        }
    }
    expect($variants[1]['questions'])->not->toBe($variants[0]['questions']);

    // Approved exams are frozen; the variants stay the same when read again.
    $this->putJson("/api/v1/exams/{$examId}/structure", ['sections' => []], [...$c['teacherAuth'], ...ExamSchool::ifMatch($exam)])
        ->assertStatus(409)->assertJsonPath('code', 'exam-not-draft');
    expect($this->getJson("/api/v1/exams/{$examId}/variants", $c['ownerAuth'])->assertOk()->getContent())
        ->toBe($this->getJson("/api/v1/exams/{$examId}/variants", $c['teacherAuth'])->getContent());
    // The list shows it with its question count.
    expect($this->getJson('/api/v1/exams?status=APPROVED', $c['ownerAuth'])->assertOk()->json('items.0.questionCount'))->toBe(20);
});

it('applies workflow rules, keeps question versions, draws blueprints and copies', function (): void {
    $c = ExamSchool::setup('exv-beta', 9102, $this->otp);
    $exam = ExamFixture::build($c, approve: false);
    $math = $c['s']->subjects['MATH'];
    $examId = $exam['id'];

    // The author retires their own question; nobody approves their own work.
    $q1 = $this->getJson("/api/v1/questions/{$c['questionIds'][0]}", $c['teacherAuth'])->assertOk();
    $this->postJson("/api/v1/questions/{$c['questionIds'][0]}/review", ['action' => 'RETIRE'], [...$c['teacherAuth'], ...ExamSchool::ifMatch($q1->json())])->assertOk();
    $ownDraft = $this->postJson('/api/v1/questions', ExamSchool::questionBodies($math)[0], $c['ownerAuth'])->assertCreated();
    $this->postJson("/api/v1/questions/{$ownDraft->json('id')}/review", ['action' => 'APPROVE'], [...$c['ownerAuth'], ...ExamSchool::ifMatch($ownDraft->json())])
        ->assertStatus(422)->assertJsonPath('code', 'self-approval');
    $this->getJson("/api/v1/questions/{$ownDraft->json('id')}", $c['teacherAuth'])->assertNotFound();

    // The exam still holds a retired question: submitting is refused until it is replaced.
    $this->postJson("/api/v1/exams/{$examId}/review", ['action' => 'SUBMIT'], [...$c['teacherAuth'], ...ExamSchool::ifMatch($exam)])
        ->assertStatus(409)->assertJsonPath('code', 'question-retired');

    // Editing an approved question makes version 2 (back to DRAFT); the exam keeps version 1.
    $q2 = $this->getJson("/api/v1/questions/{$c['questionIds'][1]}", $c['teacherAuth'])->assertOk();
    $body = [...ExamSchool::questionBodies($math)[1], 'stem' => ExamSchool::doc('Q2S سؤال معدّل $2 + 4$')];
    $edited = $this->putJson("/api/v1/questions/{$c['questionIds'][1]}", $body, [...$c['teacherAuth'], ...ExamSchool::ifMatch($q2->json())])->assertOk();
    expect($edited->json('versionNumber'))->toBe(2)->and($edited->json('status'))->toBe('DRAFT');
    $inExam = collect($this->getJson("/api/v1/exams/{$examId}", $c['teacherAuth'])->assertOk()->json('sections'))->flatMap(static fn (array $s): array => $s['questions'])
        ->firstWhere('questionId', $c['questionIds'][1]);
    expect($inExam['versionNumber'])->toBe(1)->and($inExam['latestVersionNumber'])->toBe(2);
    $this->deleteJson("/api/v1/questions/{$c['questionIds'][1]}", [], $c['ownerAuth'])->assertStatus(409)->assertJsonPath('code', 'question-in-use');

    // Blueprint: 6 approved single-choice questions, drawn the same way from the same seed; a shortage is reported.
    $bp = $this->postJson('/api/v1/exams', ['title' => ['ar' => 'اختبار قصير'], 'subjectId' => $math, 'gradeNodeId' => $c['s']->grades['G1'], 'durationMin' => 20], $c['teacherAuth'])->assertCreated()->json();
    $rules = [['type' => 'SINGLE_CHOICE', 'count' => 6, 'marks' => 2], ['type' => 'TRUE_FALSE', 'count' => 1]];
    $bp = $this->postJson("/api/v1/exams/{$bp['id']}/blueprint", ['rules' => $rules, 'seed' => 777], [...$c['teacherAuth'], ...ExamSchool::ifMatch($bp)])->assertOk()->json();
    $picked = static fn (array $x): array => array_merge(...array_map(static fn (array $s): array => array_column($s['questions'], 'questionId'), $x['sections']));
    $first = $picked($bp);
    expect($first)->toHaveCount(7)->and(array_column(array_column($bp['sections'], 'title'), 'ar'))
        ->toBe(['اختر الإجابة الصحيحة', 'ضع علامة (✓) أمام العبارة الصحيحة وعلامة (✗) أمام الخاطئة'])
        ->and((int) $bp['totalMarks'])->toBe(13)->and($bp['blueprint']['seed'])->toBe(777);
    $bp = $this->postJson("/api/v1/exams/{$bp['id']}/blueprint", ['rules' => $rules, 'seed' => 777], [...$c['teacherAuth'], ...ExamSchool::ifMatch($bp)])->assertOk()->json();
    expect($picked($bp))->toBe($first);
    $this->postJson("/api/v1/exams/{$bp['id']}/blueprint", ['rules' => [['type' => 'ESSAY', 'count' => 5]]], [...$c['teacherAuth'], ...ExamSchool::ifMatch($bp)])
        ->assertStatus(422)->assertJsonPath('code', 'blueprint-short')->assertJsonPath('rules.0.available', 1);

    // Submit → return with a note → resubmit → approve; the author cannot approve.
    $bp = $this->postJson("/api/v1/exams/{$bp['id']}/review", ['action' => 'SUBMIT'], [...$c['teacherAuth'], ...ExamSchool::ifMatch($bp)])->assertOk()->json();
    $this->postJson("/api/v1/exams/{$bp['id']}/review", ['action' => 'APPROVE'], [...$c['teacherAuth'], ...ExamSchool::ifMatch($bp)])->assertForbidden();
    $this->postJson("/api/v1/exams/{$bp['id']}/review", ['action' => 'RETURN'], [...$c['ownerAuth'], ...ExamSchool::ifMatch($bp)])->assertStatus(422)->assertJsonPath('code', 'note-required');
    $bp = $this->postJson("/api/v1/exams/{$bp['id']}/review", ['action' => 'RETURN', 'note' => 'زد سؤالًا مقاليًا'], [...$c['ownerAuth'], ...ExamSchool::ifMatch($bp)])->assertOk()->json();
    expect($bp['status'])->toBe('DRAFT')->and($bp['reviewNote'])->toBe('زد سؤالًا مقاليًا');
    $bp = $this->postJson("/api/v1/exams/{$bp['id']}/review", ['action' => 'SUBMIT'], [...$c['teacherAuth'], ...ExamSchool::ifMatch($bp)])->assertOk()->json();
    expect($bp['canApprove'])->toBeFalse();
    $bp = $this->postJson("/api/v1/exams/{$bp['id']}/review", ['action' => 'APPROVE'], [...$c['ownerAuth'], ...ExamSchool::ifMatch($bp)])->assertOk()->json();
    expect($bp['status'])->toBe('APPROVED')->and($bp['approvedAt'])->not->toBeNull();

    // A template copy is a new draft with the same questions.
    $copy = $this->postJson("/api/v1/exams/{$bp['id']}/copy", ['asTemplate' => true], $c['teacherAuth'])->assertCreated()->json();
    expect($copy['status'])->toBe('DRAFT')->and($copy['isTemplate'])->toBeTrue()->and($picked($copy))->toBe($first)->and((int) $copy['totalMarks'])->toBe(13);
    // The department deletes a draft (teachers hold no delete permission); an approved exam is not deleted.
    $this->deleteJson("/api/v1/exams/{$copy['id']}", [], $c['teacherAuth'])->assertForbidden();
    $this->deleteJson("/api/v1/exams/{$copy['id']}", [], $c['ownerAuth'])->assertNoContent();
    $this->getJson("/api/v1/exams/{$copy['id']}", $c['teacherAuth'])->assertNotFound();
    $this->deleteJson("/api/v1/exams/{$bp['id']}", [], $c['ownerAuth'])->assertStatus(409)->assertJsonPath('code', 'exam-not-draft');
});

it('draws an exam from a pool only', function (): void {
    $e = ExamSchool::setup('pools-bp', 3303, $this->otp);
    $math = $e['s']->subjects['MATH'];
    $six = array_slice($e['questionIds'], 0, 6);
    $pool = $this->postJson('/api/v1/question-pools', ['subjectId' => $math, 'name' => ['ar' => 'مجموعة الجمع'], 'questionIds' => $six], $e['teacherAuth'])->assertCreated();
    $exam = $this->postJson('/api/v1/exams', [
        'title' => ['ar' => 'اختبار من مجموعة'], 'subjectId' => $math, 'gradeNodeId' => $e['s']->grades['G1'], 'academicYearId' => $e['s']->yearId, 'durationMin' => 30, 'mode' => 'ONLINE',
    ], $e['teacherAuth'])->assertCreated()->json();
    $this->postJson("/api/v1/exams/{$exam['id']}/blueprint", ['rules' => [['poolId' => $pool->json('id'), 'count' => 7]]], [...$e['teacherAuth'], ...ExamSchool::ifMatch($exam)])
        ->assertStatus(422)->assertJsonPath('code', 'blueprint-short');
    $drawn = $this->postJson("/api/v1/exams/{$exam['id']}/blueprint", ['rules' => [['poolId' => $pool->json('id'), 'count' => 4]]], [...$e['teacherAuth'], ...ExamSchool::ifMatch($exam)])->assertOk();
    $picked = collect($drawn->json('sections'))->flatMap(static fn (array $s): array => array_column($s['questions'], 'questionId'))->all();
    expect($picked)->toHaveCount(4)->and(array_diff($picked, $six))->toBe([]);
    // The preview of a draft is not frozen; an exam lasts 1 to 600 minutes.
    expect(array_unique(array_column($this->getJson("/api/v1/exams/{$exam['id']}/variants", $e['teacherAuth'])->assertOk()->json(), 'frozen')))->toBe([false]);
    $this->postJson('/api/v1/exams', ['title' => ['ar' => 'x'], 'subjectId' => $math, 'gradeNodeId' => $e['s']->grades['G1'], 'durationMin' => 0], $e['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('field', 'durationMin');
});
