<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

enum UserStatus: string
{
    case Invited = 'INVITED';
    case Active = 'ACTIVE';
    case Locked = 'LOCKED';
    case Disabled = 'DISABLED';
}
