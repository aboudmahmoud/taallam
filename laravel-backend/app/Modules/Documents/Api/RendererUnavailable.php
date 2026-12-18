<?php

declare(strict_types=1);

namespace App\Modules\Documents\Api;

use App\Platform\Http\Problems\DomainProblem;

final class RendererUnavailable extends DomainProblem
{
    public function __construct()
    {
        parent::__construct('renderer-unavailable', 'No PDF renderer is configured on this server');
    }
}
