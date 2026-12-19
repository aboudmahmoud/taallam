<?php

declare(strict_types=1);

namespace App\Modules\Grading\Events;

use App\Platform\Outbox\AbstractDomainEvent;

/**
 * An assessment's marks were published (R15.2, Kotlin `GradesPublished`); learners see them from `releaseOn`. It carries
 * the marks themselves so analytics can build its read models from events alone (ADR-0020).
 *
 * @phpstan-type PublishedMark array{studentId: string, value: float|null, special: string|null}
 */
final readonly class GradesPublished extends AbstractDomainEvent
{
    public const string TYPE = 'grading.grades-published';

    /** @param list<PublishedMark> $marks */
    public function __construct(
        string $tenantId,
        public string $assessmentId,
        public string $subjectId,
        public string $groupId,
        public string $gradingPeriodId,
        public string $releaseOn,
        public ?string $teachingAssignmentId,
        public ?string $branchId,
        public ?string $academicYearId,
        public ?string $classSectionId,
        public ?string $electiveGroupId,
        public ?string $category,
        public ?string $heldOn,
        public ?float $maxMarks,
        public ?string $examId,
        public ?string $submittedAt,
        public ?string $publishedAt,
        public array $marks,
    ) {
        parent::__construct($tenantId, $assessmentId);
    }

    public function aggregateType(): string
    {
        return 'Assessment';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return [
            'assessmentId' => $this->assessmentId, 'subjectId' => $this->subjectId, 'groupId' => $this->groupId, 'gradingPeriodId' => $this->gradingPeriodId,
            'releaseOn' => $this->releaseOn, 'teachingAssignmentId' => $this->teachingAssignmentId, 'branchId' => $this->branchId, 'academicYearId' => $this->academicYearId,
            'classSectionId' => $this->classSectionId, 'electiveGroupId' => $this->electiveGroupId, 'category' => $this->category, 'heldOn' => $this->heldOn,
            'maxMarks' => $this->maxMarks, 'examId' => $this->examId, 'submittedAt' => $this->submittedAt, 'publishedAt' => $this->publishedAt, 'marks' => $this->marks,
        ];
    }
}
