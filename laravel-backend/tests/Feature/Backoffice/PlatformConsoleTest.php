<?php

declare(strict_types=1);

/**
 * Ports OnboardingIT (AT-11.1, its platform parts) and ImpersonationIT (AT-11.3): an operator of the reserved platform
 * tenant onboards institutions from their templates alone, meters and bills them, and opens one only with its consent,
 * for the minutes agreed, with every request on the institution's audit log. The nursery and university journeys of
 * OnboardingIT come with those modules (P11-T04, P11-T05).
 */

use App\Modules\Backoffice\Plans\PlatformMetering;
use App\Modules\Tenancy\TenancyApi;
use Carbon\CarbonImmutable;
use Tests\Support\Academic\People;
use Tests\Support\Backoffice\Onboarding;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('onboards a tutoring centre from its template and keeps the platform to operators', function (): void {
    $op = Onboarding::operator($this->otp);
    expect(array_column($this->getJson('/api/v1/platform/templates', $op)->assertOk()->json(), 'key'))
        ->toBe(['egypt-national-k12', 'nursery-basic', 'tutoring-center', 'university-credit-hours']);
    $owner = Onboarding::onboard($op, 'ob-tutor', 'TUTORING', '+201000099030', $this->otp);
    $s = Onboarding::seeded($owner);
    expect(array_keys($s->subjects))->toContain('MATH', 'PHY')->and($s->classes)->toBe([])->and($s->grades)->toHaveKey('G9')->and($s->termIds)->not->toBeEmpty()
        ->and($this->getJson('/api/v1/fee-items', $owner)->assertOk()->json())->not->toBeEmpty();

    // The code is now taken, and so is the platform's own; a template must match the type; a code has a shape.
    expect(Onboarding::start($op, 'ob-tutor', 'TUTORING', '+201000099039')->assertStatus(409)->json('code'))->toBe('tenant-code-taken')
        ->and(Onboarding::start($op, 'taallam-platform', 'TUTORING', '+201000099039')->assertStatus(409)->json('code'))->toBe('tenant-code-taken')
        ->and(Onboarding::start($op, 'ob-other', 'TUTORING', '+201000099039', ['templateKey' => 'nursery-basic'])->assertStatus(422)->json('code'))->toBe('template-mismatch')
        ->and(Onboarding::start($op, 'X', 'TUTORING', '+201000099039')->assertStatus(422)->json('code'))->toBe('invalid-code')
        ->and(Onboarding::start($op, 'ob-other', 'TUTORING', '01000099039')->assertStatus(422)->json('code'))->toBe('invalid-phone');

    // Its modules stay within its plan.
    $id = (string) resolve(TenancyApi::class)->findTenantIdByCode('ob-tutor');
    $this->putJson("/api/v1/platform/tenants/{$id}/feature-flags", ['ai' => true], $op)->assertStatus(422)->assertJsonPath('code', 'not-in-plan');
    $this->putJson("/api/v1/platform/tenants/{$id}/feature-flags", ['chat' => false], $op)->assertNoContent();
    $flags = $this->getJson("/api/v1/platform/tenants/{$id}/feature-flags", $op)->assertOk()->json();
    expect($flags['tutoring'])->toBeTrue()->and($flags['chat'])->toBeFalse()->and($flags['ai'])->toBeFalse();

    // A suspended institution cannot sign in.
    expect($this->patchJson("/api/v1/platform/tenants/{$id}", ['status' => 'SUSPENDED'], $op)->assertOk()->json('status'))->toBe('SUSPENDED');
    $this->postJson('/api/v1/auth/otp/request', ['tenantCode' => 'ob-tutor', 'destination' => '+201000099030', 'purpose' => 'LOGIN'])
        ->assertStatus(401)->assertJsonPath('code', 'tenant-suspended');
    $this->patchJson("/api/v1/platform/tenants/{$id}", ['status' => 'PAUSED'], $op)->assertStatus(422)->assertJsonPath('code', 'invalid-status');
    $this->patchJson("/api/v1/platform/tenants/{$id}", ['status' => 'ACTIVE'], $op)->assertOk();
    $this->postJson('/api/v1/auth/otp/request', ['tenantCode' => 'ob-tutor', 'destination' => '+201000099030', 'purpose' => 'LOGIN'])->assertStatus(202);
    $listed = $this->getJson('/api/v1/platform/tenants?q=ob-tutor', $op)->assertOk();
    expect($listed->json('items'))->toHaveCount(1)->and($listed->json('items.0.status'))->toBe('ACTIVE')->and($listed->json('items.0.planKey'))->toBe('standard')
        ->and($this->getJson('/api/v1/platform/tenants', $op)->assertOk()->json('items.*.code'))->not->toContain('taallam-platform');
    expect($this->getJson('/api/v1/dashboards/platform', $op)->assertOk()->json('widgets'))->not->toBeEmpty();

    // Plans: a key has a shape and is unique.
    $plan = ['key' => 'pilot', 'name' => ['ar' => 'تجريبية'], 'pricing' => 'FLAT', 'price' => ['amountMinor' => 0, 'currency' => 'EGP'], 'modules' => ['attendance']];
    $this->postJson('/api/v1/platform/plans', [...$plan, 'key' => 'Pilot!'], $op)->assertStatus(422)->assertJsonPath('code', 'invalid-key');
    $this->postJson('/api/v1/platform/plans', [...$plan, 'modules' => ['teleport']], $op)->assertStatus(422)->assertJsonPath('code', 'unknown-feature');
    expect($this->postJson('/api/v1/platform/plans', $plan, $op)->assertCreated()->json('billingCycle'))->toBe('MONTHLY');
    $this->postJson('/api/v1/platform/plans', $plan, $op)->assertStatus(409)->assertJsonPath('code', 'plan-exists');

    // An institution's owner holds "*", which is not a key to the platform.
    foreach (['/api/v1/platform/tenants', '/api/v1/platform/plans', '/api/v1/platform/usage', '/api/v1/platform/invoices'] as $path) {
        $this->getJson($path, $owner)->assertForbidden();
    }
    expect($this->getJson('/api/v1/dashboards/platform', $owner)->status())->toBeIn([403, 404]);
});

it('meters and bills an institution by its active students, once per period', function (): void {
    $op = Onboarding::operator($this->otp);
    $owner = Onboarding::onboard($op, 'ob-school', 'SCHOOL', '+201000099010', $this->otp);
    $s = Onboarding::seeded($owner);
    expect($this->getJson("/api/v1/grading-schemes?academicYearId={$s->yearId}", $owner)->assertOk()->json())->toHaveCount(1);
    People::createStudent($s, 'ليلى أحمد');
    People::createStudent($s, 'عمر علي');
    $tenantId = (string) resolve(TenancyApi::class)->findTenantIdByCode('ob-school');

    $metering = resolve(PlatformMetering::class);
    $today = CarbonImmutable::now('Africa/Cairo')->startOfDay();
    expect($metering->measure($today))->toBeGreaterThanOrEqual(1)->and($metering->measure($today))->toBeGreaterThanOrEqual(1); // again replaces
    $usage = $this->getJson("/api/v1/platform/usage?tenantId={$tenantId}", $op)->assertOk()->json();
    expect($usage)->toHaveCount(1)->and($usage[0]['activeStudents'])->toBe(2)->and($usage[0]['day'])->toBe($today->toDateString());

    $next = $today->addMonthNoOverflow()->addDays(2);
    expect($metering->bill($next))->toBeGreaterThan(0)->and($metering->bill($next))->toBe(0);
    $invoices = $this->getJson("/api/v1/platform/invoices?tenantId={$tenantId}", $op)->assertOk()->json();
    expect($invoices)->toHaveCount(1)->and($invoices[0]['amount'])->toBe(['amountMinor' => 2 * 1500, 'currency' => 'EGP'])->and($invoices[0]['quantity'])->toBe(2)
        ->and($invoices[0]['status'])->toBe('ISSUED');
    expect($this->getJson('/api/v1/subscription/invoices', $owner)->assertOk()->json('*.id'))->toBe([$invoices[0]['id']]);
    $other = Onboarding::onboard($op, 'ob-other-school', 'SCHOOL', '+201000099011', $this->otp);
    expect($this->getJson('/api/v1/subscription/invoices', $other)->assertOk()->json())->toBe([]);

    $settle = "/api/v1/platform/invoices/{$invoices[0]['id']}/settlement";
    $this->postJson($settle, ['status' => 'LOST'], $op)->assertStatus(422)->assertJsonPath('code', 'invalid-status');
    expect($this->postJson($settle, ['status' => 'PAID'], $op)->assertOk()->json('status'))->toBe('PAID');
    $this->postJson($settle, ['status' => 'VOID'], $op)->assertStatus(409)->assertJsonPath('code', 'invoice-settled');
    $this->postJson($settle, ['status' => 'PAID'], $owner)->assertForbidden();
});

it('opens an institution to support only with its consent, audited and revocable', function (): void {
    $op = Onboarding::operator($this->otp);
    $owner = Onboarding::onboard($op, 'imp-school', 'SCHOOL', '+201000099050', $this->otp);
    $other = Onboarding::onboard($op, 'imp-other', 'TUTORING', '+201000099051', $this->otp);
    $s = Onboarding::seeded($owner);
    $child = People::createStudent($s, 'طفل المدرسة');
    $tenantId = (string) resolve(TenancyApi::class)->findTenantIdByCode('imp-school');

    // An operator's own token reaches no institution's data.
    $this->getJson("/api/v1/students/{$child}", $op)->assertNotFound();
    $this->postJson('/api/v1/support-access/requests', ['tenantId' => $tenantId, 'reason' => 'قصير', 'durationMinutes' => 30], $op)
        ->assertStatus(422)->assertJsonPath('code', 'reason-required');
    $this->postJson('/api/v1/support-access/requests', ['tenantId' => $tenantId, 'reason' => 'مراجعة مشكلة في قوائم الطلاب', 'durationMinutes' => 600], $op)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-duration');
    $request = $this->postJson('/api/v1/support-access/requests', ['tenantId' => $tenantId, 'reason' => 'مراجعة مشكلة في قوائم الطلاب', 'durationMinutes' => 30], $op)->assertCreated();
    $id = $request->json('id');
    expect($request->json('status'))->toBe('PENDING')->and($request->json('approvedBy'))->toBeNull()
        ->and($this->getJson('/api/v1/support-access/requests', $op)->assertOk()->json('*.id'))->toBe([$id]);
    Onboarding::drain();
    expect(collect($this->getJson('/api/v1/notifications', $owner)->assertOk()->json('items'))->where('eventKey', 'platform.support-requested'))->toHaveCount(1);

    // Not before consent; not by the operator's own hand; not by another institution.
    $this->postJson("/api/v1/support-access/requests/{$id}/token", [], $op)->assertForbidden()->assertJsonPath('code', 'consent-required');
    $this->postJson("/api/v1/support-access/requests/{$id}/decision", ['decision' => 'APPROVE'], $op)->assertNotFound();
    $this->postJson("/api/v1/support-access/requests/{$id}/decision", ['decision' => 'APPROVE'], $other)->assertNotFound();
    expect($this->getJson('/api/v1/support-access/requests', $other)->assertOk()->json())->toBe([]);
    $this->postJson("/api/v1/support-access/requests/{$id}/decision", ['decision' => 'MAYBE'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-decision');

    $approved = $this->postJson("/api/v1/support-access/requests/{$id}/decision", ['decision' => 'APPROVE'], $owner)->assertOk();
    expect($approved->json('status'))->toBe('ACTIVE')->and($approved->json('approvedBy'))->not->toBeNull();
    $this->postJson("/api/v1/support-access/requests/{$id}/decision", ['decision' => 'APPROVE'], $owner)->assertStatus(409)->assertJsonPath('code', 'already-decided');
    $token = $this->postJson("/api/v1/support-access/requests/{$id}/token", [], $op)->assertOk();
    expect($token->json('expiresIn'))->toBeLessThanOrEqual(30 * 60);
    $support = ['Authorization' => 'Bearer '.$token->json('accessToken')];
    expect($this->getJson("/api/v1/students/{$child}", $support)->assertOk()->json('id'))->toBe($child);

    // Even with consent: no accounts, no chats, no money, no approving itself, no platform.
    $this->postJson('/api/v1/users', ['displayName' => 'x', 'phone' => '+201000099059'], $support)->assertForbidden();
    $this->getJson('/api/v1/conversations', $support)->assertForbidden();
    $this->postJson('/api/v1/fee-items', ['code' => 'X'], $support)->assertForbidden();
    $this->postJson("/api/v1/support-access/requests/{$id}/revoke", [], $support)->assertForbidden();
    $this->getJson('/api/v1/platform/tenants', $support)->assertForbidden();

    // Everything is on the institution's audit log, refusals included, and names the support session.
    $log = $this->getJson('/api/v1/audit-events?limit=200', $owner)->assertOk()->json('items');
    expect(array_column($log, 'action'))->toContain('support-access.requested', 'support-access.approve', 'support-access.open');
    $made = array_values(array_filter($log, static fn (array $e): bool => $e['action'] === 'support-access.request-made'));
    expect($made)->toHaveCount(6)->and(array_unique(array_column($made, 'supportSessionId')))->toBe([$id])
        ->and(array_column(array_column($made, 'after'), 'path'))->toContain("/api/v1/students/{$child}", '/api/v1/conversations')
        ->and(json_encode($this->getJson('/api/v1/audit-events?limit=200', $other)->assertOk()->json()))->not->toContain($id);

    // Revoking works on the very next request, and the token cannot be had again.
    expect($this->postJson("/api/v1/support-access/requests/{$id}/revoke", [], $owner)->assertOk()->json('status'))->toBe('REVOKED');
    expect($this->getJson("/api/v1/students/{$child}", $support)->status())->toBeIn([401, 403]);
    $this->postJson("/api/v1/support-access/requests/{$id}/token", [], $op)->assertForbidden()->assertJsonPath('code', 'support-access-ended');
    $this->postJson("/api/v1/support-access/requests/{$id}/revoke", [], $owner)->assertStatus(409)->assertJsonPath('code', 'not-active');
});
