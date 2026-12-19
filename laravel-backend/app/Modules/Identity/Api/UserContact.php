<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

/** How to reach a user (Kotlin `UserContact`): name, phone, email and language. */
final readonly class UserContact
{
    public function __construct(public string $userId, public string $displayName, public ?string $phone, public ?string $email, public string $locale) {}
}
