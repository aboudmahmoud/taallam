<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Api\ScopeDataProvider;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserSession;
use App\Modules\Identity\Models\UserStatus;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\AccessScope;
use Carbon\CarbonImmutable;

/**
 * Resolves permissions and data scope for (session, assignment) — Kotlin `IdentityContextResolver.load`.
 * Runs inside the token's tenant. Re-resolved on every request (03 §7): revoking a session, a
 * role or an assignment takes effect on the very next request (Kotlin cached for 15 s).
 *
 * Null means the token no longer stands for anyone (session revoked or expired, user deleted or
 * disabled, assignment withdrawn): the request is answered 401.
 */
final readonly class ContextResolver
{
    public function __construct(
        private ScopeDataProvider $scopeData,
        private TenancyApi $tenancy,
    ) {}

    public function load(string $userId, ?string $assignmentId, ?string $sessionId, ?CarbonImmutable $now = null): ?ResolvedContext
    {
        $now ??= CarbonImmutable::now();
        if ($sessionId !== null) {
            $session = UserSession::query()->find($sessionId);
            if ($session === null || ! $session->isValid($now) || $session->user_id !== $userId) {
                return null;
            }
        }

        $user = UserAccount::query()->find($userId);
        if ($user === null || $user->status === UserStatus::Disabled) {
            return null;
        }
        if ($assignmentId === null) {
            return new ResolvedContext([], AccessScope::self($user->person_id));
        }

        $assignment = RoleAssignment::query()->find($assignmentId);
        if ($assignment === null || $assignment->user_id !== $userId || ! $assignment->isActiveOn($now)) {
            return null;
        }
        $role = Role::query()->with('permissionRows')->find($assignment->role_id);
        if ($role === null) {
            return null;
        }

        $scope = $this->scope($assignment, $user->person_id);
        $permissions = $role->permissions();
        // Only the platform's own tenant can hold platform permissions, whatever a role says.
        $platform = array_any($permissions, static fn (string $p): bool => str_starts_with($p, 'platform:'))
            && $this->tenancy->tenantInfo($user->tenant_id)?->code === TenancyApi::PLATFORM_CODE;

        return new ResolvedContext(
            array_values(array_filter($permissions, static fn (string $p): bool => $platform || ! str_starts_with($p, 'platform:'))),
            $scope,
        );
    }

    /**
     * The person a scope refers to is the assignment's scope_id when set (a teacher who is also a
     * parent has one user but two persons), else the user's own person.
     */
    private function scope(RoleAssignment $assignment, ?string $personId): AccessScope
    {
        $person = $assignment->scope_id ?? $personId;

        return match ($assignment->scope_type) {
            ScopeType::Tenant => AccessScope::tenant(),
            ScopeType::Branch => AccessScope::branches($assignment->scope_id === null ? [] : [$assignment->scope_id]),
            ScopeType::Department => $assignment->scope_id === null
                ? AccessScope::none()
                : AccessScope::department(
                    $this->scopeData->departmentBranches($assignment->scope_id),
                    $this->scopeData->departmentSubjects($assignment->scope_id),
                ),
            ScopeType::Assignments => $person === null ? AccessScope::none() : AccessScope::assignments($person),
            ScopeType::Children => AccessScope::children($person === null ? [] : $this->scopeData->childrenOfGuardian($person)),
            ScopeType::Self => AccessScope::self($person),
        };
    }
}
