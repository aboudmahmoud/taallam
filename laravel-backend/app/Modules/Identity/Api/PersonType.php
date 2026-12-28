<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

enum PersonType: string
{
    case Student = 'STUDENT';
    case Guardian = 'GUARDIAN';
    case Staff = 'STAFF';
    case ExternalLearner = 'EXTERNAL_LEARNER';
}
