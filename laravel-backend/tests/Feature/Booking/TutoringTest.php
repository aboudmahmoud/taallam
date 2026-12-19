<?php

declare(strict_types=1);

/**
 * Ports ExternalLearnerJourneyIT (AT-10.1) and WaitlistIT (AT-10.2): an external learner registers by OTP, needs a
 * guardian's consent, books, pays through the (faked) gateway, checks in by QR, and the teacher's settlement has their
 * share; a full session puts learners on the waitlist, a cancellation promotes the first of them, an unpaid hold runs out
 * and a paid seat is refunded by the policy. Kotlin books the 12 seats from 12 threads at once; here they are booked one
 * after another (the session row lock is the same).
 */

use App\Modules\Booking\Bookings\BookingService;
use App\Modules\Finance\Gateways\PaymobGateway;
use App\Modules\Finance\Gateways\Signatures;
use App\Modules\Tenancy\Api\InstitutionType;
use App\Platform\Outbox\OutboxRelay;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\School;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

const TUTORING_PAYMOB = 'http://paymob.test';
const TUTORING_PAYMOB_HMAC = 'test-paymob-hmac';

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    config(['taallam.finance.paymob' => [
        'base_url' => TUTORING_PAYMOB, 'secret_key' => 'test-paymob-secret', 'public_key' => 'egy_pk_test', 'hmac_secret' => TUTORING_PAYMOB_HMAC,
        'card_integration_id' => 4097558, 'wallet_integration_id' => 0,
    ]]);
    Http::preventStrayRequests();
    Http::fake([TUTORING_PAYMOB.'/v1/intention/' => fn () => Http::response(['client_secret' => 'egy_csk_test_'.Str::random(12)], 201)]);
});

/** A tutoring centre with one teacher (Kotlin `TutoringTest.center`). @return array{s: School, tenantId: string, code: string, teacherId: string} */
function tutoringCenter(string $code, string $ownerPhone, string $teacherPhone, CapturingOtpSender $otp): array
{
    $tenant = Provisioning::provision($code, $ownerPhone, InstitutionType::Tutoring);
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $ownerPhone, $otp)];
    $today = AttendanceClass::today();
    $s = School::setup($auth, $today->subDays(60)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);

    return ['s' => $s, 'tenantId' => $tenant->id, 'code' => $code, 'teacherId' => AttendanceClass::staff($s, 'أ. حسن', $teacherPhone, true)];
}

/** @param array{s: School, tenantId: string, code: string, teacherId: string} $c */
function tutoringOffering(array $c, int $price, int $capacity, float $sharePct = 60.0): string
{
    return (string) test()->postJson('/api/v1/tutoring/offerings', [
        'branchId' => $c['s']->branchId, 'subjectId' => $c['s']->subjects['MATH'], 'gradeNodeId' => $c['s']->grades['G1'], 'teacherId' => $c['teacherId'],
        'title' => ['ar' => 'مراجعة رياضيات', 'en' => 'Maths revision'], 'pricing' => 'PER_SESSION', 'price' => ['amountMinor' => $price, 'currency' => 'EGP'],
        'capacity' => $capacity, 'teacherSharePct' => $sharePct, 'openToExternal' => true,
        'cancellationPolicy' => ['fullRefundHoursBefore' => 24, 'partialRefundHoursBefore' => 6, 'partialRefundPct' => 50],
    ], $c['s']->auth)->assertCreated()->json('id');
}

/** @param array{s: School, tenantId: string, code: string, teacherId: string} $c */
function tutoringSession(array $c, string $offeringId, CarbonImmutable $startsAt, int $minutes = 90): string
{
    return (string) test()->postJson("/api/v1/tutoring/offerings/{$offeringId}/sessions", [
        ['startsAt' => Instant::toJson($startsAt), 'endsAt' => Instant::toJson($startsAt->addMinutes($minutes))],
    ], $c['s']->auth)->assertCreated()->json('0.id');
}

/** Signs up an external learner by phone OTP (R26.2); returns the auth header. @return array<string, string> */
function registerLearner(string $code, string $phone, string $name, CarbonImmutable $birthDate, CapturingOtpSender $otp, ?string $guardianPhone = null): array
{
    $t = test();
    $ch = $t->postJson('/api/v1/auth/otp/request', ['tenantCode' => $code, 'destination' => $phone, 'purpose' => 'SIGNUP'])->assertStatus(202);
    $res = $t->postJson('/api/v1/public/learners/register', [
        'tenantCode' => $code, 'challengeId' => $ch->json('challengeId'), 'code' => $otp->codes[$phone], 'fullName' => $name,
        'birthDate' => $birthDate->toDateString(), 'guardianPhone' => $guardianPhone,
    ])->assertCreated();
    expect(array_keys($res->json()))->toBe(['accessToken', 'refreshToken', 'expiresIn', 'tokenType']);

    return ['Authorization' => 'Bearer '.$res->json('accessToken')];
}

/** @param array<string, string> $auth */
function bookSeat(array $auth, string $sessionId, string $payAt = 'ONLINE', ?string $key = null): TestResponse
{
    return test()->postJson('/api/v1/tutoring/bookings', ['sessionId' => $sessionId, 'payAt' => $payAt], [...$auth, 'Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

function drainOutbox(): void
{
    while (resolve(OutboxRelay::class)->relayOnce() > 0);
}

/** Pays an invoice through the faked Paymob checkout and its signed callback. @param array<string, string> $auth */
function payOnline(array $auth, string $invoiceId, int $amount, int $txn): void
{
    $t = test();
    $pay = $t->postJson('/api/v1/payments/online', ['invoiceIds' => [$invoiceId], 'gateway' => 'paymob', 'method' => 'CARD', 'returnUrl' => 'taallam://payments/done'],
        [...$auth, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $body = (string) json_encode(['type' => 'TRANSACTION', 'obj' => [
        'id' => $txn, 'pending' => false, 'amount_cents' => $amount, 'success' => true, 'is_auth' => false, 'is_capture' => false,
        'is_standalone_payment' => true, 'is_voided' => false, 'is_refunded' => false, 'is_3d_secure' => true, 'integration_id' => 4097558, 'has_parent_transaction' => false,
        'created_at' => CarbonImmutable::now()->format('Y-m-d\TH:i:s.u'), 'currency' => 'EGP', 'error_occured' => false, 'owner' => 302852,
        'order' => ['id' => $txn + 1000, 'merchant_order_id' => str_replace('-', '', (string) $pay->json('paymentId'))],
        'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard'],
    ]]);
    $hmac = Signatures::hmacHex('sha512', TUTORING_PAYMOB_HMAC, PaymobGateway::concatenated(Signatures::decode($body)['obj']));
    expect($t->call('POST', "/api/v1/payments/webhooks/paymob?hmac={$hmac}", [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->status())->toBe(200);
    drainOutbox();
}

it('registers, books, pays, checks in and settles an external learner', function (): void {
    $c = tutoringCenter('tut-journey', '+201000010101', '+201000010102', $this->otp);
    $owner = $c['s']->auth;
    $offering = tutoringOffering($c, 20_000, 10);
    $s = tutoringSession($c, $offering, CarbonImmutable::now()->addMinutes(30));

    // The public catalog needs no login; it names the tenant by code and never shows the teacher's share.
    $catalog = $this->getJson('/api/v1/public/tutoring/catalog', ['X-Tenant-Code' => 'tut-journey'])->assertOk()->json();
    expect($catalog)->toHaveCount(1)->and($catalog[0]['id'])->toBe($offering)->and($catalog[0]['upcomingSessions'][0]['seatsLeft'])->toBe(10)
        ->and($catalog[0]['teacherSharePct'])->toBeNull()->and($catalog[0]['upcomingSessions'][0]['onlineUrl'])->toBeNull();
    $this->getJson('/api/v1/public/tutoring/catalog', ['X-Tenant-Code' => 'nobody-here'])->assertNotFound();

    // A learner under 18 must give a guardian's number, and cannot book before the guardian agrees.
    $guardian = '+201110010102';
    $today = AttendanceClass::today();
    $learner = registerLearner('tut-journey', '+201110010101', 'يوسف كمال', $today->subYears(15), $this->otp, $guardian);
    expect($this->getJson('/api/v1/tutoring/learners/me', $learner)->assertOk()->json('guardianConsent'))->toBe('PENDING');
    bookSeat($learner, $s)->assertStatus(422)->assertJsonPath('code', 'guardian-consent-required');
    $wrong = $this->otp->codes[$guardian] === '000000' ? '111111' : '000000';
    $this->postJson('/api/v1/tutoring/learners/me/guardian-consent', ['code' => $wrong], $learner)->assertStatus(401);
    $me = $this->postJson('/api/v1/tutoring/learners/me/guardian-consent', ['code' => $this->otp->codes[$guardian]], $learner)->assertOk();
    expect($me->json('guardianConsent'))->toBe('GIVEN')->and($me->json('guardianPhone'))->not->toContain('11001010')->and($me->json('minor'))->toBeTrue();

    // The seat is held until it is paid; a repeated request returns the same booking.
    $key = (string) Str::uuid();
    $held = bookSeat($learner, $s, key: $key)->assertCreated();
    $bookingId = $held->json('id');
    expect($held->json('status'))->toBe('HELD')->and($held->json('learnerType'))->toBe('EXTERNAL')->and($held->json('checkInQr'))->toBeNull()
        ->and($held->json('learnerName'))->toBe('يوسف كمال')->and($held->json('packageSessions'))->toBe(1);
    expect(bookSeat($learner, $s, key: $key)->assertCreated()->json('id'))->toBe($bookingId);
    bookSeat($learner, $s)->assertStatus(409)->assertJsonPath('code', 'already-booked');
    $this->postJson('/api/v1/tutoring/check-ins', ['bookingId' => $bookingId], $owner)->assertStatus(422)->assertJsonPath('code', 'payment-due');

    payOnline($learner, $held->json('invoiceId'), 20_000, 910_001);
    $confirmed = $this->getJson("/api/v1/tutoring/bookings/{$bookingId}", $learner)->assertOk();
    expect($confirmed->json('status'))->toBe('CONFIRMED')->and($confirmed->json('paid'))->toBeTrue();

    // The phone shows the same code as an image; the learner cannot check themself in; a forged code is refused; the desk
    // scans the real one, twice safely.
    $qr = $confirmed->json('checkInQr');
    $png = $this->get("/api/v1/tutoring/bookings/{$bookingId}/qr", $learner)->assertOk()->assertHeader('Content-Type', 'image/png');
    expect(str_starts_with((string) $png->getContent(), "\x89PNG"))->toBeTrue()
        ->and(Encoder::encode($qr, ErrorCorrectionLevel::M())->getVersion()->getVersionNumber())->toBeGreaterThan(0);
    expect($this->postJson('/api/v1/tutoring/check-ins', ['qrPayload' => $qr], $learner)->status())->toBeIn([403, 404]);
    $this->postJson('/api/v1/tutoring/check-ins', ['qrPayload' => substr($qr, 0, -4).'AAAA'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-qr');
    foreach ([1, 2] as $_) {
        expect($this->postJson('/api/v1/tutoring/check-ins', ['qrPayload' => $qr], $owner)->assertOk()->json('status'))->toBe('ATTENDED');
    }

    // Another learner sees neither the booking nor its invoice.
    $stranger = registerLearner('tut-journey', '+201110010103', 'منى سعيد', $today->subYears(30), $this->otp);
    $this->getJson("/api/v1/tutoring/bookings/{$bookingId}", $stranger)->assertNotFound();
    expect($this->getJson('/api/v1/tutoring/learners/me', $stranger)->assertOk()->json('guardianConsent'))->toBe('NOT_NEEDED');

    // The session ends; the month's settlement gives the teacher 60 % of the seat.
    Accounts::in($c['tenantId'], function () use ($s): void {
        TenantDB::table('booking_session')->where('id', $s)->update([
            'starts_at' => Instant::toDb(CarbonImmutable::now()->subMinutes(10)), 'ends_at' => Instant::toDb(CarbonImmutable::now()->subMinute()),
        ]);
        resolve(BookingService::class)->sweep();
    });
    $period = CarbonImmutable::now('Africa/Cairo')->format('Y-m');
    foreach ([1, 2] as $_) { // a second run recomputes the draft instead of adding to it
        $job = $this->postJson('/api/v1/tutoring/settlements', ['period' => $period], $owner)->assertStatus(202);
        expect($this->getJson('/api/v1/jobs/'.$job->json('id'), $owner)->assertOk()->json('status'))->toBe('SUCCEEDED');
    }
    $settlements = $this->getJson("/api/v1/tutoring/settlements?period={$period}", $owner)->assertOk()->json();
    expect($settlements)->toHaveCount(1);
    $settlement = $settlements[0];
    expect($settlement['teacherId'])->toBe($c['teacherId'])->and($settlement['share']['amountMinor'])->toBe(12_000)->and($settlement['status'])->toBe('DRAFT')
        ->and($settlement['lines'])->toHaveCount(1)->and($settlement['lines'][0]['sessionId'])->toBe($s)->and($settlement['lines'][0]['attendees'])->toBe(1)
        ->and($settlement['lines'][0]['revenue']['amountMinor'])->toBe(20_000)->and($settlement['lines'][0]['share']['amountMinor'])->toBe(12_000);

    $id = $settlement['id'];
    $this->postJson("/api/v1/tutoring/settlements/{$id}/status", ['status' => 'PAID'], $owner)->assertStatus(409)->assertJsonPath('code', 'invalid-transition');
    expect($this->postJson("/api/v1/tutoring/settlements/{$id}/status", ['status' => 'APPROVED'], $owner)->assertOk()->json('status'))->toBe('APPROVED');
    $this->postJson('/api/v1/tutoring/settlements', ['period' => '2026-13'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-period');
});

it('gives a cancelled seat to the first learner waiting', function (): void {
    $c = tutoringCenter('tut-wait', '+201000010201', '+201000010202', $this->otp);
    $s = tutoringSession($c, tutoringOffering($c, 15_000, 10), CarbonImmutable::now()->addDays(3));
    $adult = AttendanceClass::today()->subYears(20);
    $learners = array_map(fn (int $i): array => registerLearner('tut-wait', sprintf('+2011200102%02d', $i), "متعلم رقم {$i}", $adult, $this->otp), range(1, 12));
    $results = array_map(static fn (array $auth): array => [$auth, bookSeat($auth, $s, 'CENTER')->assertCreated()->json()], $learners);
    $seated = array_values(array_filter($results, static fn (array $r): bool => $r[1]['status'] === 'CONFIRMED'));
    $waiting = array_values(array_filter($results, static fn (array $r): bool => $r[1]['status'] === 'WAITLISTED'));
    expect($seated)->toHaveCount(10)->and($waiting)->toHaveCount(2);
    $mine = fn (array $auth): array => $this->getJson('/api/v1/tutoring/bookings?mine=true', $auth)->assertOk()->json('0');
    $inbox = fn (array $auth, string $event): int => collect($this->getJson('/api/v1/notifications', $auth)->assertOk()->json('items'))->where('eventKey', $event)->count();
    [$first, $second] = [$waiting[0][0], $waiting[1][0]];
    expect($mine($first)['waitlistPosition'])->toBe(1)->and($mine($second)['waitlistPosition'])->toBe(2)->and($inbox($first, 'tutoring.waitlist-promoted'))->toBe(0);

    // The staff roster of the session shows all twelve; a learner sees only their own.
    expect($this->getJson("/api/v1/tutoring/bookings?sessionId={$s}", $c['s']->auth)->assertOk()->json())->toHaveCount(12)
        ->and($this->getJson("/api/v1/tutoring/bookings?sessionId={$s}", $first)->assertOk()->json())->toHaveCount(1);

    // Nobody cancels another learner's seat.
    [$leaving, $seat] = $seated[0];
    $this->postJson("/api/v1/tutoring/bookings/{$seat['id']}/cancel", [], $second)->assertNotFound();
    $cancelled = $this->postJson("/api/v1/tutoring/bookings/{$seat['id']}/cancel", [], $leaving)->assertOk();
    expect($cancelled->json('status'))->toBe('CANCELLED')->and($cancelled->json('refund.amountMinor'))->toBe(0); // nothing had been paid
    $invoices = $this->getJson('/api/v1/invoices?studentId='.$cancelled->json('learnerId'), $c['s']->auth)->assertOk()->json('items');
    expect($invoices)->toHaveCount(1)->and($invoices[0]['status'])->toBe('VOID');

    $promoted = $mine($first);
    expect($promoted['status'])->toBe('CONFIRMED')->and($promoted['invoiceId'])->not->toBeNull()
        ->and($mine($second)['status'])->toBe('WAITLISTED')->and($mine($second)['waitlistPosition'])->toBe(1);
    drainOutbox();
    expect($inbox($first, 'tutoring.waitlist-promoted'))->toBe(1)->and($inbox($second, 'tutoring.waitlist-promoted'))->toBe(0);
});

it('lets an unpaid hold run out to the waitlist and refunds a paid seat by the policy', function (): void {
    $c = tutoringCenter('tut-hold', '+201000010301', '+201000010302', $this->otp);
    // 12 hours ahead: inside the partial-refund window (50 % between 6 and 24 hours).
    $s = tutoringSession($c, tutoringOffering($c, 15_001, 1), CarbonImmutable::now()->addHours(12));
    $adult = AttendanceClass::today()->subYears(20);
    $a = registerLearner('tut-hold', '+201130010301', 'أحمد علي', $adult, $this->otp);
    $b = registerLearner('tut-hold', '+201130010302', 'سارة علي', $adult, $this->otp);
    $held = bookSeat($a, $s)->assertCreated();
    $waits = bookSeat($b, $s)->assertCreated();
    expect($waits->json('status'))->toBe('WAITLISTED');

    Accounts::in($c['tenantId'], function () use ($held): void {
        TenantDB::table('booking_booking')->where('id', $held->json('id'))->update(['hold_expires_at' => Instant::toDb(CarbonImmutable::now()->subSecond())]);
        resolve(BookingService::class)->sweep();
    });
    $lost = $this->getJson('/api/v1/tutoring/bookings/'.$held->json('id'), $a)->assertOk();
    expect($lost->json('status'))->toBe('CANCELLED')->and($lost->json('cancelReason'))->toBe('HOLD_EXPIRED');
    $now = $this->getJson('/api/v1/tutoring/bookings/'.$waits->json('id'), $b)->assertOk();
    expect($now->json('status'))->toBe('HELD');

    payOnline($b, $now->json('invoiceId'), 15_001, 910_301);
    $cancelled = $this->postJson('/api/v1/tutoring/bookings/'.$now->json('id').'/cancel', [], $b)->assertOk();
    expect($cancelled->json('refund.amountMinor'))->toBe(7_501); // half of 150.01, rounded half up
    $asked = Accounts::in($c['tenantId'], static fn (): array => TenantDB::table('finance_payment_reversal')->where('status', 'REQUESTED')->pluck('amount_minor')->map(static fn (mixed $v): int => (int) $v)->all());
    expect($asked)->toBe([7_501]);
});

it('schedules without double-booking the teacher and refuses bad offerings', function (): void {
    $c = tutoringCenter('tut-rules', '+201000010401', '+201000010402', $this->otp);
    $auth = $c['s']->auth;
    $offering = tutoringOffering($c, 10_000, 5);
    $start = CarbonImmutable::now()->addDays(2)->startOfHour();
    tutoringSession($c, $offering, $start);
    $clash = $this->postJson("/api/v1/tutoring/offerings/{$offering}/sessions", [
        ['startsAt' => Instant::toJson($start->addMinutes(30)), 'endsAt' => Instant::toJson($start->addMinutes(120))],
    ], $auth)->assertStatus(409);
    expect($clash->json('code'))->toBe('schedule-conflict')->and($clash->json('conflicts.0.kind'))->toBe('TEACHER');
    $this->postJson("/api/v1/tutoring/offerings/{$offering}/sessions", [
        ['startsAt' => Instant::toJson($start->subDays(5)), 'endsAt' => Instant::toJson($start->subDays(5)->addHour())],
    ], $auth)->assertStatus(422)->assertJsonPath('code', 'session-in-past');
    $this->postJson("/api/v1/tutoring/offerings/{$offering}/sessions", [
        ['startsAt' => Instant::toJson($start->addDays(1)), 'endsAt' => Instant::toJson($start->addDays(1)->addHours(7))],
    ], $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-session');

    $body = $this->getJson("/api/v1/tutoring/offerings/{$offering}", $auth)->assertOk()->json();
    expect($body['teacherSharePct'])->toBe(60.0)->and($body['upcomingSessions'])->toHaveCount(1)->and($body['cancellationPolicy']['partialRefundPct'])->toBe(50.0);
    $this->putJson("/api/v1/tutoring/offerings/{$offering}", [...$body, 'capacity' => 0], $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-capacity');
    $this->putJson("/api/v1/tutoring/offerings/{$offering}", [...$body, 'pricing' => 'YEARLY'], $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-pricing');
    $this->putJson("/api/v1/tutoring/offerings/{$offering}", [...$body, 'teacherSharePct' => 120], $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-share');
    $updated = $this->putJson("/api/v1/tutoring/offerings/{$offering}", [...$body, 'capacity' => 8, 'status' => 'ARCHIVED'], $auth)->assertOk();
    expect($updated->json('capacity'))->toBe(8)->and($updated->json('status'))->toBe('ARCHIVED');
    expect($this->getJson('/api/v1/tutoring/offerings', $auth)->assertOk()->json())->toHaveCount(1);
    $this->postJson('/api/v1/tutoring/sessions/'.$body['upcomingSessions'][0]['id'].'/cancel', [], $auth)->assertOk()->assertJsonPath('status', 'CANCELLED');
});
