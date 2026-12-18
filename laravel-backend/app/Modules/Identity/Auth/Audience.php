<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

/** The app a phone sign-in is for (ADR-0025, Kotlin `Audience`): the roles it serves. */
enum Audience: string
{
    case Student = 'STUDENT';
    case Parent = 'PARENT';

    /** @return list<string> */
    public function roleKeys(): array
    {
        return match ($this) {
            self::Student => ['student', 'external-learner'],
            self::Parent => ['parent'],
        };
    }
}
