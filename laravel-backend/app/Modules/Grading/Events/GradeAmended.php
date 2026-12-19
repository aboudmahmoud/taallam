<?php

declare(strict_types=1);

namespace App\Modules\Grading\Events;

use App\Platform\Outbox\AbstractDomainEvent;

/** A published mark changed through an amendment (R18.3, Kotlin `GradeAmended`): totals, ranks and report cards are recomputed. */
final readonly class GradeAmended extends AbstractDomainEvent
{
    public const string TYPE = 'grading.grade-amended';

    public function __construct(
        string $tenantId,
        public string $markId,
        public string $assessmentId,
        public string $studentId,
        public ?float $oldValue,
        public ?float $newValue,
        public ?string $appealId,
        public ?string $newSpecial,
    ) {
        parent::__construct($tenantId, $markId);
    }

    public function aggregateType(): string
    {
        return 'Mark';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return [
            'markId' => $this->markId, 'assessmentId' => $this->assessmentId, 'studentId' => $this->studentId, 'oldValue' => $this->oldValue, 'newValue' => $this->newValue,
            'appealId' => $this->appealId, 'newSpecial' => $this->newSpecial,
        ];
    }
}
