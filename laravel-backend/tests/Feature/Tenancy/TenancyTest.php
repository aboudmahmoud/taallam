<?php

declare(strict_types=1);

use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Models\OtpPurpose;
use App\Modules\Tenancy\Features;
use App\Modules\Tenancy\TenancyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

function ownerOf(string $tenantId, string $code, string $phone): array
{
    $issued = Accounts::in($tenantId, fn () => resolve(AuthService::class)->issueOtp($phone, OtpPurpose::Login, 'ar'));
    $token = Provisioning::token(['grantType' => 'otp', 'tenantCode' => $code, 'challengeId' => $issued->challengeId, 'code' => test()->otp->codes[$phone]])->json('accessToken');

    return ['Authorization' => "Bearer {$token}"];
}

it('shows and changes the institution settings with If-Match', function (): void {
    $tenant = Provisioning::provision('ten-alpha', '+201000000701');
    $owner = ownerOf($tenant->id, 'ten-alpha', '+201000000701');

    $res = $this->getJson('/api/v1/tenant', $owner)->assertOk()->assertHeader('ETag', '"1"');
    expect(array_keys($res->json()))->toBe(['id', 'code', 'name', 'institutionType', 'status', 'deployment', 'settings', 'planKey', 'version'])
        ->and($res->json('status'))->toBe('ACTIVE')
        ->and($res->json('settings.currency'))->toBe('EGP')
        ->and(array_keys($res->json('settings')))->toHaveCount(18);
    $version = $res->json('version');

    $settings = ['primaryColor' => '#112233', 'timeZone' => 'Africa/Cairo', 'defaultLocale' => 'en'];
    $updated = $this->patchJson('/api/v1/tenant', ['name' => ['ar' => 'مدرسة', 'en' => 'New name'], 'settings' => $settings], $owner + ['If-Match' => "\"{$version}\""])
        ->assertOk();
    expect($updated->json('settings.primaryColor'))->toBe('#112233')
        ->and($updated->json('settings.currency'))->toBe('EGP')
        ->and($updated->json('name.en'))->toBe('New name')
        ->and($updated->json('version'))->toBe($version + 1);
    $this->patchJson('/api/v1/tenant', ['settings' => $settings], $owner + ['If-Match' => "\"{$version}\""])->assertStatus(412);
    $this->patchJson('/api/v1/tenant', ['settings' => ['primaryColor' => 'red']], $owner)->assertStatus(400)->assertJsonPath('code', 'malformed-body');
    $this->patchJson('/api/v1/tenant', ['name' => ['en' => 'No Arabic'], 'settings' => $settings], $owner)->assertStatus(400)->assertJsonPath('code', 'malformed-body');

    $audit = DB::table('audit_audit_event')->where('tenant_id', $tenant->id)->where('action', 'tenant.settings-updated')->first();
    expect(json_decode((string) $audit->after, true)['settings'])->toStartWith('TenantSettings(currency=EGP, defaultLocale=en, timeZone=Africa/Cairo, weekendDays=[5, 6],');

    // The new branding is public at once.
    $this->getJson('/api/v1/public/tenants/ten-alpha/branding')->assertOk()
        ->assertJsonPath('primaryColor', '#112233')->assertJsonPath('defaultLocale', 'en')->assertJsonPath('name.en', 'New name');
    $this->getJson('/api/v1/public/tenants/nobody/branding')->assertNotFound();
});

it('manages branches', function (): void {
    $tenant = Provisioning::provision('ten-branch', '+201000000711');
    $owner = ownerOf($tenant->id, 'ten-branch', '+201000000711');

    expect(array_column($this->getJson('/api/v1/branches', $owner)->assertOk()->json(), 'code'))->toBe(['main']);
    $b = $this->postJson('/api/v1/branches', ['code' => 'NORTH', 'name' => ['ar' => 'الشمال', 'en' => 'North'], 'phone' => '+20220000000'], $owner)
        ->assertCreated();
    expect(array_keys($b->json()))->toBe(['id', 'code', 'name', 'address', 'phone', 'version']);
    $this->postJson('/api/v1/branches', ['code' => 'NORTH', 'name' => ['ar' => 'اسم', 'en' => 'Again']], $owner)->assertStatus(409)->assertJsonPath('code', 'branch-code-taken');
    $this->postJson('/api/v1/branches', ['code' => 'bad code!', 'name' => ['ar' => 'اسم', 'en' => 'X']], $owner)->assertStatus(422)->assertJsonPath('code', 'validation-failed');

    $this->putJson('/api/v1/branches/'.$b->json('id'), ['code' => 'NORTH', 'name' => ['ar' => 'اسم', 'en' => 'North B'], 'address' => ['ar' => 'شارع 1', 'en' => 'Street 1']], $owner + ['If-Match' => '"0"'])
        ->assertOk()->assertJsonPath('name.en', 'North B')->assertJsonPath('address.en', 'Street 1')->assertJsonPath('version', 1);
    $this->putJson('/api/v1/branches/'.$b->json('id'), ['code' => 'NORTH', 'name' => ['ar' => 'اسم', 'en' => 'C']], $owner + ['If-Match' => '"0"'])->assertStatus(412);
    // Kotlin binds name and address as LocalizedText: without `ar` the body is unreadable.
    $this->postJson('/api/v1/branches', ['code' => 'SOUTH', 'name' => ['en' => 'South']], $owner)->assertStatus(400)->assertJsonPath('code', 'malformed-body');
    $this->postJson('/api/v1/branches', ['code' => 'SOUTH', 'name' => ['ar' => 'الجنوب'], 'address' => ['en' => 'x']], $owner)->assertStatus(400)->assertJsonPath('code', 'malformed-body');
    expect(array_column($this->getJson('/api/v1/branches', $owner)->json(), 'code'))->toEqualCanonicalizing(['NORTH', 'main']);
});

it('lists every feature flag, and a disabled feature answers 404 before the permission', function (): void {
    $tenant = Provisioning::provision('ten-flags', '+201000000721');
    $owner = ownerOf($tenant->id, 'ten-flags', '+201000000721');

    $flags = $this->getJson('/api/v1/feature-flags', $owner)->assertOk()->json();
    expect(array_keys($flags))->toBe(Features::ALL);

    Route::middleware('api')->get('/api/v1/_test/library', fn (): array => ['ok' => true])->middleware(['feature:library', 'perm:platform:anything']);
    Accounts::in($tenant->id, fn () => resolve(TenancyService::class)->setFlags(['library' => false]));
    $this->getJson('/api/v1/_test/library', $owner)->assertNotFound()->assertJsonPath('code', 'feature-disabled');
    Accounts::in($tenant->id, fn () => resolve(TenancyService::class)->setFlags(['library' => true]));
    $this->getJson('/api/v1/_test/library', $owner)->assertForbidden();

    expect(fn () => Accounts::in($tenant->id, fn () => resolve(TenancyService::class)->setFlags(['nope' => true])))->toThrow(InvalidArgumentException::class);
});

it('keeps each institution to its own users', function (): void {
    $a = Provisioning::provision('iso-eps', '+201000000105');
    Provisioning::provision('iso-zeta', '+201000000106');
    $token = ownerOf($a->id, 'iso-eps', '+201000000105');
    expect(array_column($this->getJson('/api/v1/users', $token)->assertOk()->json('items'), 'phone'))->toBe(['+201000000105']);
});
