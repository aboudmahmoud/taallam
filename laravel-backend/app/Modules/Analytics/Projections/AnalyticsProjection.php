<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Projections;

use App\Modules\Analytics\Warnings\EarlyWarnings;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;

/**
 * Feeds the read models from the live event stream (Kotlin `AnalyticsProjector.on`). Unlike Kotlin, a failure is
 * retried by the outbox delivery instead of being dropped: every handler is idempotent, and a rebuild still restores
 * the tables whatever happened.
 */
final readonly class AnalyticsProjection implements OutboxConsumer
{
    public function __construct(private AnalyticsProjector $projector, private EarlyWarnings $warnings) {}

    public static function name(): string
    {
        return 'analytics.projector';
    }

    public static function eventTypes(): array
    {
        return AnalyticsProjector::EVENTS;
    }

    public function handle(OutboxMessage $message): void
    {
        $students = $this->projector->apply($message);
        if ($students !== []) {
            $this->warnings->evaluate($students);
        }
    }
}
