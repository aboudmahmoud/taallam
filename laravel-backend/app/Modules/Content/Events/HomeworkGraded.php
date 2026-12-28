<?php

declare(strict_types=1);

namespace App\Modules\Content\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** A submission was graded; the grading module (M16) records it under the homework category (Kotlin `HomeworkGraded`, R7.3). */
final readonly class HomeworkGraded extends AbstractDomainEvent
{
    public const string TYPE = 'homework.graded';

    /** The grading module records it under this category. */
    public const string CATEGORY = 'homework';

    public function __construct(
        string $tenantId,
        public string $homeworkId,
        public string $submissionId,
        public string $studentId,
        public string $subjectId,
        public string $teachingAssignmentId,
        public string $marks,
        public string $maxMarks,
        public CarbonImmutable $gradedAt,
    ) {
        parent::__construct($tenantId, $homeworkId);
    }

    public function aggregateType(): string
    {
        return 'Homework';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return [
            'homeworkId' => $this->homeworkId, 'submissionId' => $this->submissionId, 'studentId' => $this->studentId, 'subjectId' => $this->subjectId,
            'teachingAssignmentId' => $this->teachingAssignmentId, 'marks' => (float) $this->marks, 'maxMarks' => (float) $this->maxMarks,
            'gradedAt' => Instant::toJson($this->gradedAt),
        ];
    }
}
