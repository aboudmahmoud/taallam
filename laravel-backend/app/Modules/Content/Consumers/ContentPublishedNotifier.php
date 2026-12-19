<?php

declare(strict_types=1);

namespace App\Modules\Content\Consumers;

use App\Modules\Content\Events\ContentPublished;
use App\Modules\Content\Support\ContentAccess;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;

/** Newly published content reaches the students of the classes (Kotlin `ContentNotifier.onPublished`, R6.2). */
final readonly class ContentPublishedNotifier implements OutboxConsumer
{
    public function __construct(private ContentAudience $audience, private ContentAccess $access, private PeopleApi $people, private NotificationApi $notifications) {}

    public static function name(): string
    {
        return 'content.published-notifier';
    }

    public static function eventTypes(): array
    {
        return [ContentPublished::TYPE];
    }

    public function handle(OutboxMessage $message): void
    {
        $p = $message->data();
        $classes = array_values(array_filter(is_array($p['classIds'] ?? null) ? $p['classIds'] : [], is_string(...)));
        $content = (string) ($p['contentId'] ?? '');
        $students = $classes === [] ? [] : array_values(array_unique(array_merge([], ...array_values($this->people->rosters($classes, $this->access->today())))));
        $users = $this->audience->students($students);
        if ($users === [] || $content === '') {
            return;
        }
        $title = is_array($p['title'] ?? null) ? (string) ($p['title']['ar'] ?? '') : '';
        $version = is_numeric($p['versionNumber'] ?? null) ? (int) $p['versionNumber'] : 0;
        $this->notifications->notify(new NotificationRequest(
            $users, 'content.published', NotificationCategory::Homework,
            ['content.title' => $title, 'visibleFrom' => $this->audience->local((string) ($p['visibleFrom'] ?? 'now'))],
            "content-published:{$content}:{$version}", "/library/{$content}", payload: ['contentId' => $content],
        ));
    }
}
