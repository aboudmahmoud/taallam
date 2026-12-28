<?php

declare(strict_types=1);

namespace App\Platform\Imports;

enum ImportRowOutcome: string
{
    case Created = 'CREATED';
    case Updated = 'UPDATED';
    case Skipped = 'SKIPPED';
}
