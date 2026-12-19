<?php

declare(strict_types=1);

namespace App\Platform\Sync;

use JsonSerializable;

/** One page of changes for a collection (contract schema SyncPage). */
final readonly class SyncPage implements JsonSerializable
{
    /**
     * @param  list<mixed>  $items
     * @param  list<string>  $tombstones
     */
    public function __construct(public array $items, public array $tombstones, public string $nextCursor, public bool $hasMore) {}

    /** @return array{items: list<mixed>, tombstones: list<string>, nextCursor: string, hasMore: bool} */
    public function jsonSerialize(): array
    {
        return ['items' => $this->items, 'tombstones' => $this->tombstones, 'nextCursor' => $this->nextCursor, 'hasMore' => $this->hasMore];
    }
}
