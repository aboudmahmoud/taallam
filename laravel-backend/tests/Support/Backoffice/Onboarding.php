<?php

declare(strict_types=1);

namespace Tests\Support\Backoffice;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Outbox\OutboxRelay;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;

/** Kotlin `PlatformTest`: an operator of the reserved platform tenant onboards institutions through the API. */
final class Onboarding
{
    public const string OPERATOR = '+201000099001';

    /** @return array<string, string> */
    public static function operator(CapturingOtpSender $otp): array
    {
        $tenant = Provisioning::provision(TenancyApi::PLATFORM_CODE, self::OPERATOR);

        return ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, TenancyApi::PLATFORM_CODE, self::OPERATOR, $otp)];
    }

    /**
     * @param  array<string, string>  $op
     * @return array<string, mixed>
     */
    public static function plan(array $op, string $key = 'standard'): array
    {
        return collect(test()->getJson('/api/v1/platform/plans', $op)->assertOk()->json())->firstWhere('key', $key);
    }

    /**
     * @param  array<string, string>  $op
     * @param  array<string, mixed>  $extra
     */
    public static function start(array $op, string $code, string $type, string $ownerPhone, array $extra = []): TestResponse
    {
        return test()->postJson('/api/v1/platform/tenants', [
            'code' => $code, 'name' => ['ar' => "مؤسسة {$code}", 'en' => "Institution {$code}"], 'institutionType' => $type, 'ownerName' => 'المالك',
            'ownerPhone' => $ownerPhone, 'planId' => self::plan($op)['id'], ...$extra,
        ], [...$op, 'Idempotency-Key' => (string) Str::uuid()]);
    }

    /**
     * Onboards through the API with nothing but the type's template; returns the owner's auth header.
     *
     * @param  array<string, string>  $op
     * @return array<string, string>
     */
    public static function onboard(array $op, string $code, string $type, string $ownerPhone, CapturingOtpSender $otp): array
    {
        $job = self::start($op, $code, $type, $ownerPhone)->assertStatus(202);
        $done = test()->getJson('/api/v1/jobs/'.$job->json('id'), $op)->assertOk();
        expect($done->json('status'))->toBe('SUCCEEDED', (string) json_encode($done->json()))->and($done->json('result.code'))->toBe($code);
        self::drain();

        return ['Authorization' => 'Bearer '.Provisioning::otpToken(self::tenantId($code), $code, $ownerPhone, $otp)];
    }

    public static function tenantId(string $code): string
    {
        return (string) resolve(TenancyApi::class)->findTenantIdByCode($code);
    }

    public static function drain(): void
    {
        while (resolve(OutboxRelay::class)->relayOnce() > 0);
    }

    /**
     * The institution as its template set it up, in the shape the school tests use.
     *
     * @param  array<string, string>  $auth
     */
    public static function seeded(array $auth): School
    {
        $t = test();
        $branch = (string) $t->getJson('/api/v1/branches', $auth)->assertOk()->json('0.id');
        $years = collect($t->getJson("/api/v1/academic-years?branchId={$branch}", $auth)->assertOk()->json())->where('status', 'ACTIVE')->values();
        expect($years)->toHaveCount(1);
        $yearId = (string) $years[0]['id'];
        $classes = $t->getJson("/api/v1/classes?academicYearId={$yearId}", $auth)->assertOk()->json();

        return new School(
            $auth, $branch, $yearId, array_column($t->getJson("/api/v1/academic-years/{$yearId}/terms", $auth)->assertOk()->json(), 'id'),
            self::flat($t->getJson("/api/v1/structure/nodes?branchId={$branch}", $auth)->assertOk()->json()),
            array_column($classes['items'] ?? $classes, 'id', 'code'),
            array_column($t->getJson('/api/v1/subjects', $auth)->assertOk()->json(), 'id', 'code'),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return array<string, string>
     */
    private static function flat(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $out[(string) $n['code']] = (string) $n['id'];
            /** @var list<array<string, mixed>> $children */
            $children = $n['children'] ?? [];
            $out = [...$out, ...self::flat($children)];
        }

        return $out;
    }
}
