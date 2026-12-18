<?php

declare(strict_types=1);

use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Models\OtpPurpose;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array{0: array<string, string>, 1: array<string, mixed>} auth header and the token response */
function signInByCode(string $tenantId, string $code, string $phone): array
{
    $issued = Accounts::in($tenantId, fn () => resolve(AuthService::class)->issueOtp($phone, OtpPurpose::Login, 'ar'));
    $res = Provisioning::token(['grantType' => 'otp', 'tenantCode' => $code, 'challengeId' => $issued->challengeId, 'code' => test()->otp->codes[$phone], 'deviceName' => 'Phone '.random_int(1, 999)])
        ->assertOk()->json();

    return [['Authorization' => 'Bearer '.$res['accessToken']], $res];
}

it('lists the caller\'s sessions and ends another one', function (): void {
    $tenant = Provisioning::provision('sess-alpha', '+201000000601');
    [$first] = signInByCode($tenant->id, 'sess-alpha', '+201000000601');
    [$second] = signInByCode($tenant->id, 'sess-alpha', '+201000000601');

    $sessions = $this->getJson('/api/v1/auth/sessions', $second)->assertOk()->json();
    expect($sessions)->toHaveCount(2)
        ->and(array_keys($sessions[0]))->toBe(['id', 'deviceName', 'ip', 'lastSeenAt', 'current'])
        ->and(array_sum(array_column($sessions, 'current')))->toBe(1);

    $other = collect($sessions)->firstWhere('current', false)['id'];
    $this->deleteJson("/api/v1/auth/sessions/{$other}", [], $second)->assertNoContent();
    $this->getJson('/api/v1/auth/me', $first)->assertStatus(401);
    $this->getJson('/api/v1/auth/sessions', $second)->assertOk()->assertJsonCount(1);

    // Someone else's session does not exist for the caller.
    $tenantB = Provisioning::provision('sess-beta', '+201000000602');
    [$stranger] = signInByCode($tenantB->id, 'sess-beta', '+201000000602');
    $mine = $this->getJson('/api/v1/auth/sessions', $second)->json('0.id');
    $this->deleteJson("/api/v1/auth/sessions/{$mine}", [], $stranger)->assertStatus(422)->assertJsonPath('code', 'not-found');
});

it('switches the role context of the session', function (): void {
    $tenant = Provisioning::provision('sess-ctx', '+201000000611');
    [$owner, $login] = signInByCode($tenant->id, 'sess-ctx', '+201000000611');
    $teacher = collect($this->getJson('/api/v1/roles', $owner)->json())->firstWhere('key', 'teacher')['id'];
    $me = $this->getJson('/api/v1/auth/me', $owner)->json('user.id');
    $assignment = $this->postJson("/api/v1/users/{$me}/role-assignments", ['roleId' => $teacher, 'scopeType' => 'ASSIGNMENTS'], $owner)->assertCreated()->json('id');

    $switched = $this->postJson('/api/v1/auth/context', ['assignmentId' => $assignment], $owner)->assertOk();
    expect($switched->json('activeAssignmentId'))->toBe($assignment)
        ->and($switched->json('refreshToken'))->not->toBe($login['refreshToken']);
    $asTeacher = ['Authorization' => 'Bearer '.$switched->json('accessToken')];
    $me = $this->getJson('/api/v1/auth/me', $asTeacher)->assertOk();
    expect($me->json('activeContext.roleKey'))->toBe('teacher')
        ->and($me->json('permissions'))->not->toContain('*')
        ->and(array_column($me->json('contexts'), 'roleKey'))->toEqualCanonicalizing(['owner', 'teacher']);
    $this->getJson('/api/v1/roles', $asTeacher)->assertStatus(403);

    $this->postJson('/api/v1/auth/context', ['assignmentId' => '0190a4c2-0000-7000-8000-000000000999'], $owner)->assertStatus(422)->assertJsonPath('code', 'not-found');
    $this->postJson('/api/v1/auth/context', [], $owner)->assertStatus(400);
});

it('records and withdraws consents', function (): void {
    $tenant = Provisioning::provision('consent-a', '+201000000621');
    [$owner] = signInByCode($tenant->id, 'consent-a', '+201000000621');
    $me = $this->getJson('/api/v1/auth/me', $owner)->json('user.id');
    $child = $this->postJson('/api/v1/users', ['displayName' => 'Child', 'loginCode' => 'child01'], $owner)->json('id');

    $consent = $this->postJson('/api/v1/consents', ['subjectUserId' => $child, 'purpose' => 'PROFILE_PHOTO', 'policyVersion' => '2026-01'], $owner)->assertCreated();
    expect(array_keys($consent->json()))->toBe(['id', 'subjectUserId', 'grantedByUserId', 'purpose', 'policyVersion', 'grantedAt', 'revokedAt'])
        ->and($consent->json('grantedByUserId'))->toBe($me)
        ->and($consent->json('revokedAt'))->toBeNull();

    expect($this->getJson("/api/v1/consents?subjectUserId={$child}", $owner)->assertOk()->json())->toHaveCount(1)
        ->and($this->getJson('/api/v1/consents', $owner)->json())->toBe([]);
    $this->postJson('/api/v1/consents', ['subjectUserId' => $child, 'purpose' => 'NOPE', 'policyVersion' => '1'], $owner)->assertStatus(400);

    $this->postJson('/api/v1/consents/'.$consent->json('id').'/revoke', [], $owner)->assertNoContent();
    expect($this->getJson("/api/v1/consents?subjectUserId={$child}", $owner)->json('0.revokedAt'))->not->toBeNull();
});
