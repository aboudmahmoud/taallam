<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use Carbon\CarbonImmutable;

/** `scheduling.timetable-published`: a timetable went live; devices refresh their offline timetable. */
final readonly class TimetablePublished extends AbstractDomainEvent
{
    public const string TYPE = 'scheduling.timetable-published';

    public function __construct(string $tenantId, public string $timetableId, public string $branchId, public CarbonImmutable $effectiveFrom)
    {
        parent::__construct($tenantId, $timetableId);
    }

    public function aggregateType(): string
    {
        return 'Timetable';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return ['timetableId' => $this->timetableId, 'branchId' => $this->branchId, 'effectiveFrom' => $this->effectiveFrom->toDateString()];
    }
}
