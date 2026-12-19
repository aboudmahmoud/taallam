<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Consumers;

use App\Modules\Attendance\Events\StudentAbsent;
use App\Modules\Attendance\Records\AttendanceService;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;
use Carbon\CarbonImmutable;

/**
 * Tells the guardians when a student is absent (R9.4, Kotlin `AbsenceNotifier`). Runs when the delayed
 * `attendance.student-absent` event is released, and checks once more that the student is still recorded absent that day.
 */
final readonly class AbsenceNotifier implements OutboxConsumer
{
    public function __construct(private AttendanceService $attendance, private PeopleApi $people, private NotificationApi $notifications) {}

    public static function name(): string
    {
        return 'attendance.absence-notifier';
    }

    public static function eventTypes(): array
    {
        return [StudentAbsent::TYPE];
    }

    public function handle(OutboxMessage $message): void
    {
        $payload = $message->data();
        $studentId = (string) ($payload['studentId'] ?? '');
        $date = (string) ($payload['onDate'] ?? '');
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
        if ($studentId === '' || ! $day instanceof CarbonImmutable || ! $this->attendance->isAbsent($studentId, $day)) {
            return;
        }
        $guardians = $this->people->guardianUsers([$studentId])[$studentId] ?? [];
        if ($guardians === []) {
            return;
        }
        $student = $this->people->studentSummaries([$studentId])[0] ?? null;
        if ($student === null) {
            return;
        }
        $this->notifications->notify(new NotificationRequest(
            $guardians, StudentAbsent::TYPE, NotificationCategory::Attendance,
            ['student.name' => $student->fullName['ar'] ?? '', 'date' => $day->format('d/m/Y')],
            "absence:{$studentId}:{$date}",
            "taallam://students/{$studentId}/attendance",
            payload: ['studentId' => $studentId, 'date' => $date],
        ));
    }
}
