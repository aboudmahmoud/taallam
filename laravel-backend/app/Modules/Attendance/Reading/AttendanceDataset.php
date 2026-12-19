<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Reading;

use App\Modules\Academic\AcademicApi;
use App\Modules\Attendance\Records\AttendanceService;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use stdClass;

/** One row per student and session (Kotlin `AttendanceDataset`): daily attendance, or each period where a school records periods. */
final readonly class AttendanceDataset implements Dataset
{
    public function __construct(
        private PeopleApi $people,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private TenancyApi $tenancy,
        private AttendanceService $service,
        private TenantContext $context,
    ) {}

    public function key(): string
    {
        return 'attendance';
    }

    public function label(): array
    {
        return ['ar' => 'الحضور والغياب', 'en' => 'Attendance'];
    }

    public function permission(): string
    {
        return 'attendance:record:view';
    }

    public function dateField(): string
    {
        return 'date';
    }

    public function defaultDays(): int
    {
        return 31;
    }

    public function fields(): array
    {
        return [
            F::of('date', 'التاريخ', 'Date', F::DATE), F::of('studentCode', 'كود الطالب', 'Student code'), F::of('student', 'الطالب', 'Student'),
            F::of('class', 'الفصل', 'Class'), F::of('branch', 'الفرع', 'Branch'), F::of('period', 'الحصة', 'Period', F::NUMBER), F::of('subject', 'المادة', 'Subject'),
            F::of('status', 'الحالة', 'Status', F::ENUM, F::codes(
                ['PRESENT', 'حاضر', 'Present'], ['ABSENT', 'غائب', 'Absent'], ['LATE', 'متأخر', 'Late'],
                ['EXCUSED', 'غياب بعذر', 'Excused'], ['EARLY_LEAVE', 'انصراف مبكر', 'Left early'])),
            F::of('minutesLate', 'دقائق التأخير', 'Minutes late', F::NUMBER),
            F::of('absences', 'غياب', 'Absences', F::NUMBER), F::of('presences', 'حضور', 'Attended', F::NUMBER),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        $q = TenantDB::table('attendance_session', 's')
            ->join('attendance_record as r', static fn ($j) => $j->on('r.session_id', '=', 's.id')->on('r.tenant_id', '=', 's.tenant_id')->whereNull('r.deleted_at'))
            ->whereNull('s.deleted_at')->whereBetween('s.on_date', [$query->from->toDateString(), $query->to->toDateString()]);
        $s = $this->context->require()->scope;
        switch ($s->kind) {
            case AccessScope::TENANT:
            case AccessScope::PLATFORM:
                break;
            case AccessScope::BRANCHES:
            case AccessScope::DEPARTMENT:
                if ($s->branchIds === []) {
                    return [];
                }
                $q->whereIn('s.branch_id', $s->branchIds);
                break;
            case AccessScope::ASSIGNMENTS:
                $teacher = $s->teacherId;
                $classes = $teacher === null ? [] : array_values(array_unique(array_filter([
                    ...array_map(static fn (AssignmentInfo $a): ?string => $a->classSectionId, $this->curriculum->activeAssignments($this->service->today(), $teacher)),
                    ...$this->academic->homeroomClasses($teacher),
                ])));
                if ($classes === []) {
                    return [];
                }
                $q->whereIn('s.class_section_id', $classes);
                break;
            case AccessScope::CHILDREN:
                if ($s->studentIds === []) {
                    return [];
                }
                $q->whereIn('r.student_id', $s->studentIds);
                break;
            case AccessScope::SELF:
                if ($s->personId === null) {
                    return [];
                }
                $q->where('r.student_id', $s->personId);
                break;
            default:
                return [];
        }
        $raw = $q->oldest('s.on_date')->orderBy('s.class_section_id')->orderBy('s.period_no')->orderBy('r.student_id')->limit($query->maxRows + 1)
            ->get(['s.on_date', 's.branch_id', 's.class_section_id', 's.period_no', 's.subject_id', 'r.student_id', 'r.status', 'r.minutes_late'])->all();
        $branches = [];
        foreach ($this->tenancy->branches() as $b) {
            $branches[$b->id] = $b->name;
        }
        $students = [];
        foreach ($this->people->studentSummaries(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->student_id, $raw)))) as $st) {
            $students[$st->id] = $st;
        }
        $classes = $this->academic->classes(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->class_section_id, $raw))));
        $subjects = $this->academic->subjects(array_values(array_unique(array_filter(array_map(static fn (stdClass $r): ?string => $r->subject_id === null ? null : (string) $r->subject_id, $raw)))));

        return array_values(array_map(static function (stdClass $r) use ($branches, $students, $classes, $subjects): array {
            $absent = $r->status === 'ABSENT' || $r->status === 'EXCUSED';
            $student = $students[(string) $r->student_id] ?? null;

            return [
                'date' => substr((string) $r->on_date, 0, 10), 'branch' => $branches[(string) $r->branch_id] ?? null, 'period' => $r->period_no === null ? null : (int) $r->period_no,
                'status' => $r->status, 'minutesLate' => $r->minutes_late === null ? null : (int) $r->minutes_late, 'absences' => $absent ? 1 : 0, 'presences' => $absent ? 0 : 1,
                'studentCode' => $student?->studentCode, 'student' => $student?->fullName, 'class' => ($classes[(string) $r->class_section_id] ?? null)?->name,
                'subject' => $r->subject_id === null ? null : ($subjects[(string) $r->subject_id] ?? null)?->name,
            ];
        }, $raw));
    }
}
