<?php

declare(strict_types=1);

use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Models\OtpPurpose;
use App\Platform\Audit\AuditTrail;
use App\Platform\Database\Triggers;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array<string, string> */
function auditOwner(string $tenantId, string $code, string $phone): array
{
    $issued = Accounts::in($tenantId, fn () => resolve(AuthService::class)->issueOtp($phone, OtpPurpose::Login, 'ar'));
    $token = Provisioning::token(['grantType' => 'otp', 'tenantCode' => $code, 'challengeId' => $issued->challengeId, 'code' => test()->otp->codes[$phone]])->json('accessToken');

    return ['Authorization' => "Bearer {$token}"];
}

it('audits logins and keeps the audit log append only', function (): void {
    $tenant = Provisioning::provision('obx-beta', '+201000000302');
    $owner = auditOwner($tenant->id, 'obx-beta', '+201000000302');

    $res = $this->getJson('/api/v1/audit-events?action=auth.login', $owner)->assertOk();
    expect($res->json('items'))->not->toBeEmpty()
        ->and(array_keys($res->json('items.0')))->toBe(['id', 'at', 'actorId', 'supportSessionId', 'action', 'entityType', 'entityId', 'before', 'after', 'requestId'])
        ->and($res->json('items.0.after.amr'))->toBe(['otp']);

    if (Triggers::enabled()) { // no stand-in without triggers: the application only inserts audit events
        expect(fn () => DB::table('audit_audit_event')->where('tenant_id', $tenant->id)->update(['action' => 'tampered']))
            ->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::table('audit_audit_event')->where('tenant_id', $tenant->id)->delete())
            ->toThrow(QueryException::class, 'append-only');
    }
});

it('filters and pages the audit log newest first', function (): void {
    $tenant = Provisioning::provision('aud-page', '+201000000303');
    $owner = auditOwner($tenant->id, 'aud-page', '+201000000303');
    Accounts::in($tenant->id, function (): void {
        foreach (range(1, 5) as $i) {
            resolve(AuditTrail::class)->record('test.event', 'Thing', null, after: ['n' => $i]);
        }
    });

    $first = $this->getJson('/api/v1/audit-events?action=test.event&limit=3', $owner)->assertOk();
    expect(array_column(array_column($first->json('items'), 'after'), 'n'))->toBe([5, 4, 3])
        ->and($first->json('nextCursor'))->toBeString();
    $rest = $this->getJson('/api/v1/audit-events?action=test.event&limit=3&cursor='.$first->json('nextCursor'), $owner)->assertOk();
    expect(array_column(array_column($rest->json('items'), 'after'), 'n'))->toBe([2, 1])
        ->and($rest->json('nextCursor'))->toBeNull();

    $today = now('UTC')->format('Y-m-d');
    expect($this->getJson("/api/v1/audit-events?entityType=Thing&from={$today}&to={$today}", $owner)->json('items'))->toHaveCount(5)
        ->and($this->getJson('/api/v1/audit-events?entityType=Thing&to=2000-01-01', $owner)->json('items'))->toBe([]);
    $this->getJson('/api/v1/audit-events?from=yesterday', $owner)->assertStatus(400);
    $this->getJson('/api/v1/audit-events?actorId=nope', $owner)->assertStatus(400);

    // Another institution sees none of it.
    $other = Provisioning::provision('aud-other', '+201000000304');
    $stranger = auditOwner($other->id, 'aud-other', '+201000000304');
    expect($this->getJson('/api/v1/audit-events?action=test.event', $stranger)->json('items'))->toBe([]);
});

it('writes deferred events together at the end, in order, and drops them when the work fails', function (): void {
    $tenant = Provisioning::provision('aud-defer', '+201000000304');
    Accounts::in($tenant->id, function () use ($tenant): void {
        $audit = resolve(AuditTrail::class);
        $count = fn (): int => DB::table('audit_audit_event')->where('tenant_id', $tenant->id)->where('action', 'test.deferred')->count();

        $result = $audit->deferred(function () use ($audit, $count): string {
            foreach (range(1, 3) as $i) {
                $audit->record('test.deferred', 'Thing', null, after: ['n' => $i]);
            }
            expect($count())->toBe(0);

            return 'done';
        });
        expect($result)->toBe('done')->and($count())->toBe(3)
            ->and(DB::table('audit_audit_event')->where('action', 'test.deferred')->orderBy('id')->pluck('after')->map(static fn (string $a): int => json_decode($a, true)['n'])->all())->toBe([1, 2, 3]);

        expect(fn () => $audit->deferred(function () use ($audit): never {
            $audit->record('test.deferred', 'Thing', null);
            throw new RuntimeException('row failed');
        }))->toThrow(RuntimeException::class)->and($count())->toBe(3);
        // Back to writing at once.
        $audit->record('test.deferred', 'Thing', null);
        expect($count())->toBe(4);
    });
});
