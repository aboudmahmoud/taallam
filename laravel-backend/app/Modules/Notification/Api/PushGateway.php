<?php

declare(strict_types=1);

namespace App\Modules\Notification\Api;

/** Push channel port (R25.1, Kotlin `PushGateway`): FCM in production, a logging adapter in development. */
interface PushGateway
{
    public function send(PushMessage $message): SendResult;
}
