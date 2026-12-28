<?php

declare(strict_types=1);

namespace App\Modules\People\Reading;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use stdClass;

/** Staff records without pay (Kotlin `StaffDataset`). */
final readonly class StaffDataset implements Dataset
{
    public function __construct(private TenancyApi $tenancy, private ScopeResolver $dataScope, private TenantContext $context) {}

    public function key(): string
    {
        return 'staff';
    }

    public function label(): array
    {
        return ['ar' => 'الموظفون', 'en' => 'Staff'];
    }

    public function permission(): string
    {
        return 'people:staff:view';
    }

    public function dateField(): ?string
    {
        return null;
    }

    public function defaultDays(): int
    {
        return 365;
    }

    public function fields(): array
    {
        return [
            F::of('code', 'كود الموظف', 'Staff code'), F::of('name', 'الاسم', 'Name'), F::of('jobTitle', 'الوظيفة', 'Job title'), F::of('branch', 'الفرع', 'Branch'),
            F::of('phone', 'الهاتف', 'Phone'), F::of('email', 'البريد الإلكتروني', 'E-mail'), F::of('maxWeeklyPeriods', 'أقصى حصص أسبوعية', 'Max weekly periods', F::NUMBER),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        $q = TenantDB::table('people_staff')->whereNull('deleted_at');
        $kind = $this->context->require()->scope->kind;
        if ($kind === AccessScope::BRANCHES || $kind === AccessScope::DEPARTMENT) {
            $branches = $this->dataScope->branches() ?? [];
            if ($branches === []) {
                return [];
            }
            $q->whereIn('branch_id', $branches);
        } elseif ($kind !== AccessScope::TENANT && $kind !== AccessScope::PLATFORM) {
            return [];
        }
        $names = [];
        foreach ($this->tenancy->branches() as $b) {
            $names[$b->id] = $b->name;
        }

        return array_values(array_map(static fn (stdClass $r): array => [
            'code' => (string) $r->staff_code, 'name' => json_decode((string) $r->full_name, true), 'jobTitle' => $r->job_title, 'branch' => $names[(string) $r->branch_id] ?? null,
            'phone' => $r->phone_e164, 'email' => $r->email, 'maxWeeklyPeriods' => $r->max_weekly_periods === null ? null : (int) $r->max_weekly_periods,
        ], $q->orderBy('staff_code')->limit($query->maxRows + 1)->get()->all()));
    }
}
