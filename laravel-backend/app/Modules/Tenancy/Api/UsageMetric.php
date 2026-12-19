<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

/** Kotlin `UsageMetric`. */
enum UsageMetric: string
{
    case ActiveStudents = 'ACTIVE_STUDENTS';
    case ActiveUsers = 'ACTIVE_USERS';
    case StorageBytes = 'STORAGE_BYTES';
    case SmsSent = 'SMS_SENT';
    case PdfRendered = 'PDF_RENDERED';
}
