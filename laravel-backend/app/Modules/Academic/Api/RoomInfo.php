<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** A room as other modules see it. */
final readonly class RoomInfo
{
    /**
     * @param  array<string, string>  $name
     */
    public function __construct(
        public string $id,
        public string $branchId,
        public string $code,
        public array $name,
        public ?int $capacity,
    ) {}
}
