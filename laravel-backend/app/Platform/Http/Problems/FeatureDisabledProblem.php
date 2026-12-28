<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/** The tenant has the feature switched off: 404 `feature-disabled` (05 §4). */
final class FeatureDisabledProblem extends ProblemException
{
    public function __construct(public readonly string $feature)
    {
        parent::__construct('feature-disabled', "Feature {$feature} is disabled");
    }

    public function status(): int
    {
        return 404;
    }
}
