<?php

declare(strict_types=1);

use App\Modules\Notification\Api\PushGateway;
use App\Modules\Notification\Api\PushMessage;
use App\Modules\Notification\Api\SendResult;
use App\Modules\Notification\Api\SmsGateway;
use App\Platform\Delayed\DelayedEventRelay;
use App\Platform\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| AT-3.2 (Kotlin AbsenceNotificationIT): a teacher marks a student absent → the parent receives in-app + push (fake) after
| the delay window; a correction within the window suppresses it; parents without the app get an SMS.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    $this->push = new class implements PushGateway
    {
        /** @var list<PushMessage> */
        public array $sent = [];

        public function send(PushMessage $message): SendResult
        {
            $this->sent[] = $message;

            return SendResult::sent('fake', 'm-'.count($this->sent));
        }
    };
    $this->sms = new class implements SmsGateway
    {
        /** @var list<array{0: string, 1: string}> */
        public array $sent = [];

        public function send(string $phoneE164, string $text): SendResult
        {
            $this->sent[] = [$phoneE164, $text];

            return SendResult::sent('fake');
        }
    };
    app()->instance(PushGateway::class, $this->push);
    app()->instance(SmsGateway::class, $this->sms);
});

/** Releases the delayed events due at `$at` and delivers the outbox (the scheduler's two loops). */
function absRelease(CarbonImmutable $at): void
{
    resolve(DelayedEventRelay::class)->releaseDue($at);
    while (resolve(OutboxRelay::class)->relayOnce() > 0) {
        // until the outbox is drained
    }
}

it('tells the parent after the delay and a correction within the window suppresses it', function (): void {
    $c = AttendanceClass::setup('abs-alpha', 8001, $this->otp);
    $parent1 = ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], 'abs-alpha', $c['parents'][0], $this->otp)];
    $this->postJson('/api/v1/devices', ['deviceId' => 'phone-1', 'platform' => 'ANDROID', 'pushToken' => 'fcm-token-parent-1'], $parent1)->assertNoContent();

    $submitted = $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['ABSENT', 'ABSENT', 'ABSENT']), $c['teacherAuth'])->assertCreated()->json();
    $recordOf = collect($submitted['records'])->keyBy('studentId');
    // Within the window the teacher corrects student 2 (they were in the library).
    $r2 = $recordOf[$c['students'][1]];
    $this->patchJson("/api/v1/attendance/records/{$r2['id']}", ['status' => 'PRESENT'], [...$c['teacherAuth'], 'If-Match' => "\"{$r2['version']}\""])->assertOk();

    // Nothing goes out before the delay.
    absRelease(CarbonImmutable::now('UTC')->addMinute());
    $this->getJson('/api/v1/notifications', $parent1)->assertOk()->assertJsonPath('items', []);

    // After the delay: students 1 and 3 are still absent.
    absRelease(CarbonImmutable::now('UTC')->addMinutes(4));
    $inbox = $this->getJson('/api/v1/notifications', $parent1)->assertOk()->json();
    expect($inbox['items'])->toHaveCount(1)
        ->and($inbox['items'][0]['eventKey'])->toBe('attendance.student-absent')
        ->and($inbox['items'][0]['category'])->toBe('ATTENDANCE')
        ->and($inbox['items'][0]['title'])->toContain('يوسف')
        ->and($inbox['unreadCount'])->toBe(1);
    // Parent 1 has the app: push. Parent 3 has not: SMS. Parent 2 gets nothing (corrected).
    $push = array_values(array_filter($this->push->sent, static fn (PushMessage $m): bool => $m->token === 'fcm-token-parent-1'));
    expect($push)->toHaveCount(1)->and($push[0]->data['deepLink'])->toBe("taallam://students/{$c['students'][0]}/attendance");
    $sms = array_values(array_filter($this->sms->sent, static fn (array $s): bool => $s[0] === $c['parents'][2]));
    expect($sms)->toHaveCount(1)->and($sms[0][1])->toContain('عمر')
        ->and(array_filter($this->sms->sent, static fn (array $s): bool => in_array($s[0], [$c['parents'][0], $c['parents'][1]], true)))->toBe([]);
    $parent2 = ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], 'abs-alpha', $c['parents'][1], $this->otp)];
    $this->getJson('/api/v1/notifications', $parent2)->assertOk()->assertJsonPath('items', []);

    // Redelivery and re-marking the same day do not notify twice.
    $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['ABSENT', 'PRESENT', 'ABSENT']), $c['teacherAuth'])->assertCreated();
    absRelease(CarbonImmutable::now('UTC')->addMinutes(10));
    $this->getJson('/api/v1/notifications', $parent1)->assertOk()->assertJsonCount(1, 'items');

    $this->postJson('/api/v1/notifications/read', ['all' => true], $parent1)->assertNoContent();
    $this->getJson('/api/v1/notifications?unreadOnly=true', $parent1)->assertOk()->assertJsonPath('unreadCount', 0);
});

it('sends nothing for an absence excused or turned late before the delay', function (): void {
    $c = AttendanceClass::setup('abs-beta', 8002, $this->otp);
    $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['ABSENT', 'ABSENT', 'PRESENT']), $c['teacherAuth'])->assertCreated();
    $parent1 = ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], 'abs-beta', $c['parents'][0], $this->otp)];
    $today = AttendanceClass::today()->toDateString();
    $this->postJson('/api/v1/attendance/excuses', ['studentId' => $c['students'][0], 'from' => $today, 'to' => $today, 'reason' => 'موعد طبيب'], $parent1)->assertCreated();
    $card = $this->getJson("/api/v1/students/{$c['students'][1]}/id-card?format=JSON", $c['s']->auth)->assertOk()->json();
    $this->postJson('/api/v1/attendance/scan', ['qrPayload' => $card['qrPayload'], 'scannedAt' => CarbonImmutable::now('UTC')->toIso8601ZuluString()], $c['s']->auth)->assertOk();

    absRelease(CarbonImmutable::now('UTC')->addMinutes(10));
    $parent2 = ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], 'abs-beta', $c['parents'][1], $this->otp)];
    $this->getJson('/api/v1/notifications', $parent1)->assertOk()->assertJsonPath('items', []);
    $this->getJson('/api/v1/notifications', $parent2)->assertOk()->assertJsonPath('items', []);
    expect($this->push->sent)->toBe([])->and($this->sms->sent)->toBe([]);
});
