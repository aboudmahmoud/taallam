<?php

declare(strict_types=1);

namespace App\Modules\Grading\Consumers;

use App\Modules\Documents\DocumentsApi;
use App\Modules\Grading\Cards\ReportCardService;
use App\Modules\Grading\Events\GradeAmended;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;
use Illuminate\Support\Facades\Log;

/** Reissues report cards when a published mark is amended (R18.3, Kotlin `ReportCardReissuer`). */
final readonly class ReportCardReissuer implements OutboxConsumer
{
    public function __construct(private ReportCardService $service, private DocumentsApi $documents) {}

    public static function name(): string
    {
        return 'grading.report-card-reissue';
    }

    public static function eventTypes(): array
    {
        return [GradeAmended::TYPE];
    }

    public function handle(OutboxMessage $message): void
    {
        if (! $this->documents->available()) {
            Log::warning("No PDF renderer: report cards are not reissued for event {$message->eventId}");

            return;
        }
        $e = $message->data();
        if (is_string($e['assessmentId'] ?? null) && is_string($e['studentId'] ?? null)) {
            $this->service->reissueAfterAmendment($e['assessmentId'], $e['studentId'], is_string($e['appealId'] ?? null) ? $e['appealId'] : null);
        }
    }
}
