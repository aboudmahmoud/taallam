<?php

declare(strict_types=1);

namespace App\Platform\Sync;

/**
 * Applies one offline op type. Throw a problem (e.g. DomainProblem) to reject the op with that problem code.
 * Modules tag implementations with {@see self::TAG}.
 */
interface SyncOpHandler
{
    public const string TAG = 'sync.handlers';

    public function type(): string;

    public function permission(): string;

    public function apply(SyncOpCommand $op): SyncOutcome;
}
