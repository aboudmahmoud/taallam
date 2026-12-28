<?php

declare(strict_types=1);

namespace App\Modules\Notification\Sms;

use App\Modules\Identity\Api\OtpSender;
use App\Modules\Notification\Api\SmsGateway;
use Illuminate\Support\Facades\Log;

/**
 * One-time codes by SMS, through the same gateway as every other message (Kotlin `SmsOtpSender`).
 * A code is worthless after minutes, so a failure is not retried: the person asks again.
 */
final readonly class SmsOtpSender implements OtpSender
{
    public function __construct(private SmsGateway $sms) {}

    public function send(string $destination, string $code, string $purpose, string $locale): void
    {
        if (! str_starts_with($destination, '+')) {
            Log::error("No channel delivers one-time codes to this kind of address ({$purpose})");

            return;
        }
        $text = match (true) {
            $purpose === 'PICKUP' && $locale === 'en' => "Ta'allam: the pickup code is {$code}. Show it only to the nursery.",
            $purpose === 'PICKUP' => "تعلّم: رمز استلام الطفل هو {$code}. أظهره لموظف الحضانة فقط.",
            $locale === 'en' => "Ta'allam: your code is {$code}. Do not share it with anyone.",
            default => "تعلّم: رمز التحقق هو {$code}. لا تشاركه مع أحد.",
        };
        $result = $this->sms->send($destination, $text);
        if (! $result->isSent()) {
            Log::warning("A one-time code ({$purpose}) was not sent: {$result->kind} {$result->reason}");
        }
    }
}
