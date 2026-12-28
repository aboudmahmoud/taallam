<?php

declare(strict_types=1);

namespace App\Modules\Content\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** Homework was set for students (Kotlin `HomeworkAssigned`, R7.1). */
final readonly class HomeworkAssigned extends AbstractDomainEvent
{
    public const string TYPE = 'homework.assigned';

    /**
     * @param  array<string, string|null>  $title
     * @param  list<string>  $studentIds
     */
    public function __construct(
        string $tenantId,
        public string $homeworkId,
        public array $title,
        public CarbonImmutable $dueAt,
        public array $studentIds,
        public string $subjectId,
        public string $teacherId,
        public string $teachingAssignmentId,
        public ?string $classSectionId,
        public string $maxMarks,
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
            'homeworkId' => $this->homeworkId, 'title' => $this->title, 'dueAt' => Instant::toJson($this->dueAt), 'studentIds' => $this->studentIds,
            'subjectId' => $this->subjectId, 'teacherId' => $this->teacherId, 'teachingAssignmentId' => $this->teachingAssignmentId,
            'classSectionId' => $this->classSectionId, 'maxMarks' => (float) $this->maxMarks,
        ];
    }
}
