<?php

declare(strict_types=1);

namespace App\Modules\Notification\Api;

enum NotificationPriority: string
{
    case Normal = 'NORMAL';
    case Critical = 'CRITICAL';
}
