<?php

declare(strict_types=1);

namespace App\Modules\Finance\Reading;

use App\Modules\Academic\AcademicApi;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\People\PeopleApi;

/** Names of students and their classes for money rows (Kotlin `FinanceNames`); external payers have a name and no class. */
final readonly class FinanceNames
{
    public function __construct(private PeopleApi $people, private AcademicApi $academic, private FinanceAccess $access) {}

    /**
     * @param  list<string>  $ids
     * @return array<string, array{code: string|null, name: mixed, className: array<string, mixed>|null}>
     */
    public function holders(array $ids): array
    {
        $students = [];
        foreach ($this->people->studentSummaries($ids) as $s) {
            $students[$s->id] = $s;
        }
        $current = $this->people->currentClasses(array_keys($students));
        $classes = $this->academic->classes(array_values(array_unique(array_filter($current))));
        $out = [];
        foreach ($ids as $id) {
            $s = $students[$id] ?? null;
            $classId = $current[$id] ?? null;
            $out[$id] = $s !== null
                ? ['code' => $s->studentCode, 'name' => $s->fullName, 'className' => $classId === null ? null : ($classes[$classId] ?? null)?->name]
                : ['code' => null, 'name' => $this->access->external($id)?->displayName, 'className' => null];
        }

        return $out;
    }
}
