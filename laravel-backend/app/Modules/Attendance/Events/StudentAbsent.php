<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use Carbon\CarbonImmutable;

/** `attendance.student-absent`: released after the correction delay when a student is still marked absent on a day; the guardians are told. */
final readonly class StudentAbsent extends AbstractDomainEvent
{
    public const string TYPE = 'attendance.student-absent';

    public function __construct(string $tenantId, public string $studentId, public CarbonImmutable $onDate)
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
        return ['studentId' => $this->studentId, 'onDate' => $this->onDate->toDateString()];
    }
}
