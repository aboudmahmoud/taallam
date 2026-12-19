<?php

declare(strict_types=1);

use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationPriority;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\Api\PushGateway;
use App\Modules\Notification\Api\PushMessage;
use App\Modules\Notification\Api\SendResult;
use App\Modules\Notification\Api\SmsGateway;
use App\Modules\Notification\Delivery\DeliveryDispatcher;
use App\Modules\Notification\NotificationApi;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use Tests\Support\Identity\Accounts;
use Tests\Support\RefreshDatabase;

/*
| Notification service (M25, Kotlin NotificationService/DeliveryDispatcher): inbox with dedup and cursors, read marks,
| preferences with quiet hours, devices, template overrides, push and SMS fan-out with retries.
*/

uses(RefreshDatabase::class);

final class CapturingPush implements PushGateway
{
    /** @var list<PushMessage> */
    public array $sent = [];

    public ?SendResult $next = null;

    public function send(PushMessage $message): SendResult
    {
        $this->sent[] = $message;

        return $this->next ?? SendResult::sent('fake', 'm-'.count($this->sent));
    }
}

final class CapturingSms implements SmsGateway
{
    /** @var list<array{0: string, 1: string}> */
    public array $sent = [];

    public function send(string $phoneE164, string $text): SendResult
    {
        $this->sent[] = [$phoneE164, $text];

        return SendResult::sent('fake');
    }
}

beforeEach(function (): void {
    $this->push = new CapturingPush;
    $this->sms = new CapturingSms;
    app()->instance(PushGateway::class, $this->push);
    app()->instance(SmsGateway::class, $this->sms);
    $this->a = Accounts::signedIn(['*']);
    $this->auth = ['Authorization' => 'Bearer '.$this->a['token']];
});

/** @param array<string, string> $variables */
function notifyUser(string $tenantId, string $userId, string $dedup, string $event = 'scheduling.substitution-assigned', NotificationCategory $category = NotificationCategory::Schedule, array $variables = [], NotificationPriority $priority = NotificationPriority::Normal): int
{
    return Accounts::in($tenantId, static fn (): int => resolve(NotificationApi::class)->notify(new NotificationRequest(
        [$userId], $event, $category, $variables + ['subject' => 'رياضيات', 'class' => '1/أ', 'date' => '2026-12-20', 'periodNo' => '2', 'time' => '08:00–08:45'],
        $dedup, 'taallam://calendar?date=2026-12-20', $priority,
    )));
}

it('keeps an inbox with dedup, read marks and cursors', function (): void {
    $tenant = $this->a['tenant']->id;
    $user = $this->a['user']->id;
    expect(notifyUser($tenant, $user, 'k1'))->toBe(1)
        ->and(notifyUser($tenant, $user, 'k1'))->toBe(0)
        ->and(notifyUser($tenant, $user, 'k2'))->toBe(1)
        ->and(notifyUser($tenant, $user, 'k3'))->toBe(1);

    $page = $this->getJson('/api/v1/notifications?limit=2', $this->auth)->assertOk()->json();
    expect($page['items'])->toHaveCount(2)->and($page['unreadCount'])->toBe(3)->and($page['nextCursor'])->toBeString()
        ->and($page['items'][0])->toMatchArray(['eventKey' => 'scheduling.substitution-assigned', 'category' => 'SCHEDULE', 'title' => 'حصة احتياط', 'priority' => 'NORMAL', 'readAt' => null])
        ->and($page['items'][0]['body'])->toContain('رياضيات')->toContain('08:00–08:45');
    $rest = $this->getJson('/api/v1/notifications?limit=2&cursor='.$page['nextCursor'], $this->auth)->assertOk()->json();
    expect($rest['items'])->toHaveCount(1)->and($rest['nextCursor'])->toBeNull();
    $ids = array_column([...$page['items'], ...$rest['items']], 'id');
    expect(array_unique($ids))->toHaveCount(3);
    $this->getJson('/api/v1/notifications?cursor=garbage', $this->auth)->assertStatus(422)->assertJsonPath('code', 'invalid-cursor');

    $this->postJson('/api/v1/notifications/read', ['ids' => [$ids[0]]], $this->auth)->assertNoContent();
    $unread = $this->getJson('/api/v1/notifications?unreadOnly=true', $this->auth)->assertOk()->json();
    expect($unread['unreadCount'])->toBe(2)->and(array_column($unread['items'], 'id'))->not->toContain($ids[0]);
    $this->postJson('/api/v1/notifications/read', ['all' => true], $this->auth)->assertNoContent();
    expect($this->getJson('/api/v1/notifications', $this->auth)->assertOk()->json('unreadCount'))->toBe(0);

    // Another user of the tenant sees none of them.
    $other = Accounts::user($tenant);
    $role = Accounts::role($tenant, 'clerk', ['students:student:view']);
    $assignment = Accounts::assign($tenant, $other->id, $role->id);
    $otherAuth = ['Authorization' => 'Bearer '.Accounts::signIn($tenant, $other->id, $assignment->id)['token']];
    expect($this->getJson('/api/v1/notifications', $otherAuth)->assertOk()->json())->toBe(['items' => [], 'nextCursor' => null, 'unreadCount' => 0]);
    $this->getJson('/api/v1/notification-templates', $otherAuth)->assertForbidden();
});

it('pushes to devices, waits for quiet hours and texts parents without the app', function (): void {
    $tenant = $this->a['tenant']->id;
    $user = $this->a['user']->id;
    $this->postJson('/api/v1/devices', ['deviceId' => 'phone-1', 'platform' => 'NOKIA', 'pushToken' => 'tok'], $this->auth)->assertStatus(422)->assertJsonPath('code', 'invalid-platform');
    $this->postJson('/api/v1/devices', ['deviceId' => ' ', 'platform' => 'ANDROID', 'pushToken' => 'tok'], $this->auth)->assertStatus(422)->assertJsonPath('code', 'invalid-device');
    $this->postJson('/api/v1/devices', ['deviceId' => 'phone-1', 'platform' => 'ANDROID', 'pushToken' => 'token-aaaaaa', 'appVersion' => '1.0'], $this->auth)->assertNoContent();
    $this->postJson('/api/v1/devices', ['deviceId' => 'phone-1', 'platform' => 'ANDROID', 'pushToken' => 'token-bbbbbb'], $this->auth)->assertNoContent();

    notifyUser($tenant, $user, 'p1');
    expect($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0]->token)->toBe('token-bbbbbb')
        ->and($this->push->sent[0]->title)->toBe('حصة احتياط')
        ->and($this->push->sent[0]->data)->toMatchArray(['eventKey' => 'scheduling.substitution-assigned', 'deepLink' => 'taallam://calendar?date=2026-12-20']);
    expect(Accounts::in($tenant, static fn () => TenantDB::table('notification_delivery')->pluck('status')->all()))->toBe(['SENT']);

    // Quiet hours around now (school time zone): the push waits; a critical message does not.
    $now = CarbonImmutable::now('Africa/Cairo');
    $this->putJson('/api/v1/notifications/preferences', ['quietHours' => ['from' => '21:00']], $this->auth)->assertStatus(422)->assertJsonPath('code', 'invalid-quiet-hours');
    $this->putJson('/api/v1/notifications/preferences', ['categories' => ['WEATHER' => ['PUSH']]], $this->auth)->assertStatus(422)->assertJsonPath('code', 'invalid-category');
    $prefs = $this->putJson('/api/v1/notifications/preferences', [
        'quietHours' => ['from' => $now->subHour()->format('H:i'), 'to' => $now->addHours(2)->format('H:i')], 'categories' => ['GRADES' => ['IN_APP']],
    ], $this->auth)->assertOk()->json();
    expect($prefs['quietHours']['from'])->toBe($now->subHour()->format('H:i'))->and($prefs['categories'])->toBe(['GRADES' => ['IN_APP']]);
    expect($this->getJson('/api/v1/notifications/preferences', $this->auth)->assertOk()->json())->toBe($prefs);
    notifyUser($tenant, $user, 'p2');
    expect($this->push->sent)->toHaveCount(1);
    $queued = Accounts::in($tenant, static fn () => TenantDB::table('notification_delivery')->where('status', 'QUEUED')->first());
    expect($queued)->not->toBeNull()->and(CarbonImmutable::parse((string) $queued->not_before, 'UTC')->isFuture())->toBeTrue();
    notifyUser($tenant, $user, 'p3', priority: NotificationPriority::Critical);
    expect($this->push->sent)->toHaveCount(2);
    // Grades go to the inbox only.
    notifyUser($tenant, $user, 'p4', 'announcement.sent', NotificationCategory::Grades, ['title' => 'درجات', 'body' => 'نُشرت الدرجات']);
    expect($this->push->sent)->toHaveCount(2);

    // A guardian without a device gets the attendance SMS in their language.
    $parent = Accounts::user($tenant, ['phone_e164' => '+201009998887', 'locale' => 'en']);
    notifyUser($tenant, $parent->id, 'a1', 'attendance.student-absent', NotificationCategory::Attendance, ['student.name' => 'Laila']);
    expect($this->sms->sent)->toBe([['+201009998887', "Ta'allam: Laila was marked absent on 2026-12-20."]]);
});

it('retries failed pushes and drops dead devices', function (): void {
    $tenant = $this->a['tenant']->id;
    $user = $this->a['user']->id;
    $this->postJson('/api/v1/devices', ['deviceId' => 'phone-1', 'platform' => 'IOS', 'pushToken' => 'token-cccccc'], $this->auth)->assertNoContent();
    $this->push->next = SendResult::failed('fcm 503');
    notifyUser($tenant, $user, 'r1');
    $row = Accounts::in($tenant, static fn () => TenantDB::table('notification_delivery')->first());
    expect($row->status)->toBe('QUEUED')->and((int) $row->attempts)->toBe(1)->and($row->error)->toBe('fcm 503');

    // The sweep sends it once due; a dead token removes the device.
    $this->push->next = SendResult::invalidDestination('fcm 404');
    expect(resolve(DeliveryDispatcher::class)->sendDue($tenant, new DateTimeImmutable('+1 minute')))->toBe(1);
    expect(Accounts::in($tenant, static fn () => TenantDB::table('notification_delivery')->value('status')))->toBe('FAILED')
        ->and(Accounts::in($tenant, static fn () => TenantDB::table('notification_device')->count()))->toBe(0);
});

it('lists the built-in templates and keeps tenant overrides', function (): void {
    $tenant = $this->a['tenant']->id;
    $list = $this->getJson('/api/v1/notification-templates', $this->auth)->assertOk()->json();
    expect($list)->toHaveCount(86)->and(array_column($list, 'isOverride'))->not->toContain(true);
    $body = ['eventKey' => 'scheduling.substitution-assigned', 'channel' => 'IN_APP', 'locale' => 'ar', 'subject' => 'احتياط اليوم', 'body' => 'لديك حصة {{subject}}'];
    $this->putJson('/api/v1/notification-templates', [...$body, 'locale' => 'fr'], $this->auth)->assertStatus(422)->assertJsonPath('code', 'invalid-locale');
    $this->putJson('/api/v1/notification-templates', [...$body, 'body' => 'لديك {{subject'], $this->auth)->assertStatus(422)->assertJsonPath('code', 'invalid-template');
    $saved = $this->putJson('/api/v1/notification-templates', $body, $this->auth)->assertOk()->json();
    expect($saved)->toMatchArray(['isOverride' => true, 'subject' => 'احتياط اليوم'])->and($saved['id'])->toBeString();
    $this->putJson('/api/v1/notification-templates', [...$body, 'subject' => ''], $this->auth)->assertOk()->assertJsonPath('subject', null);
    $after = $this->getJson('/api/v1/notification-templates', $this->auth)->assertOk()->json();
    expect($after)->toHaveCount(86)->and(collect($after)->where('isOverride', true)->count())->toBe(1);

    notifyUser($tenant, $this->a['user']->id, 'o1');
    $item = $this->getJson('/api/v1/notifications', $this->auth)->assertOk()->json('items.0');
    expect($item['title'])->toBe('scheduling.substitution-assigned')->and($item['body'])->toBe('لديك حصة رياضيات');
});
