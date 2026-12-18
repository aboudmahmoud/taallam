<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Contracts;

/** Port implemented by the tenancy module (Kotlin `FeatureFlags`). */
interface FeatureFlags
{
    public function isEnabled(string $feature): bool;
}
