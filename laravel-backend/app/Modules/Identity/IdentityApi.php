<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Api\UserContact;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserStatus;
use App\Modules\Identity\Users\IdentityService;

/**
 * Public interface of the identity module (Kotlin `IdentityApi`), used by people, admissions,
 * booking and platform modules. Every call runs in the caller's tenant.
 */
final readonly class IdentityApi
{
    public function __construct(private IdentityService $identity) {}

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
}
