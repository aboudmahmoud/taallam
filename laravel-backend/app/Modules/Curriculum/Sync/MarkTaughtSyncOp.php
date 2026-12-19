<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Sync;

use App\Modules\Curriculum\Http\Controllers\TeachingController;
use App\Modules\Curriculum\Teaching\PlanService;
use App\Platform\Http\Binding;
use App\Platform\Sync\SyncOpCommand;
use App\Platform\Sync\SyncOpHandler;
use App\Platform\Sync\SyncOutcome;

/** Offline `curriculum.mark-taught` (R5.3): the op id is kept with the delivery, so a replay never records the lesson twice. */
final readonly class MarkTaughtSyncOp implements SyncOpHandler
{
    public function __construct(private PlanService $plans) {}

    public function type(): string
    {
        return 'curriculum.mark-taught';
    }

    public function permission(): string
    {
        return 'curriculum:plan:mark-taught';
    }

    public function apply(SyncOpCommand $op): SyncOutcome
    {
        $b = Binding::object($op->payload);

        return SyncOutcome::applied(TeachingController::delivery($this->plans->markTaught(
            Binding::uuid($b['planId'] ?? null), Binding::uuid($b['lessonId'] ?? null), Binding::date($b['taughtOn'] ?? null),
            Binding::optionalInt($b['periodNo'] ?? null), Binding::optionalString($b['notes'] ?? null), $op->opId,
        )));
    }
}
