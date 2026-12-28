<?php

declare(strict_types=1);

namespace App\Modules\Communication\Realtime;

use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;

/**
 * Who is connected (R23.3, Kotlin `PresenceRegistry`): one row per WebSocket session, refreshed by its gateway every
 * 30 s; a user counts as online while a session was seen within 90 s, so a crashed gateway's rows expire by themselves.
 * Offline members get a push instead.
 */
final readonly class PresenceRegistry
{
    public const int ONLINE_SECONDS = 90;

    /** A session opened (in its tenant's context). */
    public function connected(string $sessionId, string $userId): void
    {
        TenantDB::upsert('communication_presence', [
            'session_id' => $sessionId, 'user_id' => $userId, 'instance_id' => self::instance(), 'last_seen' => Instant::toDb(Instant::now()),
        ], ['session_id'], ['last_seen']);
    }

    public function disconnected(string $sessionId): void
    {
        TenantDB::table('communication_presence')->where('session_id', $sessionId)->delete();
    }

    /**
     * The gateway still holds these sessions; rows a day old are gone for good.
     *
     * @param  list<string>  $sessionIds
     */
    public function refresh(array $sessionIds): void
    {
        $now = Instant::now();
        if ($sessionIds !== []) {
            TenantDB::table('communication_presence')->whereIn('session_id', $sessionIds)->update(['last_seen' => Instant::toDb($now)]);
        }
        TenantDB::table('communication_presence')->where('last_seen', '<', Instant::toDb($now->modify('-1 day')))->delete();
    }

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

    /** This process, as the presence rows name it. */
    private static function instance(): string
    {
        static $id = null;

        return $id ??= gethostname().':'.getmypid();
    }
}
