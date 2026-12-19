<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use Carbon\CarbonImmutable;

/**
 * `attendance.recorded`: a class attendance session was taken or corrected (R9.1–R9.3). It carries the whole session as it
 * now stands, so a consumer replaces what it held for the session; replaying the events in order gives the current state.
 */
final readonly class AttendanceRecorded extends AbstractDomainEvent
{
    public const string TYPE = 'attendance.recorded';

    /** @param list<array{studentId: string, status: string, minutesLate: int|null}> $records */
    public function __construct(
        string $tenantId,
        public string $sessionId,
        public string $branchId,
        public string $classSectionId,
        public CarbonImmutable $onDate,
        public ?int $periodNo,
        public ?string $subjectId,
        public ?string $teacherId,
        public array $records,
    ) {
        parent::__construct($tenantId, $sessionId);
    }

    public function aggregateType(): string
    {
        return 'AttendanceSession';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return [
            'sessionId' => $this->sessionId, 'branchId' => $this->branchId, 'classSectionId' => $this->classSectionId, 'onDate' => $this->onDate->toDateString(),
            'periodNo' => $this->periodNo, 'subjectId' => $this->subjectId, 'teacherId' => $this->teacherId, 'records' => $this->records,
        ];
    }
}
