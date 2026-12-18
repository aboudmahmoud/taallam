<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Auth\PasswordHasher;
use App\Modules\Identity\Auth\PasswordPolicy;
use App\Modules\Identity\Auth\Totp;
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
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Accounts, roles and role assignments of the context tenant (Kotlin `IdentityService`). */
final readonly class IdentityService
{
    public function __construct(
        private PasswordHasher $passwords,
        private AuditTrail $audit,
        private TenancyApi $tenancy,
        private TenantContext $context,
        private FieldEncryptor $encryptor,
        private Totp $totp,
    ) {}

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
            $role = Role::query()->where('role_key', $roleKey)->first();
            if ($role === null) {
                $this->seedSystemRoles();
                $role = Role::query()->where('role_key', $roleKey)->first() ?? throw new NotFoundProblem('Role', $roleKey);
            }
            $today = CarbonImmutable::now();
            $same = RoleAssignment::query()->where('user_id', $userId)->orderBy('id')->get()->first(
                static fn (RoleAssignment $a): bool => $a->role_id === $role->id && $a->scope_type === $scopeType && $a->scope_id === $scopeId && $a->isActiveOn($today),
            );

            return $same->id ?? $this->assign($userId, $role->id, $scopeType, $scopeId, $today, null)->id;
        });
    }

    public function getUser(string $id): UserAccount
    {
        return UserAccount::query()->find($id) ?? throw new NotFoundProblem('User', $id);
    }

    public function assign(string $userId, string $roleId, ScopeType $scopeType, ?string $scopeId, ?CarbonImmutable $validFrom, ?CarbonImmutable $validTo): RoleAssignment
    {
        return TenantDB::transaction(function () use ($userId, $roleId, $scopeType, $scopeId, $validFrom, $validTo): RoleAssignment {
            $this->getUser($userId);
            $role = Role::query()->find($roleId) ?? throw new NotFoundProblem('Role', $roleId);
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
