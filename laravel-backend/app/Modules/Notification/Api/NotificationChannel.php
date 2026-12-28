<?php

declare(strict_types=1);

namespace App\Modules\Notification\Api;

enum NotificationChannel: string
{
    case Push = 'PUSH';
    case InApp = 'IN_APP';
    case Email = 'EMAIL';
    case Sms = 'SMS';
    case Whatsapp = 'WHATSAPP';
}
