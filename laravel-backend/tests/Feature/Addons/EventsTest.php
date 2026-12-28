<?php

declare(strict_types=1);

/* Port of EventsIT (AT-12.x): the guardian's yes issues the invoice, the last seat goes once, a withdrawn yes cancels it. */

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Academic\People;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('takes consent and a fee for a trip', function (): void {
    $a = AddonSchool::make('ad-events', 1206, CapturingOtpSender::install(), 'events');
    $starts = CarbonImmutable::now('UTC')->addDays(7)->startOfSecond();
    $event = $this->postJson('/api/v1/addons/events', [
        'kind' => 'TRIP', 'title' => AddonSchool::name('رحلة القناطر', 'Delta trip'), 'startsAt' => $starts->toIso8601ZuluString(), 'fee' => FeeSchool::money(25_000), 'capacity' => 1,
        'consentDeadline' => $starts->subDay()->toIso8601ZuluString(), 'audienceClassIds' => [$a->s->classes['G1-A']],
    ], $a->owner)->assertCreated();
    expect($event->json('requiresConsent'))->toBeTrue();
    $id = $event->json('id');
    expect((string) json_encode(AddonSchool::inbox($a->parent), JSON_UNESCAPED_UNICODE))->toContain('رحلة القناطر');
    $mine = $this->getJson('/api/v1/addons/events', $a->parent)->assertOk()->json();
    expect($mine)->toHaveCount(1)->and($mine[0]['eligibleStudentIds'])->toBe([$a->pupil]);
    $this->postJson('/api/v1/addons/events', ['kind' => 'PARTY', 'title' => AddonSchool::name('x'), 'startsAt' => $starts->toIso8601ZuluString()], $a->owner)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-kind');

    $answer = fn (string $student, bool $yes, ?array $token = null) => $this->postJson("/api/v1/addons/events/{$id}/consents", ['studentId' => $student, 'consent' => $yes], $token ?? $a->parent);
    $answer($a->other, true)->assertNotFound();
    $yes = $answer($a->pupil, true)->assertCreated();
    $invoices = FeeSchool::invoicesOf($a->parent, $a->pupil);
    expect($invoices)->toHaveCount(1)->and($invoices[0]['balance']['amountMinor'])->toBe(25_000)
        ->and($answer($a->pupil, true)->assertCreated()->json('invoiceId'))->toBe($yes->json('invoiceId'))
        ->and($this->getJson('/api/v1/addons/events', $a->parent)->assertOk()->json('0.seatsLeft'))->toBe(0);

    // Another child of the class: no seat left, until the first family changes its mind.
    $second = People::createStudent($a->s, 'يوسف كريم');
    People::enroll($a->s, $second, 'G1-A', $a->today->subDays(10)->toDateString());
    $this->postJson("/api/v1/students/{$second}/guardians", [
        'guardian' => ['fullName' => ['ar' => 'والد يوسف'], 'phone' => '+201012060002'], 'relation' => 'FATHER', 'isPrimary' => true,
    ], $a->owner)->assertCreated();
    $parent2 = $a->signIn('+201012060002');
    $answer($second, true, $parent2)->assertStatus(422)->assertJsonPath('code', 'event-full');
    $answer($a->pupil, false)->assertCreated();
    expect(FeeSchool::invoicesOf($a->parent, $a->pupil)[0]['status'])->toBe('VOID');
    $answer($second, true, $parent2)->assertCreated();

    // Once paid, only the school can take it back.
    $this->postJson('/api/v1/cashier-shifts', ['branchId' => $a->s->branchId, 'openingFloat' => FeeSchool::money(0)], $a->owner)->assertCreated();
    $this->postJson('/api/v1/payments', ['studentId' => $second, 'method' => 'CASH', 'amount' => FeeSchool::money(25_000)], $a->owner + ['Idempotency-Key' => (string) Str::uuid()])
        ->assertCreated();
    $answer($second, false, $parent2)->assertStatus(409)->assertJsonPath('code', 'event-paid');
    $consents = collect($this->getJson("/api/v1/addons/events/{$id}/consents", $a->owner)->assertOk()->json())->mapWithKeys(fn (array $c): array => [$c['studentId'] => $c['consent']])->all();
    expect($consents)->toEqualCanonicalizing([$a->pupil => false, $second => true]);
    $this->getJson("/api/v1/addons/events/{$id}/consents", $a->parent)->assertForbidden();
    $this->postJson("/api/v1/addons/events/{$id}/cancel", ['reason' => 'الطقس'], $a->owner)->assertOk()->assertJsonPath('cancelled', true);
    expect($this->getJson('/api/v1/payment-reversals?status=REQUESTED', $a->owner)->assertOk()->json())->toHaveCount(1);
    $answer($second, true, $parent2)->assertStatus(409)->assertJsonPath('code', 'event-cancelled');
});
