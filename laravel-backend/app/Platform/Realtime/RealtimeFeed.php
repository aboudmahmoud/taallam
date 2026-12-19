<?php

declare(strict_types=1);

namespace App\Platform\Realtime;

/** The receiving end of a {@see RealtimeBus}, for one gateway. */
interface RealtimeFeed
{
    /** @return resource|null a stream that becomes readable when events arrive, or null to be polled */
    public function stream(): mixed;

    /**
     * The events since the last call, oldest first; never waits.
     *
     * @return list<array{channel: string, payload: array<string, mixed>}>
     */
    public function poll(): array;

    public function close(): void;
}
