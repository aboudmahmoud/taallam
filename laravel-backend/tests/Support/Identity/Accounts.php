<?php

declare(strict_types=1);

namespace Tests\Support\Identity;

use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserSession;
use App\Modules\Identity\Tokens\TokenService;
use App\Modules\Tenancy\Models\Tenant;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Closure;

/**
 * Builds tenants, accounts, roles and signed-in sessions directly (without the sign-in
 * endpoints), for tests of what comes after sign-in.
 */
final class Accounts
{
    /** @param array<string, mixed> $attributes */
    public static function tenant(?string $code = null, array $attributes = []): Tenant
    {
        return Tenant::factory()->create(array_filter(['code' => $code], static fn (mixed $v): bool => $v !== null) + $attributes);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function in(string $tenantId, Closure $callback): mixed
    {
        return resolve(TenantContext::class)->runWith(new RequestContext(tenantId: $tenantId), $callback);
    }

    /** @param array<string, mixed> $attributes */
    public static function user(string $tenantId, array $attributes = []): UserAccount
    {
        return self::in($tenantId, static fn (): UserAccount => UserAccount::factory()->create($attributes));
    }

    /** @param list<string> $permissions */
    public static function role(string $tenantId, string $key, array $permissions, bool $system = false): Role
    {
        return self::in($tenantId, static function () use ($key, $permissions, $system): Role {
            $role = Role::factory()->create(['role_key' => $key, 'system' => $system]);
            $role->syncPermissions($permissions);

            return $role;
        });
    }

    /** @param array<string, mixed> $attributes */
    public static function assign(string $tenantId, string $userId, string $roleId, ScopeType $scope = ScopeType::Tenant, ?string $scopeId = null, array $attributes = []): RoleAssignment
    {
        return self::in($tenantId, static fn (): RoleAssignment => RoleAssignment::factory()->create([
            'user_id' => $userId, 'role_id' => $roleId, 'scope_type' => $scope, 'scope_id' => $scopeId, ...$attributes,
        ]));
    }

    /**
     * A session and an access token for it, as a sign-in would make them.
     *
     * @param  list<string>  $amr
     * @return array{token: string, session: UserSession}
     */
    public static function signIn(string $tenantId, string $userId, ?string $assignmentId = null, array $amr = ['otp']): array
    {
        $session = self::in($tenantId, static fn (): UserSession => UserSession::factory()->create([
            'user_id' => $userId, 'active_assignment_id' => $assignmentId,
        ]));
        $token = resolve(TokenService::class)->issueAccessToken($userId, $tenantId, $assignmentId, $session->id, $amr)->value;

        return ['token' => $token, 'session' => $session];
    }

    /**
     * A tenant with one user holding a role of `$permissions` over the whole tenant, signed in.
     *
     * @param  list<string>  $permissions
     * @return array{tenant: Tenant, user: UserAccount, role: Role, assignment: RoleAssignment, token: string, session: UserSession}
     */
    public static function signedIn(array $permissions = ['*'], string $roleKey = 'owner', ?string $code = null): array
    {
        $tenant = self::tenant($code);
        $user = self::user($tenant->id);
        $role = self::role($tenant->id, $roleKey, $permissions, true);
        $assignment = self::assign($tenant->id, $user->id, $role->id);

        return ['tenant' => $tenant, 'user' => $user, 'role' => $role, 'assignment' => $assignment, ...self::signIn($tenant->id, $user->id, $assignment->id)];
    }
}
