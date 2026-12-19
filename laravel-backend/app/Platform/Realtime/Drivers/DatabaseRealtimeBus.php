<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Drivers;

use App\Platform\Realtime\RealtimeBus;
use App\Platform\Realtime\RealtimeFeed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The realtime bus on the application's own database (the default; MySQL has no NOTIFY): publishers insert into
 * `platform_realtime_event`, every gateway reads the new rows each round. Runs with any number of gateways and no extra
 * service; the Redis bus does the same with less load.
 */
final readonly class DatabaseRealtimeBus implements RealtimeBus
{
    public const string TABLE = 'platform_realtime_event';

    public function __construct(private int $keepSeconds = 300) {}

    public function publish(string $channel, array $payload): void
    {
        DB::table(self::TABLE)->insert([
            'channel' => $channel, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function subscribe(array $channels): RealtimeFeed
    {
        return new DatabaseRealtimeFeed($channels, $this->keepSeconds);
    }
}
