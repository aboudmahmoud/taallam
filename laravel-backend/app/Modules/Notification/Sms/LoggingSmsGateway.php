<?php

declare(strict_types=1);

namespace App\Modules\Notification\Sms;

use App\Modules\Notification\Api\SendResult;
use App\Modules\Notification\Api\SmsGateway;
use Illuminate\Support\Facades\Log;

/** Development adapter: logs that an SMS would be sent, with the number masked (minors' guardians, Law 151/2020). */
final class LoggingSmsGateway implements SmsGateway
{
    public function send(string $phoneE164, string $text): SendResult
    {
        $masked = substr($phoneE164, 0, 4).str_repeat('*', max(strlen($phoneE164) - 7, 0)).substr($phoneE164, -3);
        Log::info("[sms] to {$masked}: {$text}");

        return SendResult::sent('log');
    }
}
