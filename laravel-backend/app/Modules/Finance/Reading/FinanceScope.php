<?php

declare(strict_types=1);

namespace App\Modules\Finance\Reading;

use App\Modules\Finance\Support\FinanceAccess;
use App\Platform\Security\ScopeResolver;
use Illuminate\Database\Query\Builder;

/** The invoices or payments (`x`) the caller may see, as {@see FinanceAccess::visible()} decides. */
final readonly class FinanceScope
{
    public function __construct(private ScopeResolver $scope) {}

    /** False when none. Teachers see no money. */
    public function apply(Builder $q): bool
    {
        $f = $this->scope->students(static fn (string $teacher): array => []);
        if ($f->isNothing() || $f->classIds !== null) {
            return false;
        }
        if ($f->branchIds !== null) {
            $q->whereIn('x.branch_id', $f->branchIds);
        }
        if ($f->studentIds !== null) {
            $q->whereIn('x.student_id', $f->studentIds);
        }

        return true;
    }
}
