<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** A structure node (grade) as other modules see it. */
final readonly class GradeInfo
{
    /**
     * @param  array<string, string>  $name
     */
    public function __construct(
        public string $id,
        public string $branchId,
        public string $code,
        public array $name,
        public ?string $parentId,
    ) {}
}
