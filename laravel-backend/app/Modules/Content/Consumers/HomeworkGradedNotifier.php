<?php

declare(strict_types=1);

namespace App\Modules\Content\Consumers;

use App\Modules\Content\Events\HomeworkGraded;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;

/** A graded submission reaches the student and their guardians (Kotlin `ContentNotifier.onGraded`, R7.3). */
final readonly class HomeworkGradedNotifier implements OutboxConsumer
{
    public function __construct(private ContentAudience $audience, private PeopleApi $people, private NotificationApi $notifications) {}

    public static function name(): string
    {
        return 'content.homework-graded-notifier';
    }

    public static function eventTypes(): array
    {
        return [HomeworkGraded::TYPE];
    }

    public function handle(OutboxMessage $message): void
    {
        $p = $message->data();
        $student = (string) ($p['studentId'] ?? '');
        $homework = (string) ($p['homeworkId'] ?? '');
        $users = $student === '' ? [] : $this->audience->studentsAndGuardians([$student]);
        if ($users === []) {
            return;
        }
        $name = $this->people->studentSummaries([$student])[0]->fullName['ar'] ?? '';
        $this->notifications->notify(new NotificationRequest(
            $users, 'content.homework-graded', NotificationCategory::Homework,
            ['student.name' => $name, 'marks' => ContentAudience::number($p['marks'] ?? 0), 'maxMarks' => ContentAudience::number($p['maxMarks'] ?? 0)],
            'homework-graded:'.(($p['submissionId'] ?? '')).':'.(($p['gradedAt'] ?? '')), "/homework/{$homework}",
            payload: ['homeworkId' => $homework, 'studentId' => $student],
        ));
    }
}
