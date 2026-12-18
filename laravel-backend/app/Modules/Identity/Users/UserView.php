<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Models\UserAccount;
use JsonSerializable;

/** Contract `User` (Kotlin `UserView`). */
final readonly class UserView implements JsonSerializable
{
    public function __construct(private UserAccount $user) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $u = $this->user;

        return [
            'id' => $u->id,
            'displayName' => $u->display_name,
            'phone' => $u->phone_e164,
            'email' => $u->email,
            'loginCode' => $u->login_code,
            'locale' => $u->locale,
            'status' => $u->status->value,
            'mfaEnabled' => $u->mfa_enabled,
            'personType' => $u->person_type?->value,
            'personId' => $u->person_id,
            'version' => $u->currentVersion(),
        ];
    }
}
