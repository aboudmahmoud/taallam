<?php

declare(strict_types=1);

use App\Modules\Identity\Api\OtpSender;
use App\Modules\Notification\Api\SendResult;
use App\Modules\Notification\Api\SmsGateway;
use App\Modules\Notification\Sms\LoggingSmsGateway;
use App\Modules\Notification\Sms\MissingSmsGateway;
use App\Modules\Notification\Sms\SmsOtpSender;
use App\Platform\RunMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

function requestCode(string $tenant, string $destination, array $extra = []): TestResponse
{
    return test()->postJson('/api/v1/auth/otp/request', ['tenantCode' => $tenant, 'destination' => $destination, ...$extra]);
}

it('signs in with a code sent by SMS', function (): void {
    Provisioning::provision('otp-alpha', '+201000000301');
    $res = requestCode('otp-alpha', '+201000000301')->assertStatus(202);
    expect(array_keys($res->json()))->toBe(['challengeId', 'expiresAt', 'resendAfterSeconds', 'code'])
        ->and($res->json('resendAfterSeconds'))->toBe(60)
        ->and($res->json('code'))->toBeNull()
        ->and($res->json('expiresAt'))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?Z$/');

    Provisioning::token(['grantType' => 'otp', 'tenantCode' => 'otp-alpha', 'challengeId' => $res->json('challengeId'), 'code' => $this->otp->codes['+201000000301']])->assertOk();
    // A code works once.
    Provisioning::token(['grantType' => 'otp', 'tenantCode' => 'otp-alpha', 'challengeId' => $res->json('challengeId'), 'code' => $this->otp->codes['+201000000301']])
        ->assertStatus(401)->assertJsonPath('code', 'otp-invalid');
});

it('rejects a wrong code without revealing details, and gives up after five attempts', function (): void {
    Provisioning::provision('otp-beta', '+201000000302');
    $id = requestCode('otp-beta', '+201000000302')->json('challengeId');
    for ($i = 0; $i < 5; $i++) {
        Provisioning::token(['grantType' => 'otp', 'tenantCode' => 'otp-beta', 'challengeId' => $id, 'code' => '000000'])
            ->assertStatus(401)->assertJsonPath('code', 'otp-invalid');
    }
    Provisioning::token(['grantType' => 'otp', 'tenantCode' => 'otp-beta', 'challengeId' => $id, 'code' => $this->otp->codes['+201000000302']])
        ->assertStatus(401)->assertJsonPath('code', 'otp-invalid');
});

it('answers a request for an unknown phone like one for a known phone, and sends nothing', function (): void {
    Provisioning::provision('otp-gamma', '+201000000303');
    $res = requestCode('otp-gamma', '+201099999999')->assertStatus(202);
    expect($this->otp->codes)->not->toHaveKey('+201099999999')
        ->and($res->json('code'))->toBeNull()
        ->and($res->json('resendAfterSeconds'))->toBe(60);
});

it('allows five codes per destination and hour in production', function (): void {
    Provisioning::provision('otp-delta', '+201000000304');
    for ($i = 0; $i < 5; $i++) {
        requestCode('otp-delta', '+201000000304')->assertStatus(202);
    }
    requestCode('otp-delta', '+201000000304')->assertStatus(422)->assertJsonPath('code', 'rate-limited');
    DB::table('identity_otp_challenge')->update(['created_at' => now()->subMinutes(61)]);
    requestCode('otp-delta', '+201000000304')->assertStatus(202);
});

it('shows the code on screen outside production, without a limit', function (): void {
    app()->instance(RunMode::class, RunMode::Beta);
    Provisioning::provision('otp-eps', '+201000000305');
    for ($i = 0; $i < 6; $i++) {
        $res = requestCode('otp-eps', '+201000000305')->assertStatus(202);
    }
    expect($res->json('code'))->toBe($this->otp->codes['+201000000305'])
        ->and($res->json('resendAfterSeconds'))->toBe(0)
        ->and(requestCode('otp-eps', '+201099999998')->json('code'))->toBeNull();
});

it('validates the request', function (): void {
    requestCode('otp-x', '')->assertStatus(422);
    requestCode('otp-x', '+201000000306', ['purpose' => 'NOPE'])->assertStatus(400);
    Provisioning::provision('otp-zeta', '+201000000306');
    requestCode('otp-zeta', '01000000306')->assertStatus(400);
    requestCode('no-such-tenant', '+201000000306')->assertStatus(401);
});

it('words the SMS by purpose and locale, and sends codes only to phones', function (): void {
    $gateway = new class implements SmsGateway
    {
        public array $sent = [];

        public function send(string $phoneE164, string $text): SendResult
        {
            $this->sent[] = [$phoneE164, $text];

            return SendResult::sent('test');
        }
    };
    $sender = new SmsOtpSender($gateway);
    $sender->send('+201000000307', '123456', 'LOGIN', 'ar');
    $sender->send('+201000000307', '123456', 'LOGIN', 'en');
    $sender->send('+201000000307', '654321', 'PICKUP', 'ar');
    $sender->send('a@b.c', '111111', 'LOGIN', 'ar');

    expect($gateway->sent)->toBe([
        ['+201000000307', 'تعلّم: رمز التحقق هو 123456. لا تشاركه مع أحد.'],
        ['+201000000307', "Ta'allam: your code is 123456. Do not share it with anyone."],
        ['+201000000307', 'تعلّم: رمز استلام الطفل هو 654321. أظهره لموظف الحضانة فقط.'],
    ]);
});

it('logs SMS outside production and refuses to send in production without a provider', function (): void {
    app()->forgetInstance(SmsGateway::class);
    expect(resolve(SmsGateway::class))->toBeInstanceOf(MissingSmsGateway::class)
        ->and(resolve(SmsGateway::class)->send('+201000000308', 'x')->kind)->toBe(SendResult::FAILED);

    app()->forgetInstance(SmsGateway::class);
    app()->instance(RunMode::class, RunMode::Beta);
    expect(resolve(SmsGateway::class))->toBeInstanceOf(LoggingSmsGateway::class);

    app()->forgetInstance(SmsGateway::class);
    app()->instance(RunMode::class, RunMode::Production);
    config(['taallam.notification.sms' => 'log']);
    expect(resolve(SmsGateway::class))->toBeInstanceOf(LoggingSmsGateway::class);

    app()->forgetInstance(SmsGateway::class);
    config(['taallam.notification.sms' => 'twilio']);
    expect(fn () => resolve(SmsGateway::class))->toThrow(InvalidArgumentException::class);

    app()->forgetInstance(OtpSender::class);
});
