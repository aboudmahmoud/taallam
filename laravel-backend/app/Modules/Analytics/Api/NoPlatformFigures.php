<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Api;

use App\Platform\Http\Problems\NotFoundProblem;

/** Until the back office is installed there is no platform dashboard to show. */
final readonly class NoPlatformFigures implements PlatformFigures
{
    public function figures(): array
    {
        throw new NotFoundProblem('Dashboard', 'platform');
    }
}
