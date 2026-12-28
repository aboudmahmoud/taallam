<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

enum OtpPurpose: string
{
    case Login = 'LOGIN';
    case Signup = 'SIGNUP';
    case Mfa = 'MFA';
    case PasswordReset = 'PASSWORD_RESET';
    case Pickup = 'PICKUP';
}
