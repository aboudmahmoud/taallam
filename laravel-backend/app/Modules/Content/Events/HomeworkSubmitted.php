<?php

declare(strict_types=1);

namespace App\Modules\Content\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** A student handed in (or handed in again) a homework; for engagement analytics (Kotlin `HomeworkSubmitted`). */
final readonly class HomeworkSubmitted extends AbstractDomainEvent
{
    public const string TYPE = 'homework.submitted';

    public function __construct(
        string $tenantId,
        public string $homeworkId,
        public string $submissionId,
        public string $studentId,
        public string $subjectId,
        public CarbonImmutable $dueAt,
        public CarbonImmutable $submittedAt,
        public bool $late,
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
            'dueAt' => Instant::toJson($this->dueAt), 'submittedAt' => Instant::toJson($this->submittedAt), 'late' => $this->late,
        ];
    }
}
