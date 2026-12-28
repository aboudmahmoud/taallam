<?php

declare(strict_types=1);

namespace App\Modules\People\Reading;

use App\Modules\People\Students\StudentScope;
use Illuminate\Database\Query\Builder;

/**
 * The caller's student scope as a condition on `people_student s` (and `people_enrollment e`, the open enrollment);
 * false when nothing is visible (Kotlin `StudentScope.sql`).
 */
final class StudentScopeSql
{
    private const string NONE = '00000000-0000-0000-0000-000000000000';

    public static function apply(Builder $q, StudentScope $scope): bool
    {
        switch ($scope->kind) {
            case StudentScope::ALL:
                return true;
            case StudentScope::BRANCHES:
                $q->whereIn('s.branch_id', $scope->branchIds);

                return $scope->branchIds !== [];
            case StudentScope::STUDENTS:
                $q->whereIn('s.id', $scope->studentIds);

                return $scope->studentIds !== [];
            case StudentScope::TEACHING:
                $q->where(static fn (Builder $w): Builder => $w->whereIn('e.class_section_id', $scope->classIds === [] ? [self::NONE] : $scope->classIds)
                    ->orWhereIn('s.id', $scope->studentIds === [] ? [self::NONE] : $scope->studentIds));

                return $scope->classIds !== [] || $scope->studentIds !== [];
            default:
                return false;
        }
    }

    /** The open enrollment of `s` as `e`. */
    public static function openEnrollment(Builder $q): Builder
    {
        return $q->leftJoin('people_enrollment as e', static function ($j): void {
            $j->on('e.student_id', '=', 's.id')->on('e.tenant_id', '=', 's.tenant_id')->whereNull('e.left_on')->whereNull('e.deleted_at');
        });
    }
}
