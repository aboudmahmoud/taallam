<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| AT-3.1 (Kotlin TimetableConflictIT): scheduling a teacher, a room or a class twice in one slot returns 409
| `schedule-conflict` listing the clash; a valid full week for 6 classes publishes.
*/

uses(RefreshDatabase::class);

const TT_DAYS = [7, 1, 2, 3, 4]; // Sunday to Thursday (ISO numbers)
const TT_SUBJECTS = ['ARB', 'ENG', 'MATH', 'SCI', 'REL', 'ART'];
const TT_CLASSES = ['G1-A', 'G1-B', 'G1-C', 'G2-A', 'G2-B', 'G2-C'];

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/**
 * Six classes, six teachers, six rooms; teacher (class + day + period) mod 6 makes every slot conflict-free.
 *
 * @return array{s: School, tenantId: string, timetableId: string, slots: array<string, string>, teachers: list<string>, rooms: list<string>, spare: string}
 */
function ttWeek(string $code, int $phoneBase, CapturingOtpSender $otp): array
{
    $t = test();
    $tenant = Provisioning::provision($code, "+20100000{$phoneBase}");
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, "+20100000{$phoneBase}", $otp)];
    $today = CarbonImmutable::now('UTC')->startOfDay();
    $s = School::setup($owner, $today->subDays(30)->toDateString(), $today->addDays(300)->toDateString(), ['G1', 'G2'], TT_SUBJECTS);
    $slotsBody = [];
    foreach (TT_DAYS as $day) {
        foreach (range(1, 6) as $p) {
            $slotsBody[] = ['dayOfWeek' => $day, 'periodNo' => $p, 'startsAt' => sprintf('%02d:00', 7 + $p), 'endsAt' => sprintf('%02d:45', 7 + $p)];
        }
        $slotsBody[] = ['dayOfWeek' => $day, 'periodNo' => 0, 'startsAt' => '07:30', 'endsAt' => '07:50', 'isBreak' => true];
    }
    $template = $t->postJson('/api/v1/period-templates', ['branchId' => $s->branchId, 'name' => ['ar' => 'اليوم الدراسي'], 'slots' => $slotsBody], $owner)->assertCreated()->json();
    $slots = [];
    foreach ($template['slots'] as $slot) {
        $slots[$slot['dayOfWeek'].'-'.$slot['periodNo']] = $slot['id'];
    }
    $staff = fn (string $name, string $phone): string => (string) $t->postJson('/api/v1/staff', [
        'branchId' => $s->branchId, 'fullName' => ['ar' => $name], 'phone' => $phone, 'jobTitle' => 'معلم',
        'teachables' => array_map(static fn (string $c): array => ['subjectId' => $s->subjects[$c]], TT_SUBJECTS),
    ], $owner)->assertCreated()->json('id');
    $teachers = array_map(static fn (int $i): string => $staff("معلم {$i}", sprintf('+2010%d%04d', $phoneBase, $i + 1)), range(0, 5));
    $spare = $staff('معلم احتياط', sprintf('+2010%d%04d', $phoneBase, 9));
    $rooms = array_map(static fn (int $i): string => (string) $t->postJson('/api/v1/rooms', [
        'branchId' => $s->branchId, 'code' => "R{$i}", 'name' => ['ar' => "قاعة {$i}"], 'kind' => 'CLASSROOM', 'capacity' => 30,
    ], $owner)->assertCreated()->json('id'), range(0, 5));
    $timetable = $t->postJson('/api/v1/timetables', [
        'branchId' => $s->branchId, 'academicYearId' => $s->yearId, 'periodTemplateId' => $template['id'], 'effectiveFrom' => $today->subDays(30)->toDateString(),
    ], $owner)->assertCreated()->json();
    expect($timetable['status'])->toBe('DRAFT');

    return ['s' => $s, 'tenantId' => $tenant->id, 'timetableId' => $timetable['id'], 'slots' => $slots, 'teachers' => $teachers, 'rooms' => $rooms, 'spare' => $spare];
}

/**
 * @param  array{s: School, slots: array<string, string>, teachers: list<string>, rooms: list<string>}  $w
 * @return array<string, string|null>
 */
function ttEntry(array $w, int $day, int $period, int $classIndex): array
{
    return [
        'periodSlotId' => $w['slots']["{$day}-{$period}"], 'classSectionId' => $w['s']->classes[TT_CLASSES[$classIndex]],
        'subjectId' => $w['s']->subjects[TT_SUBJECTS[($classIndex + $period) % 6]], 'teacherId' => $w['teachers'][($classIndex + $day + $period) % 6], 'roomId' => $w['rooms'][$classIndex],
    ];
}

/**
 * @param  array{s: School, slots: array<string, string>, teachers: list<string>, rooms: list<string>}  $w
 * @return list<array<string, string|null>>
 */
function ttFullWeek(array $w): array
{
    $out = [];
    foreach (TT_DAYS as $day) {
        foreach (range(1, 6) as $p) {
            foreach (range(0, 5) as $c) {
                $out[] = ttEntry($w, $day, $p, $c);
            }
        }
    }

    return $out;
}

function ttAssertConflict(TestResponse $r, string $kind, string $resourceId): void
{
    $r->assertStatus(409)->assertJsonPath('code', 'schedule-conflict');
    expect($r->json('conflicts.0'))->toMatchArray(['kind' => $kind, 'severity' => 'ERROR', 'resourceId' => $resourceId]);
}

it('refuses double booking and publishes a full week', function (): void {
    $w = ttWeek('tt-alpha', 7001, $this->otp);
    $auth = $w['s']->auth;
    $tt = $w['timetableId'];
    $all = ttFullWeek($w);
    expect($all)->toHaveCount(180);

    // Dry run over the whole week: no hard conflicts.
    $dry = $this->postJson("/api/v1/timetables/{$tt}/conflicts", $all, $auth)->assertOk()->json();
    expect(array_filter($dry, static fn (array $c): bool => $c['severity'] === 'ERROR'))->toBe([]);
    foreach ($all as $e) {
        $this->postJson("/api/v1/timetables/{$tt}/entries", $e, $auth)->assertCreated();
    }

    $first = $all[0];
    $existing = collect($this->getJson("/api/v1/timetables/{$tt}/entries", $auth)->assertOk()->json())
        ->first(static fn (array $e): bool => $e['periodSlotId'] === $first['periodSlotId'] && $e['classSectionId'] === $first['classSectionId']);

    // Teacher twice in a slot (another class, another room).
    ttAssertConflict($this->postJson("/api/v1/timetables/{$tt}/entries", [...$first, 'classSectionId' => $w['s']->classes['G1-B'], 'roomId' => null], $auth), 'TEACHER', (string) $first['teacherId']);
    // Room twice in a slot.
    ttAssertConflict($this->postJson("/api/v1/timetables/{$tt}/entries", [...$first, 'teacherId' => $w['spare'], 'classSectionId' => $w['s']->classes['G1-B']], $auth), 'ROOM', (string) $first['roomId']);
    // Class twice in a slot.
    $classClash = $this->postJson("/api/v1/timetables/{$tt}/entries", [...$first, 'teacherId' => $w['spare'], 'roomId' => null], $auth);
    ttAssertConflict($classClash, 'CLASS', (string) $first['classSectionId']);
    expect($classClash->json('conflicts.0.existingEntryId'))->toBe($existing['id']);

    // Breaks take no lessons; slots of another template are refused.
    $this->postJson("/api/v1/timetables/{$tt}/entries", [...$first, 'periodSlotId' => $w['slots']['7-0'], 'teacherId' => $w['spare']], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'break-slot');
    $this->postJson("/api/v1/timetables/{$tt}/entries", [...$first, 'periodSlotId' => $w['s']->yearId, 'teacherId' => $w['spare']], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-slot');
    $this->postJson("/api/v1/timetables/{$tt}/entries", [...$first, 'electiveGroupId' => $w['s']->yearId, 'teacherId' => $w['spare']], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'target-required');

    // Soft warning: a room smaller than the class.
    $small = $this->postJson('/api/v1/rooms', ['branchId' => $w['s']->branchId, 'code' => 'LAB', 'name' => ['ar' => 'معمل'], 'kind' => 'LAB', 'capacity' => 1], $auth)->assertCreated()->json('id');
    foreach (['طالب 1', 'طالب 2'] as $name) {
        People::enroll($w['s'], People::createStudent($w['s'], $name), 'G1-A', CarbonImmutable::now('UTC')->subDays(30)->toDateString());
    }
    $warn = $this->postJson("/api/v1/timetables/{$tt}/conflicts", [[...$first, 'teacherId' => $w['spare'], 'roomId' => $small, 'classSectionId' => $w['s']->classes['G1-A']]], $auth)->assertOk()->json();
    $kinds = array_map(static fn (array $c): string => $c['kind'].'/'.$c['severity'], $warn);
    expect($kinds)->toContain('ROOM_CAPACITY/WARNING', 'CLASS/ERROR');

    // A teacher over the daily maximum is a warning only.
    config(['taallam.scheduling.teacher_max_daily' => 2]);
    $busy = $this->postJson("/api/v1/timetables/{$tt}/conflicts", [[...ttEntry($w, 1, 1, 0), 'teacherId' => $w['teachers'][(1 + 2) % 6], 'periodSlotId' => $w['slots']['1-1']]], $auth)->assertOk()->json();
    expect(array_column($busy, 'kind'))->toContain('TEACHER_MAX_DAILY');

    $published = $this->postJson("/api/v1/timetables/{$tt}/publish", [], $auth)->assertOk()->json();
    expect($published['status'])->toBe('PUBLISHED');
    $this->assertDatabaseHas('platform_outbox_event', ['event_type' => 'scheduling.timetable-published', 'aggregate_id' => $tt]);
    expect($this->postJson("/api/v1/timetables/{$tt}/publish", [], $auth)->assertOk()->json('status'))->toBe('PUBLISHED');

    // An empty timetable cannot be published.
    $templateId = $this->getJson('/api/v1/period-templates', $auth)->assertOk()->json('0.id');
    $empty = $this->postJson('/api/v1/timetables', [
        'branchId' => $w['s']->branchId, 'academicYearId' => $w['s']->yearId, 'periodTemplateId' => $templateId, 'effectiveFrom' => CarbonImmutable::now('UTC')->toDateString(),
    ], $auth)->assertCreated()->json('id');
    $this->postJson("/api/v1/timetables/{$empty}/publish", [], $auth)->assertStatus(422)->assertJsonPath('code', 'timetable-empty');
    expect(array_column($this->getJson("/api/v1/timetables?academicYearId={$w['s']->yearId}", $auth)->assertOk()->json(), 'id'))->toBe([$empty, $tt]);

    // Removing an entry frees its slot.
    $this->deleteJson("/api/v1/timetables/{$tt}/entries/{$existing['id']}", [], $auth)->assertNoContent();
    $this->postJson("/api/v1/timetables/{$tt}/entries", [...$first, 'teacherId' => $w['spare'], 'roomId' => null], $auth)->assertCreated();
});

it('validates period templates and timetable references', function (): void {
    $tenant = Provisioning::provision('tt-delta', '+201000007004');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'tt-delta', '+201000007004', $this->otp)];
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $slot = static fn (int $day, int $p, string $from, string $to): array => ['dayOfWeek' => $day, 'periodNo' => $p, 'startsAt' => $from, 'endsAt' => $to];
    $post = fn (array $slots) => $this->postJson('/api/v1/period-templates', ['branchId' => $s->branchId, 'name' => ['ar' => 'يوم'], 'slots' => $slots], $owner);
    $post([])->assertStatus(422)->assertJsonPath('code', 'slots-required');
    $post([$slot(8, 1, '08:00', '08:45')])->assertStatus(422)->assertJsonPath('code', 'invalid-day');
    $post([$slot(1, 1, '8:00', '08:45')])->assertStatus(422)->assertJsonPath('code', 'invalid-time');
    $post([$slot(1, 1, '09:00', '08:45')])->assertStatus(422)->assertJsonPath('code', 'invalid-period');
    $post([$slot(1, 1, '08:00', '08:45'), $slot(1, 1, '09:00', '09:45')])->assertStatus(422)->assertJsonPath('code', 'duplicate-period');
    $post([$slot(1, 1, '08:00', '08:45'), $slot(1, 2, '08:30', '09:15')])->assertStatus(422)->assertJsonPath('code', 'overlapping-periods');
    $template = $post([$slot(2, 2, '09:00', '09:45'), $slot(1, 1, '08:00', '08:45')])->assertCreated()->json();
    expect(array_column($template['slots'], 'dayOfWeek'))->toBe([1, 2])->and($template['slots'][0]['startsAt'])->toBe('08:00')->and($template['slots'][0]['isBreak'])->toBeFalse();

    $body = ['branchId' => $s->branchId, 'academicYearId' => $s->yearId, 'periodTemplateId' => $template['id']];
    $this->postJson('/api/v1/timetables', [...$body, 'effectiveFrom' => '1990-01-01'], $owner)->assertStatus(422)->assertJsonPath('code', 'outside-year');
    $this->postJson('/api/v1/timetables', [...$body, 'termId' => $s->yearId, 'effectiveFrom' => '1990-01-01'], $owner)->assertNotFound();
});
