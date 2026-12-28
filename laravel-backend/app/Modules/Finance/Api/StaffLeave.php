<?php

declare(strict_types=1);

namespace App\Modules\Finance\Api;

use Carbon\CarbonImmutable;

/** Implemented by the HR add-on (tagged {@see self::TAG}): payroll deducts unpaid leave and forgives absences covered by paid leave. */
interface StaffLeave
{
    public const string TAG = 'finance.staff-leave';

    /** @return list<StaffLeaveDays> */
    public function approved(CarbonImmutable $from, CarbonImmutable $to): array;
}
