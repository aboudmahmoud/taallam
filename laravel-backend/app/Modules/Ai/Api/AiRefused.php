<?php

declare(strict_types=1);

namespace App\Modules\Ai\Api;

use App\Platform\Http\Problems\DomainProblem;

/** The model declined the request. */
final class AiRefused extends DomainProblem
{
    public function __construct()
    {
        parent::__construct('ai-refused', 'The AI service declined this request');
    }
}
