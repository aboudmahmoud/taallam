<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** Implemented by the people module, which runs the year-end rollover saga (C13). Returns the job id. */
interface RolloverRunner
{
    public function start(string $fromYearId, RolloverCommand $command): string;
}
