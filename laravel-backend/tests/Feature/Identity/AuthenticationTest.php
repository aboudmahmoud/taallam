<?php

declare(strict_types=1);

use App\Modules\Identity\Auth\ContextResolver;
use App\Modules\Identity\Models\UserStatus;
use App\Modules\Identity\Tokens\EcJwk;
use App\Modules\Identity\Tokens\TokenService;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\RunMode;
use App\Platform\Tenancy\AccessScope;
use Illuminate\Support\Str;
use Tests\Support\Identity\Accounts;
use Tests\Support\RefreshDatabase;

/*
| Bearer authentication and the request context (P03-T01; Kotlin ContextPopulatingFilter,
| IdentityContextResolver, SecurityConfig). Ports AuthFlowsIT "anonymous calls to protected
| endpoints are rejected" and "logout revokes the session so the access token stops working"
| (without the 15 s cache wait: the context is resolved on every request, 03 §7), and the
| sign-in-mode part of RunModeIT.
*/

uses(RefreshDatabase::class);

/** An authenticated endpoint that answers 404 for an unknown job once the caller is known. */
function protectedPath(): string
{
    return '/api/v1/jobs/'.Str::uuid();
}

it('rejects anonymous calls and tokens that do not verify with 401', function (): void {
    $this->getJson(protectedPath())->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    $this->getJson(protectedPath(), ['Authorization' => 'Bearer not-a-jwt'])->assertStatus(401);

    $foreign = (new TokenService(EcJwk::generate('stranger'), 'https://taallam.app', 600))
        ->issueAccessToken((string) Str::uuid(), (string) Str::uuid(), null, (string) Str::uuid(), ['otp'])->value;
    $this->getJson(protectedPath(), ['Authorization' => "Bearer {$foreign}"])->assertStatus(401);

    // As Spring's resource server, a bad bearer token is refused even on a public endpoint.
    $this->getJson('/api/v1/public/sign-in-mode', ['Authorization' => 'Bearer not-a-jwt'])->assertStatus(401);
});

it('accepts a valid token and resolves its context on every request', function (): void {
    $s = Accounts::signedIn(['identity:user:view', 'platform:tenant:view']);
    $headers = ['Authorization' => "Bearer {$s['token']}"];

    $this->getJson(protectedPath(), $headers)->assertStatus(404)->assertJsonPath('code', 'not-found');

    $context = Accounts::in($s['tenant']->id, fn () => resolve(ContextResolver::class)->load($s['user']->id, $s['assignment']->id, $s['session']->id));
    // platform:* is dropped outside the platform's own tenant.
    expect($context?->permissions)->toBe(['identity:user:view'])
        ->and($context?->scope)->toEqual(AccessScope::tenant());
});

it('signs out at once when the session is revoked (logout)', function (): void {
    $s = Accounts::signedIn();
    $headers = ['Authorization' => "Bearer {$s['token']}"];
    $this->getJson(protectedPath(), $headers)->assertStatus(404);

    Accounts::in($s['tenant']->id, function () use ($s): void {
        $s['session']->revoke(now()->toImmutable());
        $s['session']->save();
    });

    $this->getJson(protectedPath(), $headers)->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
});

it('signs out a disabled or deleted user and a withdrawn assignment', function (string $change): void {
    $s = Accounts::signedIn();
    Accounts::in($s['tenant']->id, function () use ($s, $change): void {
        match ($change) {
            'disabled' => $s['user']->fill(['status' => UserStatus::Disabled])->save(),
            'deleted' => $s['user']->delete(),
            'assignment-ended' => $s['assignment']->fill(['valid_to' => now()->subDay()->toDateString()])->save(),
            'assignment-deleted' => $s['assignment']->delete(),
            'role-deleted' => $s['role']->delete(),
        };
    });

    $this->getJson(protectedPath(), ['Authorization' => "Bearer {$s['token']}"])->assertStatus(401);
})->with(['disabled', 'deleted', 'assignment-ended', 'assignment-deleted', 'role-deleted']);

it('keeps platform permissions only in the platform tenant', function (): void {
    $s = Accounts::signedIn(['*', 'platform:*'], code: TenancyApi::PLATFORM_CODE);

    $context = Accounts::in($s['tenant']->id, fn () => resolve(ContextResolver::class)->load($s['user']->id, $s['assignment']->id, $s['session']->id));
    expect($context?->permissions)->toBe(['*', 'platform:*']);
});

it('gives a user without a role no permissions and a self scope', function (): void {
    $tenant = Accounts::tenant();
    $user = Accounts::user($tenant->id, ['person_id' => '0190a4c2-0000-7000-8000-0000000000f1']);
    $signedIn = Accounts::signIn($tenant->id, $user->id);

    $context = Accounts::in($tenant->id, fn () => resolve(ContextResolver::class)->load($user->id, null, $signedIn['session']->id));
    expect($context?->permissions)->toBe([])
        ->and($context?->scope)->toEqual(AccessScope::self('0190a4c2-0000-7000-8000-0000000000f1'));
    $this->getJson(protectedPath(), ['Authorization' => "Bearer {$signedIn['token']}"])->assertStatus(404);
});

it('publishes the public signing key', function (): void {
    $response = $this->getJson('/.well-known/jwks.json')->assertOk();
    $key = $response->json('keys.0');

    expect($key)->toHaveKeys(['kty', 'crv', 'kid', 'x', 'y'])
        ->and($key)->not->toHaveKey('d')
        ->and($key['kid'])->toBe(EcJwk::fromJson((string) config('taallam.security.jwt.jwk'))->kid);
});

it('tells the sign-in screen the mode, with no accounts outside stage (RunModeIT)', function (RunMode $mode, string $name): void {
    app()->instance(RunMode::class, $mode);
    Accounts::signedIn(code: 'demo');

    $this->assertMatchesOpenApi($this->getJson('/api/v1/public/sign-in-mode'))
        ->assertOk()->assertExactJson(['mode' => $name, 'accounts' => []]);
})->with([[RunMode::Production, 'PRODUCTION'], [RunMode::Beta, 'BETA']]);

it('offers only the first few accounts of each role in stage mode', function (): void {
    app()->instance(RunMode::class, RunMode::Stage);
    config(['taallam.stage.tenants' => ['mode-crowd']]);
    $tenant = Accounts::tenant('mode-crowd');
    $student = Accounts::role($tenant->id, 'student', ['grading:results:view'], true);
    $owner = Accounts::role($tenant->id, 'owner', ['*'], true);
    foreach (range(1, 9) as $n) {
        Accounts::assign($tenant->id, Accounts::user($tenant->id, ['display_name' => "Student {$n}"])->id, $student->id);
    }
    Accounts::assign($tenant->id, Accounts::user($tenant->id, ['display_name' => 'Owner'])->id, $owner->id);

    expect(array_column($this->getJson('/api/v1/public/sign-in-mode')->assertOk()->json('accounts'), 'displayName'))
        ->toBe(['Owner', 'Student 1', 'Student 2', 'Student 3', 'Student 4', 'Student 5']);
});

it('offers the demonstration accounts with a role in stage mode, owners first (StageModeIT)', function (): void {
    app()->instance(RunMode::class, RunMode::Stage);
    config(['taallam.stage.tenants' => ['mode-stage']]);
    $tenant = Accounts::tenant('mode-stage', ['name' => ['ar' => 'مدرسة العرض', 'en' => 'Stage school']]);
    $teacherRole = Accounts::role($tenant->id, 'teacher', ['academic:*:view'], true);
    $ownerRole = Accounts::role($tenant->id, 'owner', ['*'], true);
    $teacher = Accounts::user($tenant->id, ['display_name' => 'Teacher']);
    Accounts::assign($tenant->id, $teacher->id, $teacherRole->id);
    $owner = Accounts::user($tenant->id, ['display_name' => 'Owner']);
    Accounts::assign($tenant->id, $owner->id, $ownerRole->id);
    Accounts::user($tenant->id, ['display_name' => 'No role']);
    $locked = Accounts::user($tenant->id, ['display_name' => 'Locked', 'status' => UserStatus::Locked]);
    Accounts::assign($tenant->id, $locked->id, $ownerRole->id);
    Accounts::signedIn(code: 'mode-other');

    $response = $this->assertMatchesOpenApi($this->getJson('/api/v1/public/sign-in-mode'))->assertOk();

    expect($response->json('mode'))->toBe('STAGE')
        ->and($response->json('accounts'))->toBe([
            ['tenantCode' => 'mode-stage', 'tenantName' => ['ar' => 'مدرسة العرض', 'en' => 'Stage school'], 'userId' => $owner->id, 'displayName' => 'Owner', 'roleKey' => 'owner', 'roleName' => ['ar' => 'دور', 'en' => 'Role']],
            ['tenantCode' => 'mode-stage', 'tenantName' => ['ar' => 'مدرسة العرض', 'en' => 'Stage school'], 'userId' => $teacher->id, 'displayName' => 'Teacher', 'roleKey' => 'teacher', 'roleName' => ['ar' => 'دور', 'en' => 'Role']],
        ]);
});
