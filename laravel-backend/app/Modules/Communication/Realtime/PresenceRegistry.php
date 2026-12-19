<?php

declare(strict_types=1);

namespace App\Modules\Communication\Realtime;

use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;

/**
 * Who is connected (R23.3, Kotlin `PresenceRegistry`): one row per WebSocket session, refreshed by its gateway; a user
 * counts as online while a session was seen within 90 s, so a crashed gateway's rows expire by themselves. Offline
 * members get a push instead.
 */
final readonly class PresenceRegistry
{
    public const int ONLINE_SECONDS = 90;

    /**
     * Of $userIds, those online now (in the current tenant).
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function online(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return array_values(TenantDB::table('communication_presence')->whereIn('user_id', array_values(array_unique($userIds)))
            ->where('last_seen', '>', Instant::toDb(Instant::now()->modify('-'.self::ONLINE_SECONDS.' seconds')))
            ->distinct()->pluck('user_id')->map(static fn (mixed $v): string => (string) $v)->all());
    }
}
