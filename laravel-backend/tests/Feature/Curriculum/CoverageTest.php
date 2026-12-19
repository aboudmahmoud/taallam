<?php

declare(strict_types=1);

use App\Modules\Imports\Sheets\Xlsx;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| AT-5.1 (Kotlin CoverageIT): a plan of 12 lessons over 6 weeks; by week 3 (6 planned) only 4 taught → BEHIND; after 6
| taught → ON_TRACK. Also: lessons in use cannot be removed, teachers see only their classes, SYLLABUS import. The offline
| mark-taught replay goes through the offline sync ops.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array{s: School, teacher: array<string, string>, teacherId: string, syllabus: array<string, mixed>} */
function coverageSetup(string $code, string $phone, string $teacherPhone, CapturingOtpSender $otp): array
{
    $t = test();
    $tenant = Provisioning::provision($code, $phone);
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $phone, $otp)];
    $today = CarbonImmutable::now('Africa/Cairo')->startOfDay();
    $s = School::setup($owner, $today->subDays(60)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
    $teacher = (string) $t->postJson('/api/v1/staff', ['branchId' => $s->branchId, 'fullName' => ['ar' => 'المعلم أحمد'], 'phone' => $teacherPhone, 'jobTitle' => 'معلم'], $owner)
        ->assertCreated()->json('id');
    $t->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes['G1-A'],
        'validFrom' => $today->subDays(60)->toDateString(),
    ], $owner)->assertCreated();
    $userId = $t->getJson("/api/v1/staff/{$teacher}", $owner)->assertOk()->json('userId');
    $role = collect($t->getJson('/api/v1/roles', $owner)->assertOk()->json())->firstWhere('key', 'teacher');
    $t->postJson("/api/v1/users/{$userId}/role-assignments", ['roleId' => $role['id'], 'scopeType' => 'ASSIGNMENTS', 'scopeId' => $teacher], $owner)->assertCreated();
    $teacherAuth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $teacherPhone, $otp)];

    $units = [];
    foreach ([1, 2] as $u) {
        $lessons = [];
        foreach (range(1, 6) as $l) {
            $lessons[] = ['code' => "U{$u}-L{$l}", 'title' => ['ar' => "الدرس {$l}"], 'plannedPeriods' => 2,
                'objectives' => [['code' => 'O1', 'text' => ['ar' => "هدف الدرس {$l}"], 'bloomLevel' => 'UNDERSTAND']]];
        }
        $units[] = ['code' => "U{$u}", 'title' => ['ar' => "الوحدة {$u}"], 'lessons' => $lessons];
    }
    $syllabus = $t->postJson('/api/v1/syllabi', ['subjectId' => $s->subjects['MATH'], 'gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId, 'units' => $units], $owner)
        ->assertCreated()->json();

    return ['s' => $s, 'teacher' => $teacherAuth, 'teacherId' => $teacher, 'syllabus' => $syllabus];
}

/**
 * @param  array<string, mixed>  $syllabus
 * @return list<string>
 */
function coverageLessonIds(array $syllabus): array
{
    return array_merge(...array_map(static fn (array $u): array => array_column($u['lessons'], 'id'), $syllabus['units']));
}

it('reports coverage behind at week three with four of six taught and on track after six', function (): void {
    $c = coverageSetup('cov-alpha', '+201000008101', '+201081010009', $this->otp);
    $s = $c['s'];
    $lessons = coverageLessonIds($c['syllabus']);
    expect($lessons)->toHaveCount(12)
        ->and($c['syllabus']['units'][0]['lessons'][0]['objectives'][0]['bloomLevel'])->toBe('UNDERSTAND');
    $this->postJson('/api/v1/syllabi', ['subjectId' => $s->subjects['MATH'], 'gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId], $s->auth)
        ->assertStatus(409)->assertJsonPath('code', 'syllabus-exists');

    // Week 1 starts on the Monday at least 14 days ago, so week 3 has already begun today.
    $week1 = CarbonImmutable::now('Africa/Cairo')->startOfDay()->subDays(14);
    $week1 = $week1->subDays(($week1->dayOfWeekIso - 1));
    $items = array_map(static fn (int $i): array => ['lessonId' => $lessons[$i], 'weekStart' => $week1->addWeeks(intdiv($i, 2))->toDateString(), 'ordinal' => $i % 2 + 1], array_keys($lessons));
    $plan = $this->postJson('/api/v1/teaching-plans', ['syllabusId' => $c['syllabus']['id'], 'classSectionId' => $s->classes['G1-A'], 'termId' => $s->termIds[0], 'items' => $items], $c['teacher'])
        ->assertCreated()->json();
    expect($plan['items'])->toHaveCount(12)->and($plan['status'])->toBe('DRAFT')->and($plan['subjectId'])->toBe($s->subjects['MATH']);
    $planId = $plan['id'];

    $asOf = $week1->addWeeks(2)->addDays(2)->toDateString();
    $teach = fn (int $i, CarbonImmutable $on) => $this->postJson("/api/v1/teaching-plans/{$planId}/deliveries", ['lessonId' => $lessons[$i], 'taughtOn' => $on->toDateString(), 'periodNo' => 1],
        [...$c['teacher'], 'Idempotency-Key' => "teach-{$i}"])->assertCreated();
    foreach (range(0, 3) as $i) {
        $teach($i, $week1->addDays($i));
    }
    // A retry with the same key does not record the lesson twice.
    $teach(3, $week1->addDays(3));
    $deliveries = $this->getJson("/api/v1/teaching-plans/{$planId}/deliveries", $c['teacher'])->assertOk()->json();
    expect($deliveries)->toHaveCount(4)->and($deliveries[0]['teacherId'])->toBe($c['teacherId']);

    $coverage = fn (): array => $this->getJson("/api/v1/coverage?classId={$s->classes['G1-A']}&asOf={$asOf}", $s->auth)->assertOk()->json();
    $behind = $coverage();
    expect($behind)->toHaveCount(1)
        ->and($behind[0])->toMatchArray(['plannedToDate' => 6, 'taughtToDate' => 4, 'totalLessons' => 12, 'weeksDelta' => -1.0, 'status' => 'BEHIND', 'teacherId' => $c['teacherId']]);

    // Lesson 5 taught offline; the phone replays the op after a lost response.
    $op = ['opId' => (string) Str::uuid7(), 'type' => 'curriculum.mark-taught', 'createdAt' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
        'payload' => ['planId' => $planId, 'lessonId' => $lessons[4], 'taughtOn' => $week1->addDays(7)->toDateString()]];
    $this->postJson('/api/v1/sync/ops', [$op], $c['teacher'])->assertOk()->assertJsonPath('0.status', 'APPLIED')->assertJsonPath('0.result.lessonId', $lessons[4]);
    $this->postJson('/api/v1/sync/ops', [$op], $c['teacher'])->assertOk()->assertJsonPath('0.status', 'DUPLICATE')->assertJsonPath('0.result.lessonId', $lessons[4]);
    $teach(5, $week1->addDays(8));
    expect($coverage()[0])->toMatchArray(['taughtToDate' => 6, 'weeksDelta' => 0.0, 'status' => 'ON_TRACK']);

    // A wider tolerance and a teacher filter behave.
    expect($this->getJson('/api/v1/curriculum/settings', $s->auth)->assertOk()->json())->toBe(['coverageToleranceWeeks' => 1.0]);
    $this->putJson('/api/v1/curriculum/settings', ['coverageToleranceWeeks' => 2.0], $s->auth)->assertOk()->assertExactJson(['coverageToleranceWeeks' => 2.0]);
    $this->putJson('/api/v1/curriculum/settings', ['coverageToleranceWeeks' => 11], $s->auth)->assertStatus(422)->assertJsonPath('code', 'invalid-tolerance');
    expect($this->getJson('/api/v1/coverage?teacherId=0190a4c2-0000-7000-8000-000000000001&asOf='.$asOf, $s->auth)->assertOk()->json())->toBe([]);

    // Taught lessons cannot be removed from the syllabus.
    $trimmed = array_map(static fn (array $u): array => ['id' => $u['id'], 'code' => $u['code'], 'title' => $u['title'],
        'lessons' => array_map(static fn (array $l): array => ['id' => $l['id'], 'code' => $l['code'], 'title' => $l['title']], array_slice($u['lessons'], 1))], $c['syllabus']['units']);
    $body = ['subjectId' => $s->subjects['MATH'], 'gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId, 'units' => $trimmed];
    $this->putJson("/api/v1/syllabi/{$c['syllabus']['id']}", $body, [...$s->auth, 'If-Match' => "\"{$c['syllabus']['version']}\""])
        ->assertStatus(409)->assertJsonPath('code', 'lesson-in-use');
    // Moving the plan's weeks bumps its version; the old version is stale.
    $moved = $this->putJson("/api/v1/teaching-plans/{$planId}", ['items' => array_slice($items, 0, 6)], [...$c['teacher'], 'If-Match' => "\"{$plan['version']}\""])->assertOk()->json();
    expect($moved['items'])->toHaveCount(6)->and($moved['version'])->toBeGreaterThan($plan['version']);
    $this->putJson("/api/v1/teaching-plans/{$planId}", ['items' => $items, 'status' => 'APPROVED'], [...$c['teacher'], 'If-Match' => "\"{$moved['version']}\""])
        ->assertStatus(422)->assertJsonPath('code', 'approval-required');
    $this->putJson("/api/v1/teaching-plans/{$planId}", ['items' => $items], [...$c['teacher'], 'If-Match' => "\"{$plan['version']}\""])->assertStatus(412);
});

it('does not let teachers plan or mark for classes they do not teach', function (): void {
    $c = coverageSetup('cov-beta', '+201000008102', '+201081020009', $this->otp);
    $s = $c['s'];
    $lessons = coverageLessonIds($c['syllabus']);
    $today = CarbonImmutable::now('Africa/Cairo')->startOfDay();
    $week1 = $today->subDays($today->dayOfWeekIso - 1)->toDateString();
    $body = fn (string $class): array => ['syllabusId' => $c['syllabus']['id'], 'classSectionId' => $s->classes[$class], 'termId' => $s->termIds[0], 'items' => [['lessonId' => $lessons[0], 'weekStart' => $week1]]];
    $this->postJson('/api/v1/teaching-plans', $body('G1-B'), $c['teacher'])->assertNotFound();
    // The office plans G1-B; the teacher neither sees nor marks it.
    $plan = $this->postJson('/api/v1/teaching-plans', $body('G1-B'), $s->auth)->assertCreated()->json();
    $this->postJson('/api/v1/teaching-plans', $body('G1-B'), $s->auth)->assertStatus(409)->assertJsonPath('code', 'plan-exists');
    expect($this->getJson('/api/v1/teaching-plans', $c['teacher'])->assertOk()->json())->toBe([]);
    $this->postJson("/api/v1/teaching-plans/{$plan['id']}/deliveries", ['lessonId' => $lessons[0], 'taughtOn' => $today->toDateString()], $c['teacher'])->assertNotFound();
    // Nobody teaches G1-B, so the office cannot record a delivery for it either.
    $this->postJson("/api/v1/teaching-plans/{$plan['id']}/deliveries", ['lessonId' => $lessons[0], 'taughtOn' => $today->toDateString()], $s->auth)
        ->assertStatus(422)->assertJsonPath('code', 'no-teacher');
    // Future dates are refused.
    $mine = $this->postJson('/api/v1/teaching-plans', $body('G1-A'), $c['teacher'])->assertCreated()->json();
    $this->postJson("/api/v1/teaching-plans/{$mine['id']}/deliveries", ['lessonId' => $lessons[0], 'taughtOn' => $today->addDays(3)->toDateString()], $c['teacher'])
        ->assertStatus(422)->assertJsonPath('code', 'taught-in-future');
    $this->postJson('/api/v1/teaching-plans', [...$body('G1-A'), 'termId' => $s->termIds[1], 'items' => [['lessonId' => $s->yearId, 'weekStart' => $week1]]], $s->auth)
        ->assertStatus(422)->assertJsonPath('code', 'lesson-not-in-syllabus');
});

it('builds the syllabus tree from an import and updates it with a second import', function (): void {
    $tenant = Provisioning::provision('cov-gamma', '+201000008103');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'cov-gamma', '+201000008103', $this->otp)];
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $headers = ['subjectCode', 'gradeCode', 'unitCode', 'unitTitleAr', 'lessonCode', 'lessonTitleAr', 'plannedPeriods', 'objectiveCode', 'objectiveAr', 'bloomLevel'];
    $import = function (array $rows) use ($owner, $s, $headers): array {
        $sheet = [array_map(static fn (string $h): array => ['value' => $h], $headers)];
        foreach ($rows as $r) {
            $sheet[] = array_map(static fn (?string $v): array => ['value' => $v], $r);
        }
        $bytes = Xlsx::write([['name' => 'المنهج', 'rtl' => true, 'widths' => [], 'rows' => $sheet]]);
        $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $ticket = $this->postJson('/api/v1/files', ['fileName' => 'syllabus.xlsx', 'mime' => $mime, 'size' => strlen($bytes), 'purpose' => 'IMPORT'], $owner)->assertCreated();
        $this->call('PUT', $ticket->json('uploadUrl'), [], [], [], $this->transformHeadersToServerVars($owner + ['Content-Type' => $mime]), $bytes)->assertOk();
        $dry = $this->postJson('/api/v1/imports', ['entity' => 'SYLLABUS', 'fileId' => $ticket->json('fileId'), 'dryRun' => true, 'options' => ['academicYearId' => $s->yearId]], $owner)->assertStatus(202)->json('id');
        $commit = $this->postJson("/api/v1/imports/{$dry}/commit", ['skipInvalidRows' => true], $owner)->assertStatus(202)->json('id');

        return $this->getJson("/api/v1/imports/{$commit}/report", $owner)->assertOk()->json();
    };
    $report = $import([
        ['MATH', 'G1', 'U1', 'الأعداد', 'U1-L1', 'العد حتى ١٠', '٢', 'O1', 'يعد حتى ١٠', 'REMEMBER'],
        ['MATH', 'G1', 'U1', 'الأعداد', 'U1-L1', 'العد حتى ١٠', '2', 'O2', 'يقارن عددين', 'APPLY'],
        ['MATH', 'G1', 'U1', 'الأعداد', 'U1-L2', 'الجمع', '1', null, null, null],
        ['MATH', 'G9', 'U1', 'الأعداد', 'U1-L3', 'خطأ', '1', null, null, null],
    ]);
    expect($report)->toMatchArray(['committed' => 3, 'invalid' => 1]);
    $list = $this->getJson("/api/v1/syllabi?subjectId={$s->subjects['MATH']}", $owner)->assertOk()->json();
    expect($list)->toHaveCount(1)->and($list[0]['units'])->toBeNull();
    $tree = $this->getJson("/api/v1/syllabi/{$list[0]['id']}", $owner)->assertOk()->json();
    $lessonNodes = $tree['units'][0]['lessons'];
    expect(array_column($lessonNodes, 'code'))->toBe(['U1-L1', 'U1-L2'])
        ->and($lessonNodes[0]['plannedPeriods'])->toBe(2)
        ->and(array_column($lessonNodes[0]['objectives'], 'code'))->toBe(['O1', 'O2']);

    $import([['MATH', 'G1', 'U1', 'الأعداد والعد', 'U1-L2', 'الجمع حتى ٢٠', '3', null, null, null]]);
    $again = $this->getJson("/api/v1/syllabi/{$list[0]['id']}", $owner)->assertOk()->json();
    $l2 = collect($again['units'][0]['lessons'])->firstWhere('code', 'U1-L2');
    expect($again['units'][0]['title']['ar'])->toBe('الأعداد والعد')
        ->and($l2['title']['ar'])->toBe('الجمع حتى ٢٠')->and($l2['plannedPeriods'])->toBe(3);
});
