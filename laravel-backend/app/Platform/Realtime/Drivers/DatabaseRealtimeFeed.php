<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Drivers;

use App\Platform\Realtime\RealtimeFeed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads {@see DatabaseRealtimeBus::TABLE} from where it started. Ids are handed out at insert but become visible at
 * commit, so a lower id can show up after a higher one: the feed remembers what it has seen above the last id without
 * a gap and waits a few seconds for a gap to fill (a rolled-back insert leaves one for good).
 */
final class DatabaseRealtimeFeed implements RealtimeFeed
{
    private const float GAP_SECONDS = 3.0;

    private int $floor;

    /** @var array<int, true> ids seen above the floor */
    private array $seen = [];

    private ?float $gapSince = null;

    private float $nextPurge;

    /** @param list<string> $channels */
    public function __construct(private readonly array $channels, private readonly int $keepSeconds)
    {
        $this->floor = (int) DB::table(DatabaseRealtimeBus::TABLE)->max('id');
        $this->nextPurge = microtime(true) + 60;
    }

    public function stream(): mixed
    {
        return null;
    }

    public function poll(): array
    {
        $rows = DB::table(DatabaseRealtimeBus::TABLE)->where('id', '>', $this->floor)->orderBy('id')->limit(1000)->get(['id', 'channel', 'payload']);
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            if (isset($this->seen[$id])) {
                continue;
            }
            $this->seen[$id] = true;
            if (in_array((string) $r->channel, $this->channels, true)) {
                $payload = json_decode((string) $r->payload, true);
                if (is_array($payload)) {
                    /** @var array<string, mixed> $payload */
                    $out[] = ['channel' => (string) $r->channel, 'payload' => $payload];
                }
            }
        }
        $this->advance();
        $this->purge();

        return $out;
    }

    public function close(): void {}

    private function advance(): void
    {
        while (isset($this->seen[$this->floor + 1])) {
            unset($this->seen[++$this->floor]);
        }
        if ($this->seen === []) {
            $this->gapSince = null;

            return;
        }
        $this->gapSince ??= microtime(true);
        if (microtime(true) - $this->gapSince >= self::GAP_SECONDS) {
            $this->floor = min(array_keys($this->seen)) - 1;
            $this->gapSince = null;
            $this->advance();
        }
    }

    private function purge(): void
    {
        if (microtime(true) < $this->nextPurge) {
            return;
        }
        $this->nextPurge = microtime(true) + 60;
        DB::table(DatabaseRealtimeBus::TABLE)->where('created_at', '<', CarbonImmutable::now('UTC')->subSeconds($this->keepSeconds)->format('Y-m-d H:i:s.u'))->delete();
    }
}
