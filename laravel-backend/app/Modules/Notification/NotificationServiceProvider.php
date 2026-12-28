<?php

declare(strict_types=1);

namespace App\Modules\Notification;

use App\Modules\Identity\Api\OtpSender;
use App\Modules\Notification\Api\PushGateway;
use App\Modules\Notification\Api\SmsGateway;
use App\Modules\Notification\Console\SweepNotifications;
use App\Modules\Notification\Push\FcmPushGateway;
use App\Modules\Notification\Push\LoggingPushGateway;
use App\Modules\Notification\Sms\LoggingSmsGateway;
use App\Modules\Notification\Sms\MissingSmsGateway;
use App\Modules\Notification\Sms\SmsOtpSender;
use App\Modules\Notification\Usage\NotificationUsage;
use App\Modules\Tenancy\Api\UsageMeter;
use App\Platform\RunMode;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Channel adapters of the notification module (Kotlin `NotificationConfig`). No SMS provider is
 * chosen yet: messages are logged, except in production, where a one-time code in a log would
 * let its readers sign in as anyone; there they fail until a provider exists, or until
 * `taallam.notification.sms=log` asks for the log.
 */
final class NotificationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([NotificationUsage::class], UsageMeter::TAG);
        $this->app->singleton(function (): SmsGateway {
            $channel = trim((string) config('taallam.notification.sms', ''));

            return match (true) {
                $channel === 'log' || ($channel === '' && ! $this->app->make(RunMode::class)->guarded()) => new LoggingSmsGateway,
                $channel === '' => new MissingSmsGateway,
                default => throw new InvalidArgumentException("taallam.notification.sms is '{$channel}'; only 'log' exists until an SMS provider is chosen"),
            };
        });
        $this->app->singleton(OtpSender::class, SmsOtpSender::class);
        // FCM when a project and a key file (kept outside the repository) are configured; otherwise pushes are logged.
        $this->app->singleton(static function (): PushGateway {
            $project = trim((string) config('taallam.push.fcm.project_id', ''));
            $credentials = trim((string) config('taallam.push.fcm.credentials_file', ''));

            return $project !== '' && $credentials !== '' ? new FcmPushGateway($project, $credentials) : new LoggingPushGateway;
        });
    }

    public function boot(): void
    {
        // Scheduled in routes/console.php: the scheduler runs it as `artisan …`, so it must be registered.
        if ($this->app->runningInConsole()) {
            $this->commands([SweepNotifications::class]);
        }
    }
}
