<?php

declare(strict_types=1);

use App\Modules\Communication\Moderation\ChatSweeps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Communication\ChatSchool;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| Announcements (R25, Kotlin AnnouncementsPrivacyIT's announcement part): the office tells the people it chooses
| something, now or later, and nobody else hears of it.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/**
 * @param  array<string, string>  $auth
 * @return list<string>
 */
function announcementInbox(array $auth): array
{
    $items = test()->getJson('/api/v1/notifications?limit=100', $auth)->assertOk()->json('items');

    return array_values(array_column(array_filter($items, static fn (array $n): bool => $n['eventKey'] === 'announcement.sent'), 'title'));
}

/**
 * @param  array<string, string>  $auth
 * @param  array<string, mixed>  $audience
 * @param  array<string, mixed>  $more
 */
function announce(array $auth, string $title, array $audience, array $more = []): TestResponse
{
    return test()->postJson('/api/v1/announcements', ['title' => ['ar' => $title], 'body' => ['ar' => 'التفاصيل داخل المدرسة'], 'audience' => $audience, ...$more],
        [...$auth, 'Idempotency-Key' => (string) Str::uuid()]);
}

it('reaches the people chosen and nobody else', function (): void {
    $c = ChatSchool::setup('annc', 87, $this->otp);
    $send = fn (string $title, array $audience): array => $this->getJson('/api/v1/jobs/'.announce($c['owner'], $title, $audience)->assertStatus(202)->json('id'), $c['owner'])
        ->assertOk()->assertJsonPath('status', 'SUCCEEDED')->json('result');

    expect($send('للأهالي', ['roles' => ['parent']])['recipients'])->toBe(1);
    expect(announcementInbox($c['parent']))->toBe(['للأهالي'])->and(announcementInbox($c['students'][0]))->toBe([])->and(announcementInbox($c['teacher']))->toBe([]);

    // A class: its students and their parents; its teachers only when they are asked for.
    $send('للفصل', ['classIds' => [$c['s']->classes['G1-A']]]);
    expect(announcementInbox($c['students'][1]))->toBe(['للفصل'])->and(announcementInbox($c['parent']))->toContain('للفصل')->and(announcementInbox($c['teacher']))->toBe([]);
    $send('لمعلمي الفصل', ['classIds' => [$c['s']->classes['G1-A']], 'roles' => ['teacher']]);
    expect(announcementInbox($c['teacher']))->toBe(['لمعلمي الفصل'])->and(announcementInbox($c['students'][1]))->not->toContain('لمعلمي الفصل');

    announce($c['owner'], 'فارغ', ['classIds' => [$c['s']->classes['G1-B']]])->assertStatus(422)->assertJsonPath('code', 'no-recipients');
    announce($c['owner'], 'بريد', ['roles' => ['parent']], ['channels' => ['EMAIL']])->assertStatus(422)->assertJsonPath('code', 'channel-not-available');
    announce($c['owner'], 'دور', ['roles' => ['janitor']])->assertStatus(422)->assertJsonPath('code', 'invalid-role');
    foreach ([$c['teacher'], $c['parent'], $c['students'][0]] as $auth) {
        announce($auth, 'لا', ['roles' => ['parent']])->assertStatus(403);
    }
    expect(array_column(array_column($this->getJson('/api/v1/announcements', $c['owner'])->assertOk()->json(), 'title'), 'ar'))->toBe(['لمعلمي الفصل', 'للفصل', 'للأهالي']);

    // Another institution's class does not exist here, and nothing leaks there.
    $other = ChatSchool::setup('annd', 88, $this->otp);
    announce($c['owner'], 'غريب', ['classIds' => [$other['s']->classes['G1-A']]])->assertNotFound();
    expect(announcementInbox($other['parent']))->toBe([])->and($this->getJson('/api/v1/announcements', $other['owner'])->assertOk()->json())->toBe([]);

    // A branch manager reaches only their own branch, whatever they ask for.
    $second = (string) $this->postJson('/api/v1/branches', ['code' => 'B2', 'name' => ['ar' => 'الفرع الثاني']], $c['owner'])->assertCreated()->json('id');
    $manager = AttendanceClass::staff($c['s'], 'مدير الفرع', '+201087000066');
    ChatSchool::grant($c['owner'], (string) $this->getJson("/api/v1/staff/{$manager}", $c['owner'])->assertOk()->json('userId'), 'branch-manager', 'BRANCH', $second);
    $managerAuth = ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], 'annc', '+201087000066', $this->otp)];
    announce($managerAuth, 'ليس فرعك', ['classIds' => [$c['s']->classes['G1-A']]])->assertNotFound();
    announce($managerAuth, 'الكل', ['roles' => ['parent']])->assertStatus(422)->assertJsonPath('code', 'no-recipients');
    expect($this->getJson('/api/v1/announcements', $managerAuth)->assertOk()->json())->toBe([]);
});

it('waits for the time of a scheduled announcement and sends it once', function (): void {
    $c = ChatSchool::setup('annt', 89, $this->otp);
    announce($c['owner'], 'فات', ['roles' => ['parent']], ['scheduledAt' => CarbonImmutable::now('UTC')->subMinute()->toIso8601ZuluString()])
        ->assertStatus(422)->assertJsonPath('code', 'invalid-schedule');
    $job = announce($c['owner'], 'غدًا', ['roles' => ['parent']], ['scheduledAt' => CarbonImmutable::now('UTC')->addHour()->toIso8601ZuluString()])->assertStatus(202)->json('id');
    $this->getJson("/api/v1/jobs/{$job}", $c['owner'])->assertOk()->assertJsonPath('status', 'SUCCEEDED')->assertJsonPath('result.recipients', null);
    resolve(ChatSweeps::class)->announcements();
    expect(announcementInbox($c['parent']))->toBe([]);

    GradingClass::asSystem($c['tenantId'], static fn (): int => DB::table('communication_announcement')->update(['scheduled_at' => now('UTC')->subSecond()]));
    expect(resolve(ChatSweeps::class)->announcements())->toBe(1)->and(resolve(ChatSweeps::class)->announcements())->toBe(0);
    expect(announcementInbox($c['parent']))->toBe(['غدًا']);
    $sent = $this->getJson('/api/v1/announcements', $c['owner'])->assertOk()->json('0');
    expect($sent['recipients'])->toBe(1)->and($sent['sentAt'])->not->toBeNull()->and($sent['createdByName'])->not->toBeNull();
});
