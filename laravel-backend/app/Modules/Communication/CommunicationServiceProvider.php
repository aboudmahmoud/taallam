<?php

declare(strict_types=1);

namespace App\Modules\Communication;

use App\Modules\Communication\Chat\ChatFileAccess;
use App\Modules\Communication\Console\PurgeChatMessages;
use App\Modules\Communication\Console\SendDueAnnouncements;
use App\Modules\Communication\Moderation\ChatExportFileAccess;
use App\Modules\Communication\Realtime\ChatRealtime;
use App\Modules\Files\Api\FileAccessResolver;
use App\Platform\Realtime\Gateway\RealtimeApplication;
use Illuminate\Support\ServiceProvider;

/** Chat, its safety rules, moderation and announcements (Kotlin module `communication`, M23–M25). */
final class CommunicationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ChatFileAccess::class, ChatExportFileAccess::class], FileAccessResolver::TAG);
        $this->app->singletonIf(RealtimeApplication::class, ChatRealtime::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PurgeChatMessages::class, SendDueAnnouncements::class]);
        }
    }
}
