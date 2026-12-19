<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Events;

use App\Platform\Outbox\AbstractDomainEvent;

/**
 * An online attempt has its final score: every objective question auto-graded and every essay marked (Kotlin
 * `AttemptGraded`). The grading module turns it into a mark of the sitting's assessment; it is sent again when a teacher
 * re-marks an essay. `items` holds, per question, the marks and where it sits in the syllabus (ADR-0020); `chosen` is
 * the options picked, numbered as authored.
 *
 * @phpstan-type GradedItem array{examQuestionId: string, questionId: string, unitId: string|null, lessonId: string|null, objectiveId: string|null, earned: float, possible: float, answered: bool, chosen: list<int>}
 */
final readonly class AttemptGraded extends AbstractDomainEvent
{
    public const string TYPE = 'assessment.attempt-graded';

    /** @param list<GradedItem> $items */
    public function __construct(
        string $tenantId,
        public string $attemptId,
        public string $sittingId,
        public ?string $assessmentId,
        public string $studentId,
        public string $score,
        public string $maxScore,
        public ?string $examId,
        public ?string $subjectId,
        public array $items,
    ) {
        parent::__construct($tenantId, $attemptId);
    }

    public function aggregateType(): string
    {
        return 'Attempt';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return [
            'attemptId' => $this->attemptId, 'sittingId' => $this->sittingId, 'assessmentId' => $this->assessmentId, 'studentId' => $this->studentId,
            'score' => (float) $this->score, 'maxScore' => (float) $this->maxScore, 'examId' => $this->examId, 'subjectId' => $this->subjectId, 'items' => $this->items,
        ];
    }
}
