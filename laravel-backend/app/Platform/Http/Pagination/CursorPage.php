<?php

declare(strict_types=1);

namespace App\Platform\Http\Pagination;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use JsonSerializable;

/**
 * A list response: `{"items": [...], "nextCursor": "…" | null}` (Kotlin `Page<T>`).
 * Not Laravel's `cursorPaginate()` envelope (`data`, `links`, `meta`).
 *
 * @template-covariant TItem
 */
final readonly class CursorPage implements JsonSerializable, Responsable
{
    /** @param list<TItem> $items */
    public function __construct(public array $items, public ?string $nextCursor) {}

    /**
     * @template TOut
     *
     * @param  callable(TItem): TOut  $map
     * @return CursorPage<TOut>
     */
    public function map(callable $map): self
    {
        return new self(array_map($map, $this->items), $this->nextCursor);
    }

    /** @return array{items: list<TItem>, nextCursor: ?string} */
    public function jsonSerialize(): array
    {
        return ['items' => $this->items, 'nextCursor' => $this->nextCursor];
    }

    public function toResponse($request): JsonResponse
    {
        return new JsonResponse($this, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
