<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\PersonType;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Auth\PasswordHasher;
use App\Modules\Identity\Auth\PasswordPolicy;
use App\Modules\Identity\Auth\Totp;
use App\Modules\Identity\Models\Consent;
use App\Modules\Identity\Models\ConsentPurpose;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserStatus;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Accounts, roles and role assignments of the context tenant (Kotlin `IdentityService`). */
final class IdentityService
{
    /** @var array<string, Role> system roles by tenant and key */
    private array $systemRoles = [];

    public function __construct(
        private readonly PasswordHasher $passwords,
        private readonly AuditTrail $audit,
        private readonly TenancyApi $tenancy,
        private readonly TenantContext $context,
        private readonly FieldEncryptor $encryptor,
        private readonly Totp $totp,
    ) {}

    /** @return list<Consent> newest first */
    public function consentsOf(string $subjectUserId): array
    {
        return array_values(Consent::query()->where('subject_user_id', $subjectUserId)->latest('granted_at')->orderByDesc('id')->get()->all());
    }

    public function grantConsent(string $subjectUserId, ConsentPurpose $purpose, string $policyVersion): Consent
    {
        return TenantDB::transaction(function () use ($subjectUserId, $purpose, $policyVersion): Consent {
            $consent = Consent::query()->create([
                'subject_user_id' => $subjectUserId,
                'granted_by_user_id' => $this->context->require()->requireUser(),
                'purpose' => $purpose,
                'policy_version' => $policyVersion,
                'granted_at' => CarbonImmutable::now(),
            ]);
            $this->audit->record('consent.granted', 'Consent', $consent->id, after: ['subject' => $subjectUserId, 'purpose' => $purpose->value]);

            return $consent;
        });
    }

    /** Only the person who granted it or its subject may withdraw a consent; to anyone else it does not exist. */
    public function revokeConsent(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $me = $this->context->require()->requireUser();
            $consent = Consent::query()->find($id);
            if ($consent === null || ($consent->granted_by_user_id !== $me && $consent->subject_user_id !== $me)) {
                throw new NotFoundProblem('Consent', $id);
            }
            $consent->revoked_at = CarbonImmutable::now();
            $consent->save();
            $this->audit->record('consent.revoked', 'Consent', $consent->id);
        });
    }

    /** Starts TOTP enrolment for the caller: a new secret (stored encrypted) and its otpauth URI. */
    public function startTotpEnrollment(string $issuer): string
    {
        return TenantDB::transaction(function () use ($issuer): string {
            $user = $this->getUser($this->context->require()->requireUser());
            $secret = $this->totp->generateSecret();
            $user->totp_secret = $this->encryptor->encrypt($secret);
            $user->mfa_enabled = false;
            $user->save();
            $label = self::javaUrlEncode($issuer.':'.($user->email ?? $user->phone_e164 ?? $user->login_code ?? 'null'));

            return "otpauth://totp/{$label}?secret={$secret}&issuer=".self::javaUrlEncode($issuer).'&digits=6&period=30';
        });
    }

    public function confirmTotpEnrollment(string $code): void
    {
        TenantDB::transaction(function () use ($code): void {
            $user = $this->getUser($this->context->require()->requireUser());
            $secret = $this->encryptor->decrypt($user->totp_secret) ?? throw new DomainProblem('mfa-not-started', 'Start enrollment first');
            if (! $this->totp->verify($secret, $code)) {
                throw new DomainProblem('mfa-invalid', 'Invalid code');
            }
            $user->mfa_enabled = true;
            $user->save();
            $this->audit->record('auth.mfa-enabled', 'User', $user->id);
        });
    }

    /** `java.net.URLEncoder.encode(…, UTF_8)`: as urlencode, but `*` stays as it is. */
    private static function javaUrlEncode(string $text): string
    {
        return str_replace('%2A', '*', urlencode($text));
    }

    /** Seeds the system roles for the context tenant (idempotent). */
    public function seedSystemRoles(): void
    {
        TenantDB::transaction(function (): void {
            $platform = $this->tenancy->tenantInfo($this->context->tenantId())?->code === TenancyApi::PLATFORM_CODE;
            foreach (SystemRoles::all() as $key => $template) {
                if (Role::query()->where('role_key', $key)->exists()) {
                    continue;
                }
                $role = Role::query()->create([
                    'role_key' => $key, 'name' => $template['name'], 'system' => true, 'requires_mfa' => $template['requiresMfa'],
                ]);
                $role->syncPermissions($key === 'owner' && $platform ? SystemRoles::PLATFORM_OWNER_PERMISSIONS : $template['permissions']);
            }
        });
    }

    public function findByLogin(string $login): ?UserAccount
    {
        $login = trim($login);

        return match (true) {
            str_starts_with($login, '+') => UserAccount::query()->where('phone_e164', $login)->first(),
            str_contains($login, '@') => UserAccount::query()->whereRaw('lower(email) = ?', [mb_strtolower($login)])->first(),
            default => UserAccount::query()->where('login_code', $login)->first(),
        };
    }

    /**
     * The owner of a new tenant (on `tenancy.tenant-provisioned`, and platform:ensure-operator): seeds the system
     * roles, creates the staff account (invited; signs in by phone code) and grants it the owner role. Idempotent.
     */
    public function provisionOwner(string $displayName, string $phone, ?string $email): string
    {
        return TenantDB::transaction(function () use ($displayName, $phone, $email): string {
            $this->seedSystemRoles();
            $ownerId = $this->ensureUser(new EnsureUser(displayName: $displayName, phone: $phone, email: $email, personType: PersonType::Staff));
            $this->grantSystemRole($ownerId, 'owner', ScopeType::Tenant, null);

            return $ownerId;
        });
    }

    /** Creates the account, or returns the existing one with the same phone, e-mail or login code. Returns the user id. */
    public function ensureUser(EnsureUser $request): string
    {
        return TenantDB::transaction(function () use ($request): string {
            $existing = ($request->phone !== null ? UserAccount::query()->where('phone_e164', $request->phone)->first() : null)
                ?? ($request->email !== null ? UserAccount::query()->whereRaw('lower(email) = ?', [mb_strtolower($request->email)])->first() : null)
                ?? ($request->loginCode !== null ? UserAccount::query()->where('login_code', $request->loginCode)->first() : null);
            if ($existing !== null) {
                return $existing->id;
            }

            // A person has one account. A student gets one with a login code on enrolment; a phone, an
            // e-mail or a password given later completes it, so what is sent to the student reaches
            // the account they actually sign in to.
            $own = $request->personId === null ? null : UserAccount::query()
                ->where('person_id', $request->personId)->orderBy('id')->get()
                ->first(static fn (UserAccount $u): bool => $u->person_type === $request->personType && $u->status !== UserStatus::Disabled);
            if ($own !== null) {
                if (($request->phone !== null && $own->phone_e164 !== null) || ($request->email !== null && $own->email !== null)) {
                    throw new ConflictProblem('person-has-account', 'This person already has an account. Change it instead of adding another');
                }
                if ($request->phone !== null) {
                    $own->phone_e164 = $request->phone;
                }
                if ($request->email !== null) {
                    $own->email = $request->email;
                }
                if ($request->initialPassword !== null && $own->password_hash === null) {
                    PasswordPolicy::validate($request->initialPassword);
                    $own->password_hash = $this->passwords->hash($request->initialPassword);
                }
                $own->save();
                $this->audit->record('user.contact-added', 'User', $own->id, after: ['phone' => $request->phone !== null, 'email' => $request->email !== null]);

                return $own->id;
            }

            if ($request->phone === null && $request->email === null && $request->loginCode === null) {
                throw new InvalidArgumentException('A user needs a phone, email or login code');
            }
            if ($request->phone !== null && preg_match('/^\+[1-9][0-9]{7,14}$/', $request->phone) !== 1) {
                throw new InvalidArgumentException('Phone must be E.164');
            }
            $hash = null;
            if ($request->initialPassword !== null) {
                PasswordPolicy::validate($request->initialPassword);
                $hash = $this->passwords->hash($request->initialPassword);
            }
            $user = UserAccount::query()->create([
                'display_name' => $request->displayName,
                'phone_e164' => $request->phone,
                'email' => $request->email,
                'login_code' => $request->loginCode,
                'locale' => $request->locale,
                'person_type' => $request->personType,
                'person_id' => $request->personId,
                'password_hash' => $hash,
                'status' => $request->initialPassword === null ? UserStatus::Invited : UserStatus::Active,
            ]);
            $this->audit->record('user.created', 'User', $user->id, after: ['displayName' => $user->display_name, 'personType' => $request->personType?->value]);

            return $user->id;
        });
    }

    /** Grants a system role (seeding the roles first if needed); idempotent for the same role and scope. Returns the assignment id. */
    public function grantSystemRole(string $userId, string $roleKey, ScopeType $scopeType, ?string $scopeId): string
    {
        return TenantDB::transaction(function () use ($userId, $roleKey, $scopeType, $scopeId): string {
            // System roles are looked up once per tenant and service instance: bulk imports grant them for every row.
            $key = $this->context->require()->requireTenant().'|'.$roleKey;
            $role = $this->systemRoles[$key] ?? Role::query()->where('role_key', $roleKey)->first();
            if ($role === null) {
                $this->seedSystemRoles();
                $role = Role::query()->where('role_key', $roleKey)->first() ?? throw new NotFoundProblem('Role', $roleKey);
            }
            $this->systemRoles[$key] = $role;
            $today = CarbonImmutable::now();
            $same = RoleAssignment::query()->where('user_id', $userId)->orderBy('id')->get()->first(
                static fn (RoleAssignment $a): bool => $a->role_id === $role->id && $a->scope_type === $scopeType && $a->scope_id === $scopeId && $a->isActiveOn($today),
            );

            // Module callers pass the id ensureUser just gave them (never a request value), so the user is not looked up again.
            return $same->id ?? $this->assignRole($userId, $role, $scopeType, $scopeId, $today, null, knownUser: true)->id;
        });
    }

    /** @return list<UserAccount> ordered by id */
    public function searchUsers(?string $q): array
    {
        $query = UserAccount::query()->orderBy('id');
        $q = $q === null ? '' : trim($q);
        if ($q !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
            $query->where(static fn ($w) => $w->whereRaw('lower(display_name) like lower(?)', [$like])
                ->orWhere('phone_e164', 'like', $like)
                ->orWhereRaw('lower(email) like lower(?)', [$like]));
        }

        return array_values($query->get()->all());
    }

    public function updateUser(string $id, ?string $displayName, ?string $phone, ?string $email, ?string $locale, ?UserStatus $status, ?int $expectedVersion): UserAccount
    {
        return TenantDB::transaction(function () use ($id, $displayName, $phone, $email, $locale, $status, $expectedVersion): UserAccount {
            $u = $this->getUser($id);
            Versioning::checkModel($u, $expectedVersion);
            $before = ['displayName' => $u->display_name, 'phone' => $u->phone_e164, 'email' => $u->email, 'status' => $u->status->value];
            $u->display_name = $displayName ?? $u->display_name;
            $u->phone_e164 = $phone ?? $u->phone_e164;
            $u->email = $email ?? $u->email;
            $u->locale = $locale ?? $u->locale;
            $u->status = $status ?? $u->status;
            $u->save();
            $this->audit->record('user.updated', 'User', $u->id, $before, ['displayName' => $u->display_name, 'phone' => $u->phone_e164, 'email' => $u->email, 'status' => $u->status->value]);

            return $u;
        });
    }

    /** @return list<Role> ordered by key */
    public function listRoles(): array
    {
        return array_values(Role::query()->with('permissionRows')->orderBy('role_key')->get()->all());
    }

    /**
     * @param  array<string, string>  $name
     * @param  list<string>  $permissions
     */
    public function createRole(string $key, array $name, array $permissions, bool $requiresMfa): Role
    {
        return TenantDB::transaction(function () use ($key, $name, $permissions, $requiresMfa): Role {
            if (Role::query()->where('role_key', $key)->exists()) {
                throw new ConflictProblem('role-key-taken', "Role {$key} exists");
            }
            self::validatePermissions($permissions);
            $role = Role::query()->create(['role_key' => $key, 'name' => $name, 'system' => false, 'requires_mfa' => $requiresMfa]);
            $role->syncPermissions($permissions);
            $sorted = array_values(array_unique($permissions));
            sort($sorted);
            $this->audit->record('role.created', 'Role', $role->id, after: ['key' => $key, 'permissions' => $sorted]);

            return $role;
        });
    }

    /**
     * @param  array<string, string>  $name
     * @param  list<string>  $permissions
     */
    public function updateRole(string $id, array $name, array $permissions, bool $requiresMfa, ?int $expectedVersion): Role
    {
        return TenantDB::transaction(function () use ($id, $name, $permissions, $requiresMfa, $expectedVersion): Role {
            $role = Role::query()->find($id) ?? throw new NotFoundProblem('Role', $id);
            Versioning::checkModel($role, $expectedVersion);
            if ($role->system && $role->role_key === 'owner') {
                throw new DomainProblem('system-role-locked', 'The owner role cannot be changed');
            }
            self::validatePermissions($permissions);
            $before = $role->permissions();
            $role->name = $name;
            $role->requires_mfa = $requiresMfa;
            // A change of the permissions alone is still a new version of the role.
            $role->updated_at = now();
            $role->save();
            $role->syncPermissions($permissions);
            $after = array_values(array_unique($permissions));
            sort($after);
            $this->audit->record('role.updated', 'Role', $role->id, ['permissions' => $before], ['permissions' => $after]);

            return $role;
        });
    }

    public function deleteRole(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $role = Role::query()->find($id) ?? throw new NotFoundProblem('Role', $id);
            if ($role->system) {
                throw new DomainProblem('system-role-locked', 'System roles cannot be deleted');
            }
            $role->delete();
            $this->audit->record('role.deleted', 'Role', $role->id);
        });
    }

    /** @return list<RoleAssignment> */
    public function assignmentsOf(string $userId): array
    {
        return array_values(RoleAssignment::query()->where('user_id', $userId)->orderBy('id')->get()->all());
    }

    public function revokeAssignment(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $assignment = RoleAssignment::query()->find($id) ?? throw new NotFoundProblem('RoleAssignment', $id);
            $assignment->valid_to = CarbonImmutable::now()->subDay()->startOfDay();
            $assignment->save();
            $assignment->delete();
            $this->audit->record('role.revoked', 'RoleAssignment', $assignment->id);
        });
    }

    /**
     * Roles by id, deleted ones too.
     *
     * @param  iterable<string>  $ids
     * @return array<string, Role>
     */
    public function rolesById(iterable $ids): array
    {
        $ids = [...$ids];

        return $ids === [] ? [] : Role::withTrashed()->with('permissionRows')->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    /** @param list<string> $permissions */
    private static function validatePermissions(array $permissions): void
    {
        foreach ($permissions as $p) {
            if (preg_match('/^(\*|[a-z-]+(:(\*|[a-z-]+)){0,2})$/', $p) !== 1) {
                throw new InvalidArgumentException("Invalid permission {$p}");
            }
        }
    }

    public function getUser(string $id): UserAccount
    {
        return UserAccount::query()->find($id) ?? throw new NotFoundProblem('User', $id);
    }

    public function assign(string $userId, string $roleId, ScopeType $scopeType, ?string $scopeId, ?CarbonImmutable $validFrom, ?CarbonImmutable $validTo): RoleAssignment
    {
        return TenantDB::transaction(function () use ($userId, $roleId, $scopeType, $scopeId, $validFrom, $validTo): RoleAssignment {
            $role = Role::query()->find($roleId) ?? throw new NotFoundProblem('Role', $roleId);

            return $this->assignRole($userId, $role, $scopeType, $scopeId, $validFrom, $validTo);
        });
    }

    private function assignRole(string $userId, Role $role, ScopeType $scopeType, ?string $scopeId, ?CarbonImmutable $validFrom, ?CarbonImmutable $validTo, bool $knownUser = false): RoleAssignment
    {
        return TenantDB::transaction(function () use ($userId, $role, $scopeType, $scopeId, $validFrom, $validTo, $knownUser): RoleAssignment {
            if (! $knownUser) {
                $this->getUser($userId);
            }
            if (in_array($scopeType, [ScopeType::Branch, ScopeType::Department], true) && $scopeId === null) {
                throw new DomainProblem('scope-required', "{$scopeType->value} scope needs a scopeId");
            }
            $assignment = RoleAssignment::query()->create([
                'user_id' => $userId, 'role_id' => $role->id, 'scope_type' => $scopeType, 'scope_id' => $scopeId,
                'valid_from' => ($validFrom ?? CarbonImmutable::now())->toDateString(), 'valid_to' => $validTo?->toDateString(),
            ]);
            $this->audit->record('role.assigned', 'RoleAssignment', $assignment->id, after: [
                'userId' => $userId, 'role' => $role->role_key, 'scope' => $scopeType->value, 'scopeId' => $scopeId,
            ]);

            return $assignment;
        });
    }
}
