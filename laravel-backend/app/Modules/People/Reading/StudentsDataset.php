<?php

declare(strict_types=1);

namespace App\Modules\People\Reading;

use App\Modules\Academic\AcademicApi;
use App\Modules\People\Students\StudentScopes;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;
use App\Platform\Tenancy\TenantDB;
use stdClass;

/** The student register (Kotlin `StudentsDataset`): one row per student, with the current class and the primary guardian. */
final readonly class StudentsDataset implements Dataset
{
    public function __construct(private StudentScopes $scopes, private AcademicApi $academic, private TenancyApi $tenancy) {}

    public function key(): string
    {
        return 'students';
    }

    public function label(): array
    {
        return ['ar' => 'الطلاب', 'en' => 'Students'];
    }

    public function permission(): string
    {
        return 'people:student:view';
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
            F::of('code', 'كود الطالب', 'Student code'), F::of('name', 'اسم الطالب', 'Student name'),
            F::of('gender', 'النوع', 'Gender', F::ENUM, F::codes(['MALE', 'ذكر', 'Male'], ['FEMALE', 'أنثى', 'Female'])),
            F::of('birthDate', 'تاريخ الميلاد', 'Date of birth', F::DATE),
            F::of('status', 'الحالة', 'Status', F::ENUM, F::codes(
                ['APPLICANT', 'متقدم', 'Applicant'], ['ACTIVE', 'مقيد', 'Active'], ['WITHDRAWN', 'منسحب', 'Withdrawn'],
                ['TRANSFERRED', 'محوّل', 'Transferred'], ['GRADUATED', 'متخرج', 'Graduated'], ['ALUMNI', 'خريج', 'Alumni'])),
            F::of('branch', 'الفرع', 'Branch'), F::of('grade', 'الصف', 'Grade'), F::of('class', 'الفصل', 'Class'),
            F::of('enrolledOn', 'تاريخ القيد', 'Enrolled on', F::DATE), F::of('nationality', 'الجنسية', 'Nationality'),
            F::of('guardianName', 'ولي الأمر', 'Guardian', permission: 'people:guardian:view'),
            F::of('guardianPhone', 'هاتف ولي الأمر', 'Guardian phone', permission: 'people:guardian:view'),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        $q = StudentScopeSql::openEnrollment(TenantDB::table('people_student', 's'))->whereNull('s.deleted_at');
        if (! StudentScopeSql::apply($q, $this->scopes->current())) {
            return [];
        }
        $raw = $q->orderBy('s.student_code')->limit($query->maxRows + 1)
            ->get(['s.id', 's.student_code', 's.full_name', 's.gender', 's.birth_date', 's.status', 's.branch_id', 's.nationality', 'e.class_section_id', 'e.enrolled_on'])->all();
        $guardians = [];
        foreach (array_chunk(array_map(static fn (stdClass $r): string => (string) $r->id, $raw), 1000) as $ids) {
            $links = TenantDB::table('people_student_guardian', 'sg')
                ->join('people_guardian as g', static fn ($j) => $j->on('g.id', '=', 'sg.guardian_id')->on('g.tenant_id', '=', 'sg.tenant_id')->whereNull('g.deleted_at'))
                ->whereIn('sg.student_id', $ids)->whereNull('sg.deleted_at')
                ->orderByDesc('sg.is_primary')->oldest('sg.created_at')->orderBy('sg.id')->get(['sg.student_id', 'g.full_name', 'g.phone_e164'])->all();
            foreach ($links as $l) {
                $guardians[(string) $l->student_id] ??= $l;
            }
        }
        $branches = [];
        foreach ($this->tenancy->branches() as $b) {
            $branches[$b->id] = $b->name;
        }
        $classes = $this->academic->classes(array_values(array_unique(array_filter(array_map(static fn (stdClass $r): ?string => $r->class_section_id === null ? null : (string) $r->class_section_id, $raw)))));
        $grades = [];
        foreach ($classes as $c) {
            $grades[$c->gradeNodeId] ??= $this->academic->gradeNode($c->gradeNodeId)?->name;
        }

        return array_values(array_map(static function (stdClass $r) use ($branches, $classes, $grades, $guardians): array {
            $class = $r->class_section_id === null ? null : ($classes[(string) $r->class_section_id] ?? null);
            $g = $guardians[(string) $r->id] ?? null;

            return [
                'code' => (string) $r->student_code, 'name' => json_decode((string) $r->full_name, true), 'gender' => $r->gender,
                'birthDate' => substr((string) $r->birth_date, 0, 10), 'status' => $r->status, 'branch' => $branches[(string) $r->branch_id] ?? null,
                'nationality' => $r->nationality, 'enrolledOn' => $r->enrolled_on === null ? null : substr((string) $r->enrolled_on, 0, 10),
                'guardianName' => $g === null ? null : json_decode((string) $g->full_name, true), 'guardianPhone' => $g?->phone_e164,
                'class' => $class?->name, 'grade' => $class === null ? null : ($grades[$class->gradeNodeId] ?? null),
            ];
        }, $raw));
    }
}
