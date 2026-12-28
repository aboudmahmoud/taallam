<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Api\ChatIdentity;
use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Api\UserContact;
use App\Modules\Identity\Auth\Signup;
use App\Modules\Identity\Auth\TokenPair;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserStatus;
use App\Modules\Identity\Tokens\TokenService;
use App\Modules\Identity\Users\IdentityService;
use App\Modules\Identity\Users\PermissionCatalog;
use App\Modules\Identity\Users\SystemRoles;
use Carbon\CarbonImmutable;

/**
 * Public interface of the identity module (Kotlin `IdentityApi`), used by people, admissions,
 * booking and platform modules. Every call runs in the caller's tenant.
 */
final readonly class IdentityApi
{
    public function __construct(private IdentityService $identity, private Signup $signup) {}

    /** Sends a one-time code to an E.164 phone or e-mail for `$purpose` (LOGIN, SIGNUP); returns the challenge id. */
    public function sendOtp(string $destination, string $purpose, string $locale): string
    {
        return $this->signup->sendOtp($destination, $purpose, $locale);
    }

    /** Verifies and consumes a code; returns the destination it was sent to, or throws `otp-invalid` (the attempt still counts). */
    public function verifyOtp(string $challengeId, string $code, string $purpose): string
    {
        return $this->signup->verifyOtp($challengeId, $code, $purpose);
    }

    /**
     * Starts a session for a user who has just been verified, in the context tenant.
     */
    public function issueTokens(string $userId, ?string $deviceName, ?string $ip): TokenPair
    {
        return $this->signup->issueTokens($userId, $deviceName, $ip);
    }

    /** Records consent given by `$grantedByUserId` (a guardian) for `$subjectUserId`; returns the consent id. */
    public function recordConsent(string $subjectUserId, string $grantedByUserId, string $purpose, string $policyVersion): string
    {
        return $this->signup->recordConsent($subjectUserId, $grantedByUserId, $purpose, $policyVersion);
    }

    /** Whether `$subjectUserId` has an unrevoked consent for `$purpose`. */
    public function hasConsent(string $subjectUserId, string $purpose): bool
    {
        return $this->signup->hasConsent($subjectUserId, $purpose);
    }

    /** Creates (or returns the existing user with the same phone/email/login code). Returns the user id. */
    public function ensureUser(EnsureUser $request): string
    {
        return $this->identity->ensureUser($request);
    }

    public function grantSystemRole(string $userId, string $roleKey, ScopeType $scopeType, ?string $scopeId): string
    {
        return $this->identity->grantSystemRole($userId, $roleKey, $scopeType, $scopeId);
    }

    public function displayName(string $userId): ?string
    {
        return UserAccount::query()->find($userId)?->display_name;
    }

    /**
     * Name, phone, email and language of active or invited users (notifications).
     *
     * @param  list<string>  $userIds
     * @return array<string, UserContact>
     */
    public function contacts(array $userIds): array
    {
        $out = [];
        if ($userIds !== []) {
            $users = UserAccount::query()->whereIn('id', array_values(array_unique($userIds)))->whereIn('status', [UserStatus::Active, UserStatus::Invited])->orderBy('id')->get();
            foreach ($users as $u) {
                $out[$u->id] = new UserContact($u->id, $u->display_name, $u->phone_e164, $u->email, $u->locale);
            }
        }

        return $out;
    }

    /**
     * Accounts (not disabled) of people, by person (Kotlin `usersOfPersons`): a student's own login.
     *
     * @param  list<string>  $personIds
     * @return array<string, list<string>>
     */
    public function usersOfPersons(array $personIds): array
    {
        $out = [];
        if ($personIds !== []) {
            $users = UserAccount::query()->whereIn('person_id', array_values(array_unique($personIds)))->where('status', '!=', UserStatus::Disabled)->orderBy('id')->get(['id', 'person_id']);
            foreach ($users as $u) {
                $out[(string) $u->person_id][] = $u->id;
            }
        }

        return $out;
    }

    /**
     * Name, role keys held today and person of live (not disabled) accounts (Kotlin `chatIdentities`).
     *
     * @param  list<string>  $userIds
     * @return array<string, ChatIdentity>
     */
    public function chatIdentities(array $userIds): array
    {
        $ids = array_values(array_unique($userIds));
        if ($ids === []) {
            return [];
        }
        $today = self::today();
        $keys = [];
        $assignments = RoleAssignment::query()->whereIn('user_id', $ids)->whereNull('deleted_at')->get();
        $roles = Role::query()->whereIn('id', $assignments->pluck('role_id')->unique()->all())->whereNull('deleted_at')->pluck('role_key', 'id')->all();
        foreach ($assignments as $a) {
            if ($a->isActiveOn($today) && isset($roles[$a->role_id])) {
                $keys[$a->user_id][(string) $roles[$a->role_id]] = true;
            }
        }
        $out = [];
        foreach (UserAccount::query()->whereIn('id', $ids)->whereNull('deleted_at')->where('status', '!=', UserStatus::Disabled)->get() as $u) {
            $mine = array_map(strval(...), array_keys($keys[$u->id] ?? []));
            sort($mine);
            $out[$u->id] = new ChatIdentity($u->id, $u->display_name, $mine, $u->person_type, $u->person_id);
        }

        return $out;
    }

    /** The role key of one role assignment (the caller's active context), or null when it is gone. */
    public function roleKeyOf(string $assignmentId): ?string
    {
        $a = RoleAssignment::query()->whereKey($assignmentId)->whereNull('deleted_at')->first();
        $key = $a === null ? null : Role::query()->whereKey($a->role_id)->whereNull('deleted_at')->value('role_key');

        return $key === null ? null : (string) $key;
    }

    /**
     * Live accounts whose name, phone or e-mail contains $q, at most $limit (chat contacts for staff).
     *
     * @return list<string>
     */
    public function findUsers(string $q, int $limit): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $found = array_filter($this->identity->searchUsers($q), static fn (UserAccount $u): bool => $u->deleted_at === null && $u->status !== UserStatus::Disabled);

        return array_slice(array_values(array_map(static fn (UserAccount $u): string => $u->id, $found)), 0, max(1, min(100, $limit)));
    }

    /**
     * Users holding one of $roleKeys today, for the whole institution or (with $branchId) for that branch.
     *
     * @param  list<string>  $roleKeys
     * @return list<string>
     */
    public function usersWithRoles(array $roleKeys, ?string $branchId): array
    {
        return $this->holders($roleKeys, static fn (RoleAssignment $a): bool => $a->scope_type === ScopeType::Tenant
            || ($branchId !== null && $a->scope_type === ScopeType::Branch && $a->scope_id === $branchId));
    }

    /**
     * Users holding one of $roleKeys today, whatever the role covers.
     *
     * @param  list<string>  $roleKeys
     * @return list<string>
     */
    public function usersHoldingRoles(array $roleKeys): array
    {
        return $this->holders($roleKeys, static fn (RoleAssignment $a): bool => true);
    }

    /**
     * @param  list<string>  $roleKeys
     * @param  callable(RoleAssignment): bool  $covers
     * @return list<string>
     */
    private function holders(array $roleKeys, callable $covers): array
    {
        $wanted = $roleKeys === [] ? [] : Role::query()->whereIn('role_key', $roleKeys)->whereNull('deleted_at')->pluck('id')->all();
        if ($wanted === []) {
            return [];
        }
        $today = self::today();
        $users = [];
        foreach (RoleAssignment::query()->whereIn('role_id', $wanted)->whereNull('deleted_at')->orderBy('user_id')->get() as $a) {
            if ($a->isActiveOn($today) && $covers($a)) {
                $users[$a->user_id] = true;
            }
        }

        return array_map(strval(...), array_keys($users));
    }

    /**
     * A token for an operator inside a consenting institution that ends with the support session at the latest (Kotlin
     * `SupportTokens.issue`).
     *
     * @return array{accessToken: string, expiresIn: int}
     */
    public function issueSupportToken(string $operatorUserId, string $tenantId, string $supportSessionId, CarbonImmutable $until, CarbonImmutable $now): array
    {
        $t = resolve(TokenService::class)->issueSupportToken($operatorUserId, $tenantId, $supportSessionId, $until, $now);

        return ['accessToken' => $t->value, 'expiresIn' => $t->expiresInSeconds];
    }

    /**
     * What support access allows inside an institution (Kotlin `SupportTokens.permissions`).
     *
     * @return list<string>
     */
    public function supportPermissions(): array
    {
        return SystemRoles::supportPermissions(PermissionCatalog::all());
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay();
    }
}
