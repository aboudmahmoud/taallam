<?php

declare(strict_types=1);

namespace App\Modules\Identity\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use DateTimeImmutable;

/** `identity.student-active`: a student used the app on a day for the first time (R27.1). */
final readonly class StudentActive extends AbstractDomainEvent
{
    public function __construct(string $tenantId, public string $studentId, public string $onDate, DateTimeImmutable $occurredAt)
    {
        parent::__construct($tenantId, $studentId, occurredAt: $occurredAt);
    }

    public function aggregateType(): string
    {
        return 'Student';
    }

    public function eventType(): string
    {
        return 'identity.student-active';
    }

    protected function data(): array
    {
        return ['studentId' => $this->studentId, 'onDate' => $this->onDate];
    }
}
