<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** A subject as other modules see it. */
final readonly class SubjectInfo
{
    /**
     * @param  array<string, string>  $name
     */
    public function __construct(
        public string $id,
        public string $code,
        public array $name,
        public string $category,
    ) {}
}
