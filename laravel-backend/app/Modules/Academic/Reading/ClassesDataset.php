<?php

declare(strict_types=1);

namespace App\Modules\Academic\Reading;

use App\Modules\Academic\AcademicStructure;
use App\Modules\Academic\Api\EnrollmentCounter;
use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\ClassSection;
use App\Modules\Academic\Models\StructureNode;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;

/** Classes of the years that are not closed, with how full they are (Kotlin `ClassesDataset`). */
final readonly class ClassesDataset implements Dataset
{
    public function __construct(private AcademicStructure $structure, private TenancyApi $tenancy) {}

    public function key(): string
    {
        return 'classes';
    }

    public function label(): array
    {
        return ['ar' => 'الفصول', 'en' => 'Classes'];
    }

    public function permission(): string
    {
        return 'academic:class:view';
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
            F::of('code', 'كود الفصل', 'Class code'), F::of('name', 'الفصل', 'Class'), F::of('grade', 'الصف', 'Grade'), F::of('branch', 'الفرع', 'Branch'),
            F::of('year', 'السنة الدراسية', 'Academic year'), F::of('capacity', 'السعة', 'Capacity', F::NUMBER), F::of('enrolled', 'المقيدون', 'Enrolled', F::NUMBER),
            F::of('free', 'الأماكن المتاحة', 'Free places', F::NUMBER),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        $list = $this->structure->listClasses(null, null, null);
        $years = AcademicYear::query()->whereIn('id', array_values(array_unique(array_map(static fn (ClassSection $c): string => $c->academic_year_id, $list))))->get()->keyBy('id')->all();
        $grades = StructureNode::query()->whereIn('id', array_values(array_unique(array_map(static fn (ClassSection $c): string => $c->grade_node_id, $list))))->get()->keyBy('id')->all();
        $branches = [];
        foreach ($this->tenancy->branches() as $b) {
            $branches[$b->id] = $b->name;
        }
        $open = array_slice(array_values(array_filter($list, static fn (ClassSection $c): bool => ($years[$c->academic_year_id] ?? null)?->status !== 'CLOSED')), 0, $query->maxRows + 1);
        $enrolled = app()->bound(EnrollmentCounter::class) ? resolve(EnrollmentCounter::class)->enrolledCounts(array_map(static fn (ClassSection $c): string => $c->id, $open)) : [];

        return array_map(static function (ClassSection $c) use ($years, $grades, $branches, $enrolled): array {
            $n = $enrolled[$c->id] ?? 0;
            $grade = $grades[$c->grade_node_id] ?? null;

            return [
                'code' => $c->code, 'name' => $c->name, 'grade' => $grade?->name, 'branch' => $grade === null ? null : ($branches[$grade->branch_id] ?? null),
                'year' => ($years[$c->academic_year_id] ?? null)?->name, 'capacity' => $c->capacity, 'enrolled' => $n, 'free' => $c->capacity === null ? null : $c->capacity - $n,
            ];
        }, $open);
    }
}
