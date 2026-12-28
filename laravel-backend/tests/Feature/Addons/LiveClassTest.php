<?php

declare(strict_types=1);

/* Port of LiveClassIT (AT-12.x): the teacher opens a meeting for a real lesson; the class sees the join link and never the host link. */

use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Addons\FakeMeetings;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('opens a live class for a lesson and for a tutoring session', function (): void {
    $meetings = FakeMeetings::install();
    $a = AddonSchool::make('ad-live', 1209, CapturingOtpSender::install(), 'liveclass', 'tutoring');
    [$teacher, $teacherToken] = $a->staffWith('+201012090009', 'أ. سلوى', 'teacher', 'ASSIGNMENTS');
    [, $stranger] = $a->staffWith('+201012090008', 'أ. عمر', 'teacher', 'ASSIGNMENTS');
    $math = $a->s->subjects['MATH'];
    $klass = $a->s->classes['G1-A'];
    $this->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $a->s->yearId, 'teacherId' => $teacher, 'subjectId' => $math, 'classSectionId' => $klass, 'validFrom' => $a->today->subDays(30)->toDateString(),
    ], $a->owner)->assertCreated();
    $template = $this->postJson('/api/v1/period-templates', [
        'branchId' => $a->s->branchId, 'name' => AddonSchool::name('اليوم'), 'slots' => [['dayOfWeek' => 7, 'periodNo' => 1, 'startsAt' => '08:00', 'endsAt' => '08:45']],
    ], $a->owner)->assertCreated()->json();
    $timetable = $this->postJson('/api/v1/timetables', [
        'branchId' => $a->s->branchId, 'academicYearId' => $a->s->yearId, 'periodTemplateId' => $template['id'], 'effectiveFrom' => $a->today->subDays(30)->toDateString(),
    ], $a->owner)->assertCreated()->json('id');
    $this->postJson("/api/v1/timetables/{$timetable}/entries", [
        'periodSlotId' => $template['slots'][0]['id'], 'classSectionId' => $klass, 'subjectId' => $math, 'teacherId' => $teacher,
    ], $a->owner)->assertCreated();
    $this->postJson("/api/v1/timetables/{$timetable}/publish", [], $a->owner)->assertOk();
    $entry = $this->getJson("/api/v1/timetables/{$timetable}/entries", $a->owner)->assertOk()->json('0.id');

    $sunday = CarbonImmutable::parse($a->today->next(CarbonImmutable::SUNDAY)->toDateString().' 08:00', 'Africa/Cairo')->utc();
    $create = fn (array $token, ?CarbonImmutable $at = null, string $provider = 'ZOOM', ?array $extra = null) => $this->postJson('/api/v1/addons/live-classes', [
        'provider' => $provider, 'startsAt' => Instant::toJson($at ?? $sunday), 'durationMinutes' => 45, ...($extra ?? ['timetableEntryId' => $entry]),
    ], $token);
    $create($teacherToken, provider: 'TEAMS')->assertStatus(422)->assertJsonPath('code', 'provider-not-configured');
    $create($teacherToken, $sunday->addDay())->assertStatus(422)->assertJsonPath('code', 'no-lesson-that-day');
    $create($stranger)->assertNotFound();
    $create($a->parent)->assertForbidden();
    $live = $create($teacherToken)->assertCreated()->json();
    expect($live['hostUrl'])->toStartWith('https://zoom.test/s/');
    $create($teacherToken)->assertStatus(409)->assertJsonPath('code', 'live-class-exists');
    expect($meetings->created)->toHaveCount(1)->and($meetings->created[0]->title)->toContain('G1 A');

    $seen = $this->getJson('/api/v1/addons/live-classes', $a->parent)->assertOk()->json('items');
    expect($seen)->toHaveCount(1)->and($seen[0]['joinUrl'])->toStartWith('https://zoom.test/j/')->and($seen[0])->not->toHaveKey('hostUrl');
    expect($this->getJson('/api/v1/addons/live-classes', $stranger)->assertOk()->json('items'))->toBe([]);
    expect(json_encode(AddonSchool::inbox($a->parent), JSON_UNESCAPED_UNICODE))->toContain('حصة مباشرة');

    $offering = $this->postJson('/api/v1/tutoring/offerings', [
        'branchId' => $a->s->branchId, 'subjectId' => $math, 'teacherId' => $teacher, 'title' => AddonSchool::name('مراجعة'), 'pricing' => 'PER_SESSION',
        'price' => ['amountMinor' => 10_000, 'currency' => 'EGP'], 'capacity' => 5,
    ], $a->owner)->assertCreated()->json('id');
    $start = CarbonImmutable::now('UTC')->addDay()->startOfSecond();
    $session = $this->postJson("/api/v1/tutoring/offerings/{$offering}/sessions", [['startsAt' => Instant::toJson($start), 'endsAt' => Instant::toJson($start->addHour())]], $a->owner)
        ->assertCreated()->json('0.id');
    $online = $create($a->owner, $start, extra: ['tutoringSessionId' => $session])->assertCreated();
    expect($online->json('title.ar'))->toBe('مراجعة');
    expect($this->getJson('/api/v1/addons/live-classes', $a->parent)->assertOk()->json('items'))->toHaveCount(1);

    $this->deleteJson("/api/v1/addons/live-classes/{$live['id']}", [], $teacherToken)->assertNoContent();
    expect($meetings->cancelled)->toHaveCount(1);
    expect($this->getJson('/api/v1/addons/live-classes', $a->parent)->assertOk()->json('items'))->toBe([]);
});
