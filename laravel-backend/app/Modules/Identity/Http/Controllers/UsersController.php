<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\PersonType;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserStatus;
use App\Modules\Identity\Users\AssignmentView;
use App\Modules\Identity\Users\IdentityService;
use App\Modules\Identity\Users\PermissionCatalog;
use App\Modules\Identity\Users\RoleView;
use App\Modules\Identity\Users\UserView;
use App\Platform\Http\Binding;
use App\Platform\Http\Input;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Security\Authz;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Accounts, roles and role assignments (Kotlin `UsersController`, without the consents). */
final readonly class UsersController
{
    public function __construct(private IdentityService $identity) {}

    /**
     * `GET /api/v1/users?q=&cursor=&limit=` (id-ordered pages).
     *
     * @return CursorPage<UserView>
     */
    public function list(Request $request): CursorPage
    {
        $query = $request->validate(['q' => ['nullable', 'string'], 'cursor' => ['nullable', 'string'], 'limit' => ['nullable', 'integer']]);
        $all = $this->identity->searchUsers(Input::string($query, 'q'));
        $cursor = Input::string($query, 'cursor');
        $limit = max(1, min(200, (int) ($query['limit'] ?? 50)));
        $start = 0;
        if ($cursor !== null) {
            $start = count($all);
            foreach ($all as $i => $user) {
                if (strcmp($user->id, $cursor) > 0) {
                    $start = $i;
                    break;
                }
            }
        }
        $page = array_slice($all, $start, $limit);
        $last = end($page);
        $next = $start + count($page) < count($all) && $last !== false ? $last->id : null;

        return new CursorPage(array_map(static fn (UserAccount $u): UserView => new UserView($u), $page), $next);
    }

    /** `POST /api/v1/users` → 201. Roles given with the account also need identity:role:assign. */
    public function create(Request $request): JsonResponse
    {
        $body = $request->validate([
            'displayName' => ['required', 'string'],
            'phone' => ['nullable', 'string'],
            'email' => ['nullable', 'string'],
            'loginCode' => ['nullable', 'string'],
            'locale' => ['nullable', 'string'],
            'personType' => ['nullable', Rule::in(array_column(PersonType::cases(), 'value'))],
            'personId' => ['nullable', 'uuid'],
            'initialPassword' => ['nullable', 'string'],
            'roles' => ['nullable', 'array'],
            ...self::assignmentRules('roles.*.'),
        ]);
        /** @var list<array<string, mixed>> $roles */
        $roles = is_array($body['roles'] ?? null) ? array_values($body['roles']) : [];
        if ($roles !== []) {
            Authz::require('identity:role:assign');
        }
        // Deliberate deviation from Kotlin (whose create has no such guard): roles given with a new
        // account are checked like POST /users/{id}/role-assignments, before the account exists,
        // so nobody grants permissions they do not hold themself.
        foreach ($roles as $role) {
            $this->guardEscalation(strtolower((string) $role['roleId']));
        }
        $id = $this->identity->ensureUser(new EnsureUser(
            displayName: (string) $body['displayName'],
            phone: Input::string($body, 'phone'),
            email: Input::string($body, 'email'),
            loginCode: Input::string($body, 'loginCode'),
            initialPassword: Input::string($body, 'initialPassword'),
            locale: Input::string($body, 'locale') ?? 'ar',
            personType: PersonType::tryFrom(Input::string($body, 'personType') ?? ''),
            personId: self::uuid(Input::string($body, 'personId')),
        ));
        foreach ($roles as $role) {
            $this->assignFrom($id, $role);
        }

        return response()->json(new UserView($this->identity->getUser($id)), 201);
    }

    public function get(string $id): UserView
    {
        return new UserView($this->identity->getUser(strtolower($id)));
    }

    public function update(Request $request, string $id): UserView
    {
        $body = $request->validate([
            'displayName' => ['nullable', 'string'], 'phone' => ['nullable', 'string'], 'email' => ['nullable', 'string'],
            'locale' => ['nullable', 'string'], 'status' => ['nullable', Rule::in(array_column(UserStatus::cases(), 'value'))],
        ]);

        return new UserView($this->identity->updateUser(
            strtolower($id), Input::string($body, 'displayName'), Input::string($body, 'phone'), Input::string($body, 'email'),
            Input::string($body, 'locale'), UserStatus::tryFrom(Input::string($body, 'status') ?? ''), Versioning::expected($request),
        ));
    }

    /** @return list<AssignmentView> */
    public function assignments(string $id): array
    {
        $list = $this->identity->assignmentsOf(strtolower($id));
        $roles = $this->identity->rolesById(array_map(static fn (RoleAssignment $a): string => $a->role_id, $list));

        return array_map(static fn (RoleAssignment $a): AssignmentView => new AssignmentView($a, ($roles[$a->role_id] ?? null)?->role_key), $list);
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        $body = $request->validate(self::assignmentRules(''));
        $roleId = strtolower((string) $body['roleId']);
        $this->guardEscalation($roleId);
        $assignment = $this->assignFrom(strtolower($id), $body);

        return response()->json(new AssignmentView($assignment, ($this->identity->rolesById([$assignment->role_id])[$assignment->role_id] ?? null)?->role_key), 201);
    }

    public function revoke(string $id): Response
    {
        $this->identity->revokeAssignment(strtolower($id));

        return response()->noContent();
    }

    /** @return list<RoleView> */
    public function roles(): array
    {
        return array_map(static fn (Role $r): RoleView => new RoleView($r), $this->identity->listRoles());
    }

    public function createRole(Request $request): JsonResponse
    {
        $body = $this->roleBody($request);
        $this->guardPermissions($body['permissions']);

        return response()->json(new RoleView($this->identity->createRole($body['key'], $body['name'], $body['permissions'], $body['requiresMfa'])), 201);
    }

    public function updateRole(Request $request, string $id): RoleView
    {
        $body = $this->roleBody($request);
        $this->guardPermissions($body['permissions']);

        return new RoleView($this->identity->updateRole(strtolower($id), $body['name'], $body['permissions'], $body['requiresMfa'], Versioning::expected($request)));
    }

    public function deleteRole(string $id): Response
    {
        $this->identity->deleteRole(strtolower($id));

        return response()->noContent();
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return PermissionCatalog::all();
    }

    /** @return array<string, list<mixed>> */
    private static function assignmentRules(string $prefix): array
    {
        return [
            $prefix.'roleId' => ['required', 'uuid'],
            $prefix.'scopeType' => ['required', Rule::in(array_column(ScopeType::cases(), 'value'))],
            $prefix.'scopeId' => ['nullable', 'uuid'],
            $prefix.'validFrom' => ['nullable', 'date_format:Y-m-d'],
            $prefix.'validTo' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @param array<string, mixed> $a */
    private function assignFrom(string $userId, array $a): RoleAssignment
    {
        $from = Input::string($a, 'validFrom');
        $to = Input::string($a, 'validTo');

        return $this->identity->assign(
            $userId, strtolower((string) Input::string($a, 'roleId')), ScopeType::from((string) Input::string($a, 'scopeType')),
            self::uuid(Input::string($a, 'scopeId')),
            $from === null ? null : CarbonImmutable::parse($from), $to === null ? null : CarbonImmutable::parse($to),
        );
    }

    /**
     * @return array{key: string, name: array<string, string>, permissions: list<string>, requiresMfa: bool}
     */
    private function roleBody(Request $request): array
    {
        $body = $request->validate([
            'key' => ['required', 'string'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string'],
            'requiresMfa' => ['nullable', 'boolean'],
        ]);
        // Kotlin `LocalizedText`: `ar` is required (400 otherwise).
        $name = Binding::store(Binding::text($request->input('name')));
        /** @var list<string> $permissions */
        $permissions = array_values(array_unique(array_values($body['permissions'])));

        return ['key' => (string) $body['key'], 'name' => $name, 'permissions' => $permissions, 'requiresMfa' => (bool) ($body['requiresMfa'] ?? false)];
    }

    /** A user may only grant roles whose permissions they hold themselves (no privilege escalation). */
    private function guardEscalation(string $roleId): void
    {
        $role = $this->identity->rolesById([$roleId])[$roleId] ?? null;
        if ($role !== null) {
            $this->guardPermissions($role->permissions());
        }
    }

    /** @param list<string> $permissions */
    private function guardPermissions(array $permissions): void
    {
        foreach ($permissions as $p) {
            Authz::require($p);
        }
    }

    private static function uuid(?string $value): ?string
    {
        return $value === null ? null : strtolower($value);
    }
}
