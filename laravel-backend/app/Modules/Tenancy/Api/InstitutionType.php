<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

enum InstitutionType: string
{
    case Nursery = 'NURSERY';
    case School = 'SCHOOL';
    case Tutoring = 'TUTORING';
    case University = 'UNIVERSITY';
}
