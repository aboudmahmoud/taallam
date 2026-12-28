<?php

declare(strict_types=1);

namespace App\Modules\Notification\Push;

use App\Modules\Notification\Api\PushGateway;
use App\Modules\Notification\Api\PushMessage;
use App\Modules\Notification\Api\SendResult;
use Illuminate\Support\Facades\Log;

/** Development adapter: logs that a push would be sent. Tokens are not logged in full. */
final class LoggingPushGateway implements PushGateway
{
    public function send(PushMessage $message): SendResult
    {
        Log::info('[push] to …'.substr($message->token, -6).": {$message->title} — {$message->body}");

        return SendResult::sent('log');
    }
}
