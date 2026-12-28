<?php

declare(strict_types=1);

namespace App\Modules\Notification\Api;

/** SMS channel port (R25.1, Kotlin `SmsGateway`). */
interface SmsGateway
{
    public function send(string $phoneE164, string $text): SendResult;
}
