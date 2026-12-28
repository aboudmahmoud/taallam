<?php

declare(strict_types=1);

namespace App\Modules\Grading\Consumers;

use App\Modules\Grading\Marks\MarkService;
use App\Modules\Grading\Support\Num;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;
use Illuminate\Support\Facades\Log;

/** Turns graded online attempts into marks (assessment → grading, ADR-0018; Kotlin `OnlineMarksListener`). */
final readonly class OnlineMarks implements OutboxConsumer
{
    public function __construct(private MarkService $marks) {}

    public static function name(): string
    {
        return 'grading.online-marks';
    }

    public static function eventTypes(): array
    {
        return ['assessment.attempt-graded'];
    }

    public function handle(OutboxMessage $message): void
    {
        $e = $message->data();
        $assessment = is_string($e['assessmentId'] ?? null) ? $e['assessmentId'] : null;
        $student = is_string($e['studentId'] ?? null) ? $e['studentId'] : null;
        if ($student === null) {
            return;
        }
        if (! $this->marks->recordOnline($assessment, $student, Num::of($e['score'] ?? 0), Num::of($e['maxScore'] ?? 0))) {
            Log::info('Attempt '.(is_string($e['attemptId'] ?? null) ? $e['attemptId'] : '?').' not recorded: no open assessment '.($assessment ?? 'null'));
        }
    }
}
