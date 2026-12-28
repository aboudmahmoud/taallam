<?php

declare(strict_types=1);

namespace App\Modules\People\Api;

/** Kotlin `StaffInfo`. */
final readonly class StaffInfo
{
    /** @param array<string, string> $fullName */
    public function __construct(
        public string $id,
        public string $staffCode,
        public array $fullName,
        public string $branchId,
        public ?string $userId,
        public ?int $maxWeeklyPeriods,
    ) {}
}
