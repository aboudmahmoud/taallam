<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Reads one tenant's past events back from the outbox, in the order they happened, for read models that rebuild
 * themselves (Kotlin `AnalyticsRebuild`). Published or not: the outbox keeps every event.
 */
final readonly class OutboxReplay
{
    /** @param non-empty-list<string> $types */
    public function count(string $tenantId, array $types): int
    {
        return DB::table(OutboxWriter::TABLE)->where('tenant_id', $tenantId)->whereIn('event_type', $types)->count();
    }

    /**
     * The next page after `$after` (the last event of the previous page), oldest first.
     *
     * @param  non-empty-list<string>  $types
     * @return list<OutboxMessage>
     */
    public function page(string $tenantId, array $types, ?OutboxMessage $after, int $limit = 500): array
    {
        $q = DB::table(OutboxWriter::TABLE)->where('tenant_id', $tenantId)->whereIn('event_type', $types);
        if ($after !== null) {
            $at = $after->occurredAt;
            $q->where(static fn ($w) => $w->where('occurred_at', '>', $at)->orWhere(static fn ($x) => $x->where('occurred_at', $at)->where('id', '>', $after->eventId)));
        }

        return array_values(array_map(static fn (stdClass $r): OutboxMessage => new OutboxMessage(
            (string) $r->id, (string) $r->event_type, (string) $r->tenant_id, (string) $r->aggregate_type, (string) $r->aggregate_id,
            (string) $r->occurred_at, (string) $r->payload,
        ), $q->oldest('occurred_at')->orderBy('id')->limit($limit)->get()->all()));
    }
}
