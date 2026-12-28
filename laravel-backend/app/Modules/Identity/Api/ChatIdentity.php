<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

/** Who a user is for chat (Kotlin `ChatIdentity`): name, the role keys they hold today, and the person behind the account. */
final readonly class ChatIdentity
{
    /** @param list<string> $roleKeys sorted */
    public function __construct(
        public string $userId,
        public string $displayName,
        public array $roleKeys,
        public ?PersonType $personType,
        public ?string $personId,
    ) {}
}
