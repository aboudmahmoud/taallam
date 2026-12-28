<?php

declare(strict_types=1);

namespace App\Modules\Grading\Consumers;

use App\Modules\Academic\AcademicApi;
use App\Modules\Grading\Events\GradesPublished;
use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\Grading\Models\Mark;
use App\Modules\Grading\Support\GradingAccess;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\PeopleApi;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;

/** Tells students and guardians that results are out, when they are released at once (R17.1, Kotlin `ResultsPublishedNotifier`). */
final readonly class ResultsPublishedNotifier implements OutboxConsumer
{
    public function __construct(private PeopleApi $people, private AcademicApi $academic, private NotificationApi $notifications, private GradingAccess $access) {}

    public static function name(): string
    {
        return 'grading.results-notifier';
    }

    public static function eventTypes(): array
    {
        return [GradesPublished::TYPE];
    }

    public function handle(OutboxMessage $message): void
    {
        $e = $message->data();
        $release = is_string($e['releaseOn'] ?? null) ? $e['releaseOn'] : null;
        if ($release !== null && $release > $this->access->today()->toDateString()) {
            return; // released later: the student sees it in the app on the day
        }
        $a = is_string($e['assessmentId'] ?? null) ? GradedAssessment::query()->find($e['assessmentId']) : null;
        if ($a === null) {
            return;
        }
        $students = array_values(array_map(strval(...), Mark::query()->where('assessment_id', $a->id)->pluck('student_id')->all()));
        $guardians = $this->people->guardianUsers($students);
        $selves = $this->people->studentUsers($students);
        $names = [];
        foreach ($this->people->studentSummaries($students) as $s) {
            /** @var StudentSummary $s */
            $names[$s->id] = (string) ($s->fullName['ar'] ?? '');
        }
        $subject = $this->academic->subject($a->subject_id)?->name['ar'] ?? '';
        foreach ($students as $st) {
            $users = array_values(array_unique([...($guardians[$st] ?? []), ...(isset($selves[$st]) ? [$selves[$st]] : [])]));
            if ($users === []) {
                continue;
            }
            $this->notifications->notify(new NotificationRequest(
                $users, 'grading.results-published', NotificationCategory::Grades,
                ['student.name' => $names[$st] ?? '', 'assessment.title' => (string) ($a->title['ar'] ?? ''), 'subject.name' => $subject],
                dedupKey: "results:{$a->id}:{$st}", deepLink: "taallam://results?assessmentId={$a->id}", payload: ['assessmentId' => $a->id, 'studentId' => $st],
            ));
        }
    }
}
