<?php

declare(strict_types=1);

use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Models\OtpPurpose;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeFilter;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** Access token of the account with this phone, signed in by code. */
function bearer(string $tenantId, string $code, string $phone): array
{
    $issued = Accounts::in($tenantId, fn () => resolve(AuthService::class)->issueOtp($phone, OtpPurpose::Login, 'ar'));
    $token = Provisioning::token(['grantType' => 'otp', 'tenantCode' => $code, 'challengeId' => $issued->challengeId, 'code' => test()->otp->codes[$phone]])
        ->assertOk()->json('accessToken');

    return ['Authorization' => "Bearer {$token}"];
}

function roleId(array $auth, string $key): string
{
    return collect(test()->getJson('/api/v1/roles', $auth)->assertOk()->json())->firstWhere('key', $key)['id'];
}

it('rejects anonymous calls and bad tokens on protected endpoints', function (): void {
    $this->getJson('/api/v1/users')->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    $this->getJson('/api/v1/users', ['Authorization' => 'Bearer not-a-jwt'])->assertStatus(401);
});

it('creates accounts, lists them in pages and finds them', function (): void {
    $tenant = Provisioning::provision('users-alpha', '+201000000501');
    $owner = bearer($tenant->id, 'users-alpha', '+201000000501');

    expect($this->getJson('/api/v1/users', $owner)->assertOk()->json('items'))->toHaveCount(1);
    $created = $this->postJson('/api/v1/users', ['displayName' => 'Accountant', 'loginCode' => 'acc01', 'initialPassword' => 'Very-Strong-Pass-1'], $owner)
        ->assertCreated();
    expect(array_keys($created->json()))->toBe(['id', 'displayName', 'phone', 'email', 'loginCode', 'locale', 'status', 'mfaEnabled', 'personType', 'personId', 'version'])
        ->and($created->json('status'))->toBe('ACTIVE')
        ->and($created->json('version'))->toBe(0);
    $this->postJson('/api/v1/users', ['displayName' => 'Invited', 'phone' => '+201000000502'], $owner)->assertCreated()->assertJsonPath('status', 'INVITED');

    $first = $this->getJson('/api/v1/users?limit=2', $owner)->assertOk();
    expect($first->json('items'))->toHaveCount(2)->and($first->json('nextCursor'))->toBe($first->json('items.1.id'));
    $rest = $this->getJson('/api/v1/users?limit=2&cursor='.$first->json('nextCursor'), $owner)->assertOk();
    expect($rest->json('items'))->toHaveCount(1)->and($rest->json('nextCursor'))->toBeNull();

    expect($this->getJson('/api/v1/users?q=ACCOUNT', $owner)->json('items.0.loginCode'))->toBe('acc01')
        ->and($this->getJson('/api/v1/users?q=0502', $owner)->json('items'))->toHaveCount(1);
    $this->getJson('/api/v1/users/'.$created->json('id'), $owner)->assertOk()->assertJsonPath('displayName', 'Accountant');
    $this->getJson('/api/v1/users/0190a4c2-0000-7000-8000-000000000999', $owner)->assertNotFound()->assertJsonPath('code', 'not-found');
});

it('updates an account with If-Match', function (): void {
    $tenant = Provisioning::provision('users-beta', '+201000000511');
    $owner = bearer($tenant->id, 'users-beta', '+201000000511');
    $id = $this->postJson('/api/v1/users', ['displayName' => 'Teacher', 'phone' => '+201000000512'], $owner)->json('id');

    $this->patchJson("/api/v1/users/{$id}", ['displayName' => 'Teacher A', 'status' => 'DISABLED'], $owner + ['If-Match' => '"0"'])
        ->assertOk()->assertJsonPath('displayName', 'Teacher A')->assertJsonPath('status', 'DISABLED')->assertJsonPath('version', 1);
    $this->patchJson("/api/v1/users/{$id}", ['displayName' => 'Teacher B'], $owner + ['If-Match' => '"0"'])->assertStatus(412)->assertJsonPath('code', 'stale-version');
    $this->patchJson("/api/v1/users/{$id}", ['status' => 'NOPE'], $owner)->assertStatus(400);
});

it('lets a user without a role see only themself, and nobody escalate', function (): void {
    $tenant = Provisioning::provision('users-eta', '+201000000507');
    $owner = bearer($tenant->id, 'users-eta', '+201000000507');
    $this->postJson('/api/v1/users', ['displayName' => 'Nobody', 'phone' => '+201000000508'], $owner)->assertCreated();
    $nobody = bearer($tenant->id, 'users-eta', '+201000000508');

    $this->getJson('/api/v1/users', $nobody)->assertStatus(403)->assertJsonPath('code', 'forbidden');
    $this->getJson('/api/v1/auth/me', $nobody)->assertOk()->assertJsonPath('permissions', []);
});

it('assigns roles, refuses grants beyond the granter, and revokes at once', function (): void {
    $tenant = Provisioning::provision('users-roles', '+201000000521');
    $owner = bearer($tenant->id, 'users-roles', '+201000000521');
    $hrClerk = $this->postJson('/api/v1/roles', [
        'key' => 'hr-clerk', 'name' => ['ar' => 'اسم', 'en' => 'HR clerk'],
        'permissions' => ['identity:user:view', 'identity:user:create', 'identity:role:view', 'identity:role:assign'],
    ], $owner)->assertCreated()->json('id');
    $clerkId = $this->postJson('/api/v1/users', [
        'displayName' => 'Clerk', 'phone' => '+201000000522',
        'roles' => [['roleId' => $hrClerk, 'scopeType' => 'TENANT']],
    ], $owner)->assertCreated()->json('id');
    $clerk = bearer($tenant->id, 'users-roles', '+201000000522');

    $assignments = $this->getJson("/api/v1/users/{$clerkId}/role-assignments", $owner)->assertOk()->json();
    expect($assignments)->toHaveCount(1)
        ->and(array_keys($assignments[0]))->toBe(['id', 'userId', 'roleId', 'roleKey', 'scopeType', 'scopeId', 'validFrom', 'validTo'])
        ->and($assignments[0]['roleKey'])->toBe('hr-clerk')
        ->and($assignments[0]['validFrom'])->toBe(now()->toDateString());

    // The clerk may create accounts and hand out their own role, but not the accountant's money permissions.
    $accountant = roleId($owner, 'accountant');
    $other = $this->postJson('/api/v1/users', ['displayName' => 'Other', 'phone' => '+201000000523'], $clerk)->assertCreated()->json('id');
    $this->postJson("/api/v1/users/{$other}/role-assignments", ['roleId' => $accountant, 'scopeType' => 'TENANT'], $clerk)->assertStatus(403);
    $this->postJson("/api/v1/users/{$other}/role-assignments", ['roleId' => $hrClerk, 'scopeType' => 'TENANT'], $clerk)->assertCreated();
    // Unlike Kotlin (deliberate): roles given with a new account are guarded like an assignment,
    // and a refused request creates no account.
    $refused = $this->postJson('/api/v1/users', ['displayName' => 'X', 'phone' => '+201000000524', 'roles' => [['roleId' => $accountant, 'scopeType' => 'TENANT']]], $clerk)
        ->assertStatus(403);
    expect($refused->json('code'))->toBe($this->postJson("/api/v1/users/{$other}/role-assignments", ['roleId' => $accountant, 'scopeType' => 'TENANT'], $clerk)->json('code'));
    expect(array_column($this->getJson('/api/v1/users?q=%2B201000000524', $owner)->json('items'), 'phone'))->toBe([]);
    $this->postJson('/api/v1/users', ['displayName' => 'Y', 'phone' => '+201000000525', 'roles' => [['roleId' => $hrClerk, 'scopeType' => 'TENANT']]], $clerk)
        ->assertCreated();
    expect(array_column($this->getJson('/api/v1/users?q=%2B201000000525', $owner)->json('items'), 'phone'))->toBe(['+201000000525']);

    $this->postJson("/api/v1/users/{$other}/role-assignments", ['roleId' => roleId($owner, 'branch-manager'), 'scopeType' => 'BRANCH'], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'scope-required');

    $this->getJson('/api/v1/users', $clerk)->assertOk();
    $this->deleteJson('/api/v1/role-assignments/'.$assignments[0]['id'], [], $owner)->assertNoContent();
    // Permissions are resolved per request: the token's revoked context is refused on the next call.
    $this->getJson('/api/v1/users', $clerk)->assertStatus(401);
});

it('manages custom roles, never the owner role or the system roles', function (): void {
    $tenant = Provisioning::provision('users-custom', '+201000000531');
    $owner = bearer($tenant->id, 'users-custom', '+201000000531');

    $roles = $this->getJson('/api/v1/roles', $owner)->assertOk()->json();
    expect(array_column($roles, 'key'))->toBe(['accountant', 'branch-manager', 'external-learner', 'owner', 'parent', 'registrar', 'student', 'supervisor', 'teacher'])
        ->and(array_keys($roles[0]))->toBe(['id', 'key', 'name', 'system', 'requiresMfa', 'permissions', 'version']);

    $role = $this->postJson('/api/v1/roles', ['key' => 'librarian', 'name' => ['ar' => 'أمين مكتبة', 'en' => 'Librarian'], 'permissions' => ['addons:library:*', 'people:student:view']], $owner)
        ->assertCreated()->assertJsonPath('permissions', ['addons:library:*', 'people:student:view'])->assertJsonPath('system', false);
    $this->postJson('/api/v1/roles', ['key' => 'librarian', 'name' => ['ar' => 'اسم', 'en' => 'Again'], 'permissions' => []], $owner)->assertStatus(409)->assertJsonPath('code', 'role-key-taken');
    $this->postJson('/api/v1/roles', ['key' => 'bad', 'name' => ['ar' => 'اسم', 'en' => 'Bad'], 'permissions' => ['Not A Permission']], $owner)->assertStatus(400);
    $this->postJson('/api/v1/roles', ['key' => 'no-ar', 'name' => ['en' => 'No Arabic'], 'permissions' => []], $owner)->assertStatus(400)->assertJsonPath('code', 'malformed-body');
    // "*" never covers platform permissions, so the owner cannot hand them out.
    $this->postJson('/api/v1/roles', ['key' => 'ops', 'name' => ['ar' => 'اسم', 'en' => 'Ops'], 'permissions' => ['platform:tenant:view']], $owner)->assertStatus(403);

    $this->putJson('/api/v1/roles/'.$role->json('id'), ['key' => 'librarian', 'name' => ['ar' => 'اسم', 'en' => 'Librarian'], 'permissions' => ['addons:library:view']], $owner + ['If-Match' => '"0"'])
        ->assertOk()->assertJsonPath('permissions', ['addons:library:view'])->assertJsonPath('version', 1);
    $this->putJson('/api/v1/roles/'.roleId($owner, 'owner'), ['key' => 'owner', 'name' => ['ar' => 'اسم', 'en' => 'Owner'], 'permissions' => []], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'system-role-locked');
    $this->deleteJson('/api/v1/roles/'.roleId($owner, 'teacher'), [], $owner)->assertStatus(422)->assertJsonPath('code', 'system-role-locked');
    $this->deleteJson('/api/v1/roles/'.$role->json('id'), [], $owner)->assertNoContent();
    expect(array_column($this->getJson('/api/v1/roles', $owner)->json(), 'key'))->not->toContain('librarian');
});

it('serves the permission catalogue', function (): void {
    $tenant = Provisioning::provision('users-perm', '+201000000541');
    $owner = bearer($tenant->id, 'users-perm', '+201000000541');
    $catalog = $this->getJson('/api/v1/permissions', $owner)->assertOk()->json();
    expect($catalog)->toContain('identity:user:view', 'finance:invoice:view')
        ->and(count($catalog))->toBe(count(array_unique($catalog)));
});

it('turns the data scope into filters', function (): void {
    $resolver = resolve(ScopeResolver::class);
    $with = fn (AccessScope $scope, Closure $fn) => resolve(TenantContext::class)
        ->runWith(new RequestContext(tenantId: 'aaaaaaaa-0000-7000-8000-000000000001', scope: $scope), $fn);
    $classes = fn (string $teacher): array => ["class-of-{$teacher}"];

    expect($with(AccessScope::tenant(), fn () => $resolver->students($classes)))->toEqual(ScopeFilter::all())
        ->and($with(AccessScope::branches(['b1']), fn () => $resolver->students($classes)))->toEqual(new ScopeFilter(['b1'], null, null))
        ->and($with(new AccessScope(AccessScope::ASSIGNMENTS, teacherId: 't1'), fn () => $resolver->students($classes)))->toEqual(new ScopeFilter(null, null, ['class-of-t1']))
        ->and($with(new AccessScope(AccessScope::CHILDREN, studentIds: ['s1', 's2']), fn () => $resolver->students($classes)))->toEqual(new ScopeFilter(null, ['s1', 's2'], null))
        ->and($with(new AccessScope(AccessScope::SELF, personId: 'p1'), fn () => $resolver->students($classes)))->toEqual(new ScopeFilter(null, ['p1'], null))
        ->and($with(new AccessScope(AccessScope::SELF), fn () => $resolver->students($classes))->isNothing())->toBeTrue()
        ->and($with(AccessScope::none(), fn () => $resolver->students($classes))->isNothing())->toBeTrue()
        ->and($with(AccessScope::branches(['b1']), fn () => $resolver->branches()))->toBe(['b1'])
        ->and($with(AccessScope::tenant(), fn () => $resolver->branches()))->toBeNull();

    $with(AccessScope::branches(['b1']), fn () => $resolver->requireBranch('b1'));
    expect(fn () => $with(AccessScope::branches(['b1']), fn () => $resolver->requireBranch('b2')))->toThrow(NotFoundProblem::class);
});
