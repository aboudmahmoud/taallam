<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** DEPARTMENT data scope of a structure node: its branch and the subjects offered in the grades beneath it. */
final readonly class DepartmentScope
{
    /**
     * @param  list<string>  $branchIds
     * @param  list<string>  $subjectIds
     */
    public function __construct(
        public array $branchIds,
        public array $subjectIds,
    ) {}
}
