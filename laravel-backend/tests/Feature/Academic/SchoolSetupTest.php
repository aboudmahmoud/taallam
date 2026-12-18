<?php

declare(strict_types=1);

use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array<string, string> */
function setupOwner(string $code, string $phone): array
{
    $tenant = Provisioning::provision($code, $phone);

    return ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $phone, test()->otp)];
}

it('configures the school from the fixture', function (): void {
    $owner = setupOwner('setup-alpha', '+201000002001');
    $s = School::setup($owner);

    $tree = $this->getJson("/api/v1/structure/nodes?branchId={$s->branchId}", $owner)->assertOk()->json();
    expect(array_column($tree, 'code'))->toBe(['KG', 'PRI', 'PREP', 'SEC'])
        ->and(array_merge(...array_map(fn (array $st): array => array_column($st['children'], 'code'), $tree)))
        ->toBe(['KG1', 'KG2', 'G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8', 'G9', 'G10', 'G11', 'G12'])
        ->and(array_keys($tree[0]))->toBe(['id', 'branchId', 'parentId', 'typeId', 'code', 'name', 'sortOrder', 'children', 'version']);

    $classes = $this->getJson("/api/v1/classes?academicYearId={$s->yearId}", $owner)->assertOk()->json();
    expect($classes)->toHaveCount(14 * 3)
        ->and(collect($classes)->every(fn (array $c): bool => $c['capacity'] === 30 && $c['enrolledCount'] === 0))->toBeTrue()
        ->and(array_keys($classes[0]))->toBe(['id', 'gradeNodeId', 'academicYearId', 'code', 'name', 'capacity', 'homeroomTeacherId', 'roomId', 'enrolledCount', 'version']);

    expect($this->getJson('/api/v1/subjects', $owner)->assertOk()->json())->toHaveCount(15)
        ->and($this->getJson("/api/v1/academic-years/{$s->yearId}/terms", $owner)->assertOk()->json())->toHaveCount(2);
    // September 2026 → June 2027: ten calendar months, one split across the term boundary.
    $periods = $this->getJson("/api/v1/academic-years/{$s->yearId}/grading-periods", $owner)->assertOk()->json();
    expect($periods)->toHaveCount(11)->and(array_unique(array_column($periods, 'kind')))->toBe(['MONTH']);

    expect($this->getJson("/api/v1/structure/nodes/{$s->grades['G1']}/subjects", $owner)->assertOk()->json())->toHaveCount(6)
        ->and(array_column($this->getJson('/api/v1/academic-years', $owner)->assertOk()->json(), 'status'))->toBe(['ACTIVE']);
});

it('enforces the structure rules', function (): void {
    $owner = setupOwner('setup-beta', '+201000002002');
    $s = School::setup($owner, gradeCodes: ['G1', 'G2'], subjectCodes: ['MATH']);

    // Duplicate codes are rejected with 409.
    $type = collect($this->getJson('/api/v1/structure/node-types', $owner)->assertOk()->json())->firstWhere('key', 'GRADE')['id'];
    $this->postJson('/api/v1/structure/nodes', ['branchId' => $s->branchId, 'typeId' => $type, 'code' => 'G1', 'name' => ['ar' => 'مكرر']], $owner)->assertStatus(409);
    $this->postJson('/api/v1/subjects', ['code' => 'math', 'name' => ['ar' => 'رياضيات'], 'category' => 'CORE'], $owner)->assertStatus(409);
    $this->postJson('/api/v1/classes', ['gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId, 'code' => 'G1-A', 'name' => ['ar' => 'x']], $owner)->assertStatus(409);

    // A grade with classes cannot be deleted; a stage with children cannot either.
    $this->deleteJson("/api/v1/structure/nodes/{$s->grades['G1']}", [], $owner)->assertStatus(409)->assertJsonPath('code', 'node-has-classes');
    $tree = $this->getJson('/api/v1/structure/nodes', $owner)->json();
    $this->deleteJson("/api/v1/structure/nodes/{$tree[0]['id']}", [], $owner)->assertStatus(409)->assertJsonPath('code', 'node-has-children');

    // Stale If-Match is rejected with 412.
    $class = $this->getJson("/api/v1/classes/{$s->classes['G1-A']}", $owner)->assertOk();
    $body = ['gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId, 'code' => 'G1-A', 'name' => ['ar' => 'الأول أ'], 'capacity' => 25];
    $this->putJson("/api/v1/classes/{$s->classes['G1-A']}", $body, $owner + ['If-Match' => '"'.$class->json('version').'"'])->assertOk()->assertJsonPath('capacity', 25);
    $this->putJson("/api/v1/classes/{$s->classes['G1-A']}", $body, $owner + ['If-Match' => '"'.$class->json('version').'"'])->assertStatus(412);

    // Overlapping terms are rejected.
    $this->putJson("/api/v1/academic-years/{$s->yearId}/terms", [
        ['name' => ['ar' => 'أ'], 'ordinal' => 1, 'startsOn' => '2026-09-01', 'endsOn' => '2027-01-31'],
        ['name' => ['ar' => 'ب'], 'ordinal' => 2, 'startsOn' => '2027-01-15', 'endsOn' => '2027-06-30'],
    ], $owner)->assertStatus(422)->assertJsonPath('code', 'term-overlap');
});

it('refuses cycles, wrong depths and nodes in use', function (): void {
    $owner = setupOwner('setup-tree', '+201000002005');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $types = collect($this->getJson('/api/v1/structure/node-types', $owner)->json())->pluck('id', 'key');
    $root = $this->postJson('/api/v1/structure/nodes', ['branchId' => $s->branchId, 'typeId' => $types['STAGE'], 'code' => 'X', 'name' => ['ar' => 'س']], $owner)
        ->assertCreated()->assertJsonPath('sortOrder', 2)->json();
    $child = $this->postJson('/api/v1/structure/nodes', ['branchId' => $s->branchId, 'parentId' => $root['id'], 'typeId' => $types['GRADE'], 'code' => 'X1', 'name' => ['ar' => 'س1']], $owner)
        ->assertCreated()->json();
    $this->postJson('/api/v1/structure/nodes', ['branchId' => $s->branchId, 'parentId' => $child['id'], 'typeId' => $types['STAGE'], 'code' => 'X2', 'name' => ['ar' => 'س2']], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-depth');

    // Three levels: a stage cannot sit under a track; a node cannot sit under itself.
    $this->putJson('/api/v1/structure/node-types', [
        ['key' => 'stage', 'label' => ['ar' => 'مرحلة'], 'depth' => 0], ['key' => 'GRADE', 'label' => ['ar' => 'صف'], 'depth' => 1], ['key' => 'TRACK', 'label' => ['ar' => 'مسار'], 'depth' => 2],
    ], $owner)->assertOk();
    $types = collect($this->getJson('/api/v1/structure/node-types', $owner)->json())->pluck('id', 'key');
    $track = $this->postJson('/api/v1/structure/nodes', ['branchId' => $s->branchId, 'parentId' => $child['id'], 'typeId' => $types['TRACK'], 'code' => 'X3', 'name' => ['ar' => 'م']], $owner)
        ->assertCreated()->json();
    $this->putJson("/api/v1/structure/nodes/{$root['id']}", ['branchId' => $s->branchId, 'parentId' => $track['id'], 'typeId' => $types['STAGE'], 'code' => 'X', 'name' => ['ar' => 'س']], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-depth');
    $this->putJson("/api/v1/structure/nodes/{$child['id']}", ['branchId' => $s->branchId, 'parentId' => $child['id'], 'typeId' => $types['TRACK'], 'code' => 'X1', 'name' => ['ar' => 'س1']], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'cycle');

    // A type in use cannot go; an unused node can.
    $this->putJson('/api/v1/structure/node-types', [['key' => 'STAGE', 'label' => ['ar' => 'مرحلة'], 'depth' => 0]], $owner)
        ->assertStatus(409)->assertJsonPath('code', 'type-in-use');
    $this->putJson('/api/v1/structure/node-types', [['key' => 'bad key', 'label' => ['ar' => 'x'], 'depth' => 0]], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-key');
    $this->deleteJson("/api/v1/structure/nodes/{$track['id']}", [], $owner)->assertNoContent();
    $this->deleteJson("/api/v1/structure/nodes/{$track['id']}", [], $owner)->assertNotFound();

    $this->putJson("/api/v1/structure/nodes/{$s->grades['G1']}/subjects", [['subjectId' => $s->subjects['MATH']], ['subjectId' => $s->subjects['MATH']]], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'duplicate-subject');
    $this->putJson("/api/v1/structure/nodes/{$s->grades['G1']}/subjects", [], $owner)->assertOk()->assertExactJson([]);
    $this->putJson("/api/v1/structure/nodes/{$s->grades['G1']}/subjects", [['subjectId' => $s->subjects['MATH'], 'weeklyPeriods' => 5, 'graded' => false]], $owner)
        ->assertOk()->assertExactJson([['subjectId' => $s->subjects['MATH'], 'weeklyPeriods' => 5, 'graded' => false]]);
});

it('keeps one active year per branch', function (): void {
    $owner = setupOwner('setup-gamma', '+201000002003');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $next = $this->postJson('/api/v1/academic-years', ['branchId' => $s->branchId, 'name' => ['ar' => '2027/2028'], 'startsOn' => '2027-09-01', 'endsOn' => '2028-06-30'], $owner)
        ->assertCreated()->json('id');
    $this->postJson('/api/v1/academic-years', ['branchId' => $s->branchId, 'name' => ['ar' => 'x'], 'startsOn' => '2027-05-01', 'endsOn' => '2027-12-30'], $owner)->assertStatus(409);
    $this->postJson("/api/v1/academic-years/{$next}/activate", [], $owner)->assertOk();
    $statuses = collect($this->getJson('/api/v1/academic-years', $owner)->json())->pluck('status', 'id');
    expect($statuses[$next])->toBe('ACTIVE')->and($statuses[$s->yearId])->toBe('CLOSED');

    // Classes of a closed year do not change.
    $this->postJson('/api/v1/classes', ['gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId, 'code' => 'G1-Z', 'name' => ['ar' => 'z']], $owner)
        ->assertStatus(409)->assertJsonPath('code', 'year-closed');
});

it('manages rooms, subjects and calendar events', function (): void {
    $owner = setupOwner('setup-rooms', '+201000002006');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);

    $room = $this->postJson('/api/v1/rooms', ['branchId' => $s->branchId, 'code' => 'LAB1', 'name' => ['ar' => 'معمل'], 'kind' => 'LAB', 'capacity' => 20], $owner)
        ->assertCreated()->json();
    expect($room)->toBe(['id' => $room['id'], 'branchId' => $s->branchId, 'code' => 'LAB1', 'name' => ['ar' => 'معمل', 'en' => null], 'kind' => 'LAB', 'capacity' => 20]);
    $this->postJson('/api/v1/rooms', ['branchId' => $s->branchId, 'code' => 'LAB1', 'name' => ['ar' => 'x'], 'kind' => 'LAB'], $owner)->assertStatus(409);
    $this->postJson('/api/v1/rooms', ['branchId' => $s->branchId, 'code' => 'L2', 'name' => ['ar' => 'x'], 'kind' => 'POOL'], $owner)->assertStatus(400);
    expect(array_column($this->getJson("/api/v1/rooms?branchId={$s->branchId}", $owner)->json(), 'code'))->toBe(['LAB1']);
    $this->putJson("/api/v1/classes/{$s->classes['G1-A']}", ['gradeNodeId' => $s->grades['G1'], 'academicYearId' => $s->yearId, 'code' => 'G1-A', 'name' => ['ar' => 'أ'], 'roomId' => $room['id']], $owner)
        ->assertOk()->assertJsonPath('roomId', $room['id']);

    $subject = $this->postJson('/api/v1/subjects', ['code' => ' phy-1 ', 'name' => ['ar' => 'فيزياء', 'en' => 'Physics'], 'category' => 'ELECTIVE', 'creditHours' => 3, 'color' => '#AABBCC', 'language' => 'en'], $owner)
        ->assertCreated()->json();
    expect($subject['code'])->toBe('PHY-1')->and($subject['creditHours'])->toBe(3)
        ->and(array_keys($subject))->toBe(['id', 'code', 'name', 'category', 'creditHours', 'color', 'language']);
    $this->postJson('/api/v1/subjects', ['code' => 'X', 'name' => ['ar' => 'x'], 'category' => 'CORE', 'color' => 'red'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-color');
    $this->postJson('/api/v1/subjects', ['code' => 'X', 'name' => ['ar' => 'x'], 'category' => 'CORE', 'language' => 'tr'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-language');

    $event = $this->postJson('/api/v1/calendar/events', [
        'academicYearId' => $s->yearId, 'kind' => 'HOLIDAY', 'title' => ['ar' => 'عطلة'], 'startsOn' => '2026-10-06', 'endsOn' => '2026-10-07', 'branchIds' => [$s->branchId], 'audience' => ['STUDENTS'],
    ], $owner)->assertCreated()->json();
    expect(array_keys($event))->toBe(['id', 'academicYearId', 'kind', 'title', 'startsOn', 'endsOn', 'branchIds', 'audience']);
    $this->postJson('/api/v1/calendar/events', ['kind' => 'EVENT', 'title' => ['ar' => 'x'], 'startsOn' => '2026-10-06', 'endsOn' => '2026-10-06', 'audience' => ['ALIENS']], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-audience');
    expect(array_column($this->getJson('/api/v1/calendar/events?from=2026-10-01&to=2026-10-31', $owner)->assertOk()->json(), 'id'))->toBe([$event['id']])
        ->and($this->getJson('/api/v1/calendar/events?from=2026-11-01&to=2026-11-30', $owner)->json())->toBe([]);
    $this->getJson('/api/v1/calendar/events?from=2026-11-01&to=2026-10-30', $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-range');
});

it('does not let teachers change the structure', function (): void {
    $tenant = Provisioning::provision('setup-delta', '+201000002004');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'setup-delta', '+201000002004', $this->otp)];
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $staffId = $this->postJson('/api/v1/staff', ['branchId' => $s->branchId, 'fullName' => ['ar' => 'معلم'], 'phone' => '+201000002104', 'jobTitle' => 'معلم'], $owner)
        ->assertCreated()->json('id');
    $userId = $this->getJson("/api/v1/staff/{$staffId}", $owner)->assertOk()->json('userId');
    $role = collect($this->getJson('/api/v1/roles', $owner)->assertOk()->json())->firstWhere('key', 'teacher');
    $this->postJson("/api/v1/users/{$userId}/role-assignments", ['roleId' => $role['id'], 'scopeType' => 'ASSIGNMENTS', 'scopeId' => $staffId], $owner)->assertCreated();
    $teacher = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'setup-delta', '+201000002104', $this->otp)];
    $this->getJson('/api/v1/subjects', $teacher)->assertOk();
    $this->postJson('/api/v1/subjects', ['code' => 'X1', 'name' => ['ar' => 'س'], 'category' => 'CORE'], $teacher)->assertForbidden();
});
