<?php

declare(strict_types=1);

/**
 * Ports GatewayWebhookIT (AT-4.4): a guardian pays online through Paymob (the real adapter against a faked HTTP endpoint);
 * the signed callback posts the payment exactly once; a bad signature is refused with 401; a declined transaction fails the
 * payment; a notification for another amount is not posted.
 */

use App\Modules\Finance\Gateways\PaymobGateway;
use App\Modules\Finance\Gateways\Signatures;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

const FAKE_PAYMOB = 'http://paymob.test';
const FAKE_PAYMOB_HMAC = 'test-paymob-hmac';

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    config(['taallam.finance.paymob' => [
        'base_url' => FAKE_PAYMOB, 'secret_key' => 'test-paymob-secret', 'public_key' => 'egy_pk_test', 'hmac_secret' => FAKE_PAYMOB_HMAC,
        'card_integration_id' => 4097558, 'wallet_integration_id' => 0,
    ]]);
    Http::preventStrayRequests();
    Http::fake([FAKE_PAYMOB.'/v1/intention/' => fn () => Http::response(['client_secret' => 'egy_csk_test_'.Str::random(12)], 201)]);
});

function paymobCallback(string $merchantRef, int $txnId, int $amount, bool $success): string
{
    return (string) json_encode(['type' => 'TRANSACTION', 'obj' => [
        'id' => $txnId, 'pending' => false, 'amount_cents' => $amount, 'success' => $success, 'is_auth' => false, 'is_capture' => false,
        'is_standalone_payment' => true, 'is_voided' => false, 'is_refunded' => false, 'is_3d_secure' => true, 'integration_id' => 4097558, 'has_parent_transaction' => false,
        'created_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:s.u'), 'currency' => 'EGP', 'error_occured' => false, 'owner' => 302852,
        'order' => ['id' => $txnId + 1000, 'merchant_order_id' => $merchantRef], 'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard'],
    ]]);
}

function paymobHmac(string $body): string
{
    return Signatures::hmacHex('sha512', FAKE_PAYMOB_HMAC, PaymobGateway::concatenated(Signatures::decode($body)['obj']));
}

it('posts a signed online payment once and refuses forged, declined and mismatched notifications', function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('fin-online', '+201000004401', $this->otp);
    $auth = $f->s->auth;
    $student = People::createStudent($f->s, 'ليلى');
    $other = People::createStudent($f->s, 'آدم');
    foreach ([$student, $other] as $id) {
        People::enroll($f->s, $id, 'G1-A', $today->subDays(30)->toDateString());
    }
    $f->guardian($student, '+201044010001', 'والدة ليلى');
    $f->assign(studentIds: [$student, $other]);
    $parent = ['Authorization' => 'Bearer '.Provisioning::otpToken($f->tenantId, 'fin-online', '+201044010001', $this->otp)];
    $invoices = FeeSchool::invoicesOf($parent, $student);
    $first = $invoices[0];
    $amount = $first['balance']['amountMinor'];
    $webhook = fn (string $gateway, string $body, ?string $hmac): int => $this->call(
        'POST', "/api/v1/payments/webhooks/{$gateway}".($hmac === null ? '' : "?hmac={$hmac}"), [], [], [], ['CONTENT_TYPE' => 'application/json'], $body,
    )->status();

    $gateways = $this->getJson('/api/v1/payment-gateways', $parent)->assertOk()->json();
    expect($gateways)->toBe([['key' => 'paymob', 'methods' => ['CARD']]]);
    $payKey = (string) Str::uuid();
    $body = ['invoiceIds' => [$first['id']], 'gateway' => 'paymob', 'method' => 'CARD', 'returnUrl' => 'taallam://payments/done'];
    $session = $this->postJson('/api/v1/payments/online', $body, [...$parent, 'Idempotency-Key' => $payKey])->assertCreated();
    $paymentId = $session->json('paymentId');
    expect($session->json('redirectUrl'))->toStartWith(FAKE_PAYMOB.'/unifiedcheckout/?publicKey=egy_pk_test&clientSecret=egy_csk_test_');
    $sent = [];
    Http::assertSent(function (HttpRequest $r) use (&$sent): bool {
        $sent[] = $r;

        return true;
    });
    expect($sent)->toHaveCount(1)->and($sent[0]->header('Authorization'))->toBe(['Token test-paymob-secret']);
    $intention = $sent[0]->data();
    $merchantRef = $intention['special_reference'];
    expect($merchantRef)->toBe(str_replace('-', '', $paymentId))->and($intention['amount'])->toBe($amount)
        ->and($intention['notification_url'])->toEndWith('/api/v1/payments/webhooks/paymob')
        ->and($intention['billing_data']['first_name'])->toBe('والدة');
    // A retried start (lost response) returns the same checkout without a second intention.
    $this->postJson('/api/v1/payments/online', $body, [...$parent, 'Idempotency-Key' => $payKey])->assertCreated()->assertJsonPath('paymentId', $paymentId);
    Http::assertSentCount(1);
    // A guardian cannot pay another family's invoice.
    $foreign = FeeSchool::invoicesOf($auth, $other)[0]['id'];
    $this->postJson('/api/v1/payments/online', [...$body, 'invoiceIds' => [$foreign]], [...$parent, 'Idempotency-Key' => (string) Str::uuid()])->assertNotFound();

    $success = paymobCallback($merchantRef, 900_001, $amount, true);
    expect($webhook('paymob', $success, str_repeat('0', 128)))->toBe(401)
        ->and($webhook('paymob', $success, null))->toBe(401)
        ->and($webhook('stripe', $success, paymobHmac($success)))->toBe(401)
        ->and(FeeSchool::invoicesOf($auth, $student)[0]['status'])->not->toBe('PAID');

    expect($webhook('paymob', $success, paymobHmac($success)))->toBe(200)
        ->and($webhook('paymob', $success, paymobHmac($success)))->toBe(200); // redelivery
    expect(FeeSchool::invoicesOf($auth, $student)[0]['status'])->toBe('PAID');
    $payments = $this->getJson("/api/v1/payments?studentId={$student}", $auth)->assertOk()->json('items');
    expect($payments)->toHaveCount(1)->and($payments[0]['status'])->toBe('POSTED')->and($payments[0]['method'])->toBe('ONLINE')
        ->and($payments[0]['receiptNumber'])->toEndWith('-000001');
    $ledger = $this->getJson("/api/v1/students/{$student}/ledger", $parent)->assertOk()->json('entries');
    expect(collect($ledger)->where('kind', 'PAYMENT'))->toHaveCount(1);

    // A declined card fails the second checkout; nothing is posted.
    $second = FeeSchool::invoicesOf($parent, $student)[1];
    $s2 = $this->postJson('/api/v1/payments/online', [...$body, 'invoiceIds' => [$second['id']]], [...$parent, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $declined = paymobCallback(str_replace('-', '', $s2->json('paymentId')), 900_002, $second['balance']['amountMinor'], false);
    expect($webhook('paymob', $declined, paymobHmac($declined)))->toBe(200);
    $statuses = collect($this->getJson("/api/v1/payments?studentId={$student}", $auth)->assertOk()->json('items'))->pluck('status', 'id');
    expect($statuses[$s2->json('paymentId')])->toBe('FAILED')->and(FeeSchool::invoicesOf($auth, $student)[1]['status'])->not->toBe('PAID');

    // A notification whose amount differs from the checkout is not posted.
    $third = $this->postJson('/api/v1/payments/online', [...$body, 'invoiceIds' => [$second['id']]], [...$parent, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $tampered = paymobCallback(str_replace('-', '', $third->json('paymentId')), 900_003, 100, true);
    expect($webhook('paymob', $tampered, paymobHmac($tampered)))->toBe(200)
        ->and(FeeSchool::invoicesOf($auth, $student)[1]['status'])->not->toBe('PAID');
    $this->postJson('/api/v1/payments/online', [...$body, 'gateway' => 'fawry'], [...$parent, 'Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(422)->assertJsonPath('code', 'gateway-unavailable');
});
