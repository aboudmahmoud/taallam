<?php

declare(strict_types=1);

namespace App\Modules\People\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use Carbon\CarbonImmutable;

/** `people.student-enrolled`: new enrolment, admission, transfer or rollover. Finance assigns fees from it. */
final readonly class StudentEnrolled extends AbstractDomainEvent
{
    public const string TYPE = 'people.student-enrolled';

    public function __construct(
        string $tenantId,
        public string $studentId,
        public string $enrollmentId,
        public string $academicYearId,
        public string $classSectionId,
        public string $branchId,
        public CarbonImmutable $enrolledOn,
        public ?string $feeStructureId = null,
        public ?string $installmentPlanId = null,
    ) {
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
        return [
            'studentId' => $this->studentId,
            'enrollmentId' => $this->enrollmentId,
            'academicYearId' => $this->academicYearId,
            'classSectionId' => $this->classSectionId,
            'branchId' => $this->branchId,
            'enrolledOn' => $this->enrolledOn->toDateString(),
            'feeStructureId' => $this->feeStructureId,
            'installmentPlanId' => $this->installmentPlanId,
        ];
    }
}
