<?php

declare(strict_types=1);

namespace App\Modules\People\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use Carbon\CarbonImmutable;

/** `people.student-left`: withdrawal, transfer out or graduation. */
final readonly class StudentLeft extends AbstractDomainEvent
{
    public const string TYPE = 'people.student-left';

    public function __construct(string $tenantId, public string $studentId, public string $reason, public CarbonImmutable $effectiveOn)
    {
        parent::__construct($tenantId, $studentId);
    }

    public function aggregateType(): string
    {
        return 'Student';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return ['studentId' => $this->studentId, 'reason' => $this->reason, 'effectiveOn' => $this->effectiveOn->toDateString()];
    }
}
