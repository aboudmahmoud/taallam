<?php

declare(strict_types=1);

use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| Grading schemes and results (M16): a letter scale for the year, results per exam and per period from published marks,
| release dates for families, scheme changes that rebuild the results, and the preview (Kotlin EngagementIT, ExamLifecycleIT).
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array<string, mixed> */
function letterScheme(string $yearId, array $extra = []): array
{
    return [
        'academicYearId' => $yearId, 'scaleKind' => 'LETTER', 'passThreshold' => 50, 'rounding' => 'HALF_UP', 'decimals' => 2,
        'categories' => [['key' => 'QUIZ', 'name' => ['ar' => 'اختبار'], 'weight' => 100, 'aggregation' => 'AVERAGE']],
        'bands' => [['minPct' => 90, 'maxPct' => 100, 'letter' => 'A'], ['minPct' => 50, 'maxPct' => 89.99, 'letter' => 'C'], ['minPct' => 0, 'maxPct' => 49.99, 'letter' => 'F']],
        ...$extra,
    ];
}

it('validates schemes and keeps a version of each change', function (): void {
    $c = GradingClass::setup('schemes', 7311, $this->otp);
    $year = $c['s']->yearId;
    $bad = static fn (array $extra, string $code) => test()->postJson('/api/v1/grading-schemes', letterScheme($year, $extra), $c['owner'])->assertStatus(422)->assertJsonPath('code', $code);
    $bad(['categories' => []], 'categories-required');
    $bad(['categories' => [['key' => 'QUIZ', 'name' => ['ar' => 'أ'], 'weight' => 50], ['key' => 'QUIZ', 'name' => ['ar' => 'ب'], 'weight' => 50]]], 'duplicate-category');
    $bad(['categories' => [['key' => 'QUIZ', 'name' => ['ar' => 'أ'], 'weight' => 120]]], 'invalid-weight');
    $bad(['categories' => [['key' => 'QUIZ', 'name' => ['ar' => 'أ'], 'weight' => 100, 'aggregation' => 'BEST_OF_N']]], 'n-required');
    $bad(['decimals' => 5], 'invalid-decimals');
    $bad(['bands' => []], 'bands-required');
    $bad(['bands' => [['minPct' => 50, 'maxPct' => 100, 'letter' => 'A'], ['minPct' => 0, 'maxPct' => 60, 'letter' => 'F']]], 'overlapping-bands');
    $this->postJson('/api/v1/grading-schemes', letterScheme($year, ['scaleKind' => 'SIDEWAYS']), $c['owner'])->assertStatus(400);
    expect($this->postJson('/api/v1/grading-schemes', letterScheme($year), $c['teacherAuth'])->status())->toBeIn([403, 404]);

    $s = $this->postJson('/api/v1/grading-schemes', letterScheme($year), $c['owner'])->assertCreated()
        ->assertJsonPath('schemeVersion', 1)->assertJsonPath('bands.1.maxPct', 89.99)->assertJsonPath('categories.0.aggregation', 'AVERAGE')->json();
    $this->putJson("/api/v1/grading-schemes/{$s['id']}", letterScheme($year, ['passThreshold' => 60]), [...$c['owner'], 'If-Match' => '"9"'])->assertStatus(412);
    $this->putJson("/api/v1/grading-schemes/{$s['id']}", letterScheme($year, ['passThreshold' => 60]), [...$c['owner'], 'If-Match' => '"'.$s['version'].'"'])->assertOk()
        ->assertJsonPath('schemeVersion', 2)->assertJsonPath('passThreshold', 60.0);
    $this->getJson("/api/v1/grading-schemes?academicYearId={$year}", $c['teacherAuth'])->assertOk()->assertJsonCount(1);
});

it('computes results per exam and period, hides unreleased ones from families and follows scheme changes', function (): void {
    $c = GradingClass::setup('results', 7312, $this->otp);
    [$s1, $s2, $s3] = $c['students'];
    $scheme = $this->postJson('/api/v1/grading-schemes', letterScheme($c['s']->yearId), $c['owner'])->assertCreated()->json();
    $a = GradingClass::assessment($c);
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 9.5], ['studentId' => $s2, 'value' => 6], ['studentId' => $s3, 'special' => 'EXC']], $c['teacherAuth'])->assertOk();
    $parent = GradingClass::parentAuth($c, 0, $this->otp);

    // Nothing before publishing; a preview shows what the scheme would give.
    $this->getJson("/api/v1/results?studentId={$s1}", $parent)->assertOk()->assertJsonCount(0);
    $preview = $this->postJson("/api/v1/grading-schemes/{$scheme['id']}/preview", ['periodKind' => 'EXAM', 'periodRef' => $a, 'classIds' => [$c['s']->classes['G1-A']]], $c['owner'])
        ->assertOk()->json();
    expect(array_column($preview, 'letter', 'studentId'))->toMatchArray([$s1 => 'A', $s2 => 'C'])->and($preview[0]['published'])->toBeFalse();

    GradingClass::publish($c, $a);
    $exam = $this->getJson("/api/v1/results?studentId={$s1}&periodKind=EXAM&periodRef={$a}", $parent)->assertOk()->assertJsonCount(1)->json('0');
    expect($exam['percent'])->toBe(95.0)->and($exam['letter'])->toBe('A')->and($exam['passed'])->toBeTrue()->and($exam['classRank'])->toBe(1)
        ->and($exam['classSize'])->toBe(2)->and($exam['schemeVersion'])->toBe(1)->and($exam['visibleFrom'])->toBe(AttendanceClass::today()->toDateString());
    // The excused student has no percent and no rank and is left out of the class size; the period result holds the same mark.
    $this->getJson("/api/v1/results?studentId={$s3}&periodKind=EXAM&periodRef={$a}", $c['owner'])->assertOk()->assertJsonPath('0.percent', null)->assertJsonPath('0.classRank', null);
    $this->getJson("/api/v1/results?studentId={$s1}&periodKind={$c['periodKind']}&periodRef={$c['period']}", $parent)->assertOk()->assertJsonPath('0.percent', 95.0);
    // A parent cannot read another family's results; a learner names a student of theirs or nobody.
    $this->getJson("/api/v1/results?studentId={$s2}", $parent)->assertNotFound();
    $this->getJson("/api/v1/results?classId={$c['s']->classes['G1-A']}", $parent)->assertNotFound();
    // Naming nobody gives a parent their own children, with the name of each exam and period.
    $mine = collect($this->getJson('/api/v1/results', $parent)->assertOk()->json());
    expect($mine->pluck('studentId')->unique()->all())->toBe([$s1])->and($mine->firstWhere('periodKind', 'EXAM')['title']['ar'])->not->toBeEmpty()
        ->and($mine->firstWhere('periodRef', $c['period'])['title']['ar'])->not->toBeEmpty();
    $this->getJson('/api/v1/results', $c['owner'])->assertStatus(422)->assertJsonPath('code', 'student-or-class-required');
    // A date range is computed on request.
    $today = AttendanceClass::today()->toDateString();
    $this->getJson("/api/v1/results?studentId={$s2}&periodKind=RANGE&from={$today}&to={$today}", $c['owner'])->assertOk()->assertJsonPath('0.percent', 60.0)
        ->assertJsonPath('0.letter', 'C')->assertJsonPath('0.published', true);

    // Raising the C band's floor to 61 % turns 60 % into an F.
    $bands = [['minPct' => 90, 'maxPct' => 100, 'letter' => 'A'], ['minPct' => 61, 'maxPct' => 89.99, 'letter' => 'C'], ['minPct' => 0, 'maxPct' => 60.99, 'letter' => 'F']];
    $this->putJson("/api/v1/grading-schemes/{$scheme['id']}", letterScheme($c['s']->yearId, ['bands' => $bands]), [...$c['owner'], 'If-Match' => '"'.$scheme['version'].'"'])->assertOk();
    $this->getJson("/api/v1/results?studentId={$s2}&periodKind=EXAM&periodRef={$a}", $c['owner'])->assertOk()->assertJsonPath('0.letter', 'F')->assertJsonPath('0.schemeVersion', 2);

    // Marks released later stay hidden from the family until the day.
    $b = GradingClass::assessment($c);
    $this->putJson("/api/v1/assessments/{$b}/marks", [['studentId' => $s1, 'value' => 5], ['studentId' => $s2, 'value' => 5], ['studentId' => $s3, 'value' => 5]], $c['teacherAuth'])->assertOk();
    GradingClass::publish($c, $b, AttendanceClass::today()->addDays(3));
    $this->getJson("/api/v1/results?studentId={$s1}&periodKind=EXAM&periodRef={$b}", $parent)->assertOk()->assertJsonCount(0);
    $this->getJson("/api/v1/results?studentId={$s1}&periodKind=EXAM&periodRef={$b}", $c['owner'])->assertOk()->assertJsonCount(1);
});
