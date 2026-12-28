<?php

declare(strict_types=1);

namespace App\Modules\Content\Consumers;

use App\Modules\Content\Events\HomeworkAssigned;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;

/** New homework reaches the students and their guardians (Kotlin `ContentNotifier.onAssigned`, R7.1). */
final readonly class HomeworkAssignedNotifier implements OutboxConsumer
{
    public function __construct(private ContentAudience $audience, private NotificationApi $notifications) {}

    public static function name(): string
    {
        return 'content.homework-notifier';
    }

    public static function eventTypes(): array
    {
        return [HomeworkAssigned::TYPE];
    }

    public function handle(OutboxMessage $message): void
    {
        $p = $message->data();
        $students = array_values(array_filter(is_array($p['studentIds'] ?? null) ? $p['studentIds'] : [], is_string(...)));
        $homework = (string) ($p['homeworkId'] ?? '');
        $users = $this->audience->studentsAndGuardians($students);
        if ($users === [] || $homework === '') {
            return;
        }
        $title = is_array($p['title'] ?? null) ? (string) ($p['title']['ar'] ?? '') : '';
        $this->notifications->notify(new NotificationRequest(
            $users, 'content.homework-assigned', NotificationCategory::Homework,
            ['homework.title' => $title, 'dueAt' => $this->audience->local((string) ($p['dueAt'] ?? 'now'))],
            "homework-assigned:{$homework}", "/homework/{$homework}", payload: ['homeworkId' => $homework],
        ));
    }
}
