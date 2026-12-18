<?php

declare(strict_types=1);

namespace App\Modules\Notification\Sms;

use App\Modules\Notification\Api\SendResult;
use App\Modules\Notification\Api\SmsGateway;
use Illuminate\Support\Facades\Log;

/** Production without an SMS provider: nothing is sent, and the text (which may hold a one-time code) is not written anywhere. */
final class MissingSmsGateway implements SmsGateway
{
    public function __construct()
    {
        Log::error('No SMS provider is configured: nobody can sign in with a code, and guardians without the app get no messages');
    }

    public function send(string $phoneE164, string $text): SendResult
    {
        return SendResult::failed('no SMS provider is configured');
    }
}
