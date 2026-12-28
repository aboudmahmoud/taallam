<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Events;

use App\Platform\Outbox\AbstractDomainEvent;

/** An exam passed review; its variants are frozen (Kotlin `ExamApproved`, R12.4). */
final readonly class ExamApproved extends AbstractDomainEvent
{
    public const string TYPE = 'assessment.exam-approved';

    /** @param array<string, string|null> $title */
    public function __construct(string $tenantId, public string $examId, public string $subjectId, public array $title, public ?string $authorId)
    {
        parent::__construct($tenantId, $examId);
    }

    public function aggregateType(): string
    {
        return 'Exam';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return ['examId' => $this->examId, 'subjectId' => $this->subjectId, 'title' => $this->title, 'authorId' => $this->authorId];
    }
}
