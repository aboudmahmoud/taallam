<?php

declare(strict_types=1);

namespace App\Modules\Files\Api;

enum FileStatus: string
{
    case PendingUpload = 'PENDING_UPLOAD';
    case Scanning = 'SCANNING';
    case Ready = 'READY';
    case Rejected = 'REJECTED';
}
