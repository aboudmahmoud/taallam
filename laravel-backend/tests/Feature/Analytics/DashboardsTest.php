<?php

declare(strict_types=1);

use Illuminate\Support\Sleep;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Communication\ChatSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| R28.1 and R30 (Kotlin AnalyticsCacheIT, with surveys and observations): kept dashboards reach only people who would
| get the same answer; students and parents rate the teachers who teach them, and only aggregates of five or more
| responses reach the evaluation; observations feed it at once.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('keeps a dashboard only for the same institution, scope and permissions', function (): void {
    $a = ChatSchool::setup('cache-a', 83, $this->otp);
    $b = ChatSchool::setup('cache-b', 84, $this->otp);
    $at = fn (array $auth, string $kind = 'institution'): string => (string) $this->getJson("/api/v1/dashboards/{$kind}", $auth)->assertOk()->json('generatedAt');

    $first = $at($a['owner']);
    expect($at($a['owner']))->toBe($first);
    Sleep::usleep(2000);
    expect($at($a['supervisor']))->not->toBe($first)->and($at($b['owner']))->not->toBe($first);

    // The owner's finance dashboard is kept; somebody without the permission is still refused, before and after.
    $finance = $at($a['owner'], 'finance');
    $this->getJson('/api/v1/dashboards/finance', $a['teacher'])->assertForbidden();
    expect($at($a['owner'], 'finance'))->toBe($finance);

    // Two students of one class open the same address and see their own figures.
    $mine = array_map(function (array $auth): string {
        Sleep::usleep(2000);

        return (string) $this->getJson('/api/v1/dashboards/me', $auth)->assertOk()->json('generatedAt');
    }, $a['students']);
    expect(array_unique($mine))->toHaveCount(2);
    $this->getJson("/api/v1/dashboards/me?scopeId={$a['studentIds'][1]}", $a['students'][0])->assertNotFound();

    // Every kind answers with widgets; unknown kinds and the platform console (no back office yet) do not.
    expect(array_column($this->getJson("/api/v1/dashboards/class?scopeId={$a['s']->classes['G1-A']}", $a['owner'])->assertOk()->json('widgets'), 'key'))
        ->toBe(['students', 'average', 'pass-rate', 'attendance', 'subject-averages', 'distribution', 'attendance-trend', 'early-warnings'])
        ->and($this->getJson("/api/v1/dashboards/grade?scopeId={$a['s']->grades['G1']}", $a['owner'])->assertOk()->json('widgets.0.key'))->toBe('classes')
        ->and($this->getJson('/api/v1/dashboards/branch', $a['supervisor'])->assertOk()->json('widgets.4.key'))->toBe('warnings')
        ->and($this->getJson('/api/v1/dashboards/me', $a['teacher'])->assertOk()->json('widgets.0.key'))->toBe('students');
    $this->getJson('/api/v1/dashboards/branch', $a['owner'])->assertStatus(422)->assertJsonPath('code', 'scope-required');
    $this->getJson('/api/v1/dashboards/nothing', $a['owner'])->assertStatus(422)->assertJsonPath('code', 'unknown-dashboard');
    $this->getJson('/api/v1/dashboards/platform', $a['owner'])->assertNotFound();
});

it('collects survey responses and observations into the teacher evaluation', function (): void {
    $c = ChatSchool::setup('surveys', 85, $this->otp);
    $today = AttendanceClass::today();
    $teacherId = (string) $this->getJson('/api/v1/teaching-assignments', $c['owner'])->assertOk()->json('0.teacherId');
    $survey = $this->postJson('/api/v1/surveys', [
        'title' => ['ar' => 'تقييم المعلمين'], 'audience' => 'BOTH', 'opensOn' => $today->subDay()->toDateString(), 'closesOn' => $today->addDays(7)->toDateString(),
        'questions' => [['key' => 'clarity', 'text' => ['ar' => 'وضوح الشرح']], ['key' => 'respect', 'text' => ['ar' => 'الاحترام']]],
    ], $c['owner'])->assertCreated()->json();
    expect($survey['responses'])->toBe(0);
    $this->postJson('/api/v1/surveys', [...$survey, 'questions' => [['key' => 'a', 'text' => ['ar' => 'x']], ['key' => 'a', 'text' => ['ar' => 'y']]]], $c['owner'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid-questions');

    // The student sees the open survey without counts, and the teacher who teaches them.
    $seen = $this->getJson('/api/v1/surveys', $c['students'][0])->assertOk()->json();
    expect(array_column($seen, 'id'))->toBe([$survey['id']])->and($seen[0]['responses'])->toBeNull();
    $teachers = $this->getJson("/api/v1/surveys/{$survey['id']}/teachers", $c['students'][0])->assertOk()->json();
    expect(array_column($teachers, 'teacherId'))->toBe([$teacherId])->and($teachers[0]['answered'])->toBeFalse();

    $respond = fn (array $auth, array $answers) => $this->postJson("/api/v1/surveys/{$survey['id']}/responses", ['subjectTeacherId' => $teacherId, 'answers' => $answers], $auth);
    $respond($c['students'][0], ['clarity' => 5, 'respect' => 4])->assertCreated();
    $respond($c['students'][0], ['clarity' => 5])->assertStatus(422)->assertJsonPath('code', 'already-answered');
    $respond($c['students'][1], ['nope' => 5])->assertStatus(422)->assertJsonPath('code', 'unknown-question');
    $respond($c['students'][1], ['clarity' => 6])->assertStatus(422)->assertJsonPath('code', 'invalid-answers');
    $respond($c['parent'], ['clarity' => 3, 'respect' => 3])->assertCreated();
    $this->getJson("/api/v1/surveys/{$survey['id']}/teachers", $c['owner'])->assertStatus(422)->assertJsonPath('code', 'not-a-respondent');
    expect($this->getJson("/api/v1/surveys/{$survey['id']}/teachers", $c['students'][0])->json('0.answered'))->toBeTrue()
        ->and($this->getJson('/api/v1/surveys', $c['owner'])->json('0.responses'))->toBe(2);

    // Two responses stay hidden (fewer than five); an observation counts at once.
    $this->postJson('/api/v1/observations', ['teacherId' => $teacherId, 'observedOn' => $today->toDateString(), 'scores' => ['planning' => 4, 'management' => 5]], $c['owner'])
        ->assertCreated()->assertJsonStructure(['id']);
    $this->postJson('/api/v1/observations', ['teacherId' => $teacherId, 'observedOn' => $today->addDay()->toDateString(), 'scores' => ['planning' => 4]], $c['owner'])
        ->assertStatus(422)->assertJsonPath('code', 'observed-in-future');
    $this->postJson('/api/v1/observations', ['teacherId' => $teacherId, 'observedOn' => $today->toDateString(), 'scores' => ['planning' => 0]], $c['owner'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid-scores');
    $components = collect($this->getJson("/api/v1/analytics/teachers/{$teacherId}/evaluation", $c['owner'])->assertOk()->json('components'))->keyBy('key');
    expect($components['surveys']['score'])->toBeNull()->and($components['surveys']['count'])->toBe(0)
        ->and($components['observations']['raw'])->toEqual(4.5)->and($components['observations']['score'])->toEqual(87.5);

    // Weights must add up to 100.
    $this->putJson('/api/v1/analytics/teacher-evaluation/weights', ['results' => 50, 'resultsTrend' => 10, 'coverage' => 10, 'punctuality' => 10, 'gradingTurnaround' => 10,
        'surveys' => 10, 'observations' => 10], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'weights-must-total-100');
    $this->putJson('/api/v1/analytics/teacher-evaluation/weights', ['results' => 40, 'resultsTrend' => 10, 'coverage' => 10, 'punctuality' => 10, 'gradingTurnaround' => 10,
        'surveys' => 10, 'observations' => 10], $c['owner'])->assertOk();
    expect($this->getJson('/api/v1/analytics/teacher-evaluation/weights', $c['owner'])->assertOk()->json('results'))->toEqual(40.0);
});
