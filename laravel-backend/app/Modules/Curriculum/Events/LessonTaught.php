<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use Carbon\CarbonImmutable;

/** `curriculum.lesson-taught`: a teacher recorded a lesson as taught; analytics and the parent app use it. */
final readonly class LessonTaught extends AbstractDomainEvent
{
    public const string TYPE = 'curriculum.lesson-taught';

    public function __construct(
        string $tenantId,
        public string $planId,
        public string $lessonId,
        public string $classSectionId,
        public string $subjectId,
        public string $teacherId,
        public CarbonImmutable $taughtOn,
    ) {
        parent::__construct($tenantId, $planId);
    }

    public function aggregateType(): string
    {
        return 'TeachingPlan';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return [
            'planId' => $this->planId, 'lessonId' => $this->lessonId, 'classSectionId' => $this->classSectionId, 'subjectId' => $this->subjectId,
            'teacherId' => $this->teacherId, 'taughtOn' => $this->taughtOn->toDateString(),
        ];
    }
}
