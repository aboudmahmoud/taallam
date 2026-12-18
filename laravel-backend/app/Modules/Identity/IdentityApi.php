<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Models\UserAccount;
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
}
