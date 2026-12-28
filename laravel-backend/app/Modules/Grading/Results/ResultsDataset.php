<?php

declare(strict_types=1);

namespace App\Modules\Grading\Results;

use App\Modules\Academic\AcademicApi;
use App\Modules\Grading\Support\GradingAccess;
use App\Modules\People\PeopleApi;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantDB;
use stdClass;

/**
 * Published results (Kotlin `ResultsDataset`): one row per student, subject and period (an exam, a month, a term or the
 * year). Never a draft mark.
 */
final readonly class ResultsDataset implements Dataset
{
    public function __construct(private GradingAccess $access, private PeopleApi $people, private AcademicApi $academic) {}

    public function key(): string
    {
        return 'results';
    }

    public function label(): array
    {
        return ['ar' => 'النتائج المنشورة', 'en' => 'Published results'];
    }

    public function permission(): string
    {
        return 'grading:result:view';
    }

    public function dateField(): string
    {
        return 'publishedOn';
    }

    public function defaultDays(): int
    {
        return 365;
    }

    public function fields(): array
    {
        return [
            F::of('studentCode', 'كود الطالب', 'Student code'), F::of('student', 'الطالب', 'Student'), F::of('class', 'الفصل', 'Class'), F::of('subject', 'المادة', 'Subject'),
            F::of('periodKind', 'نوع الفترة', 'Period kind', F::ENUM, F::codes(['EXAM', 'امتحان', 'Exam'], ['MONTH', 'شهر', 'Month'], ['TERM', 'فصل دراسي', 'Term'], ['YEAR', 'سنة', 'Year'])),
            F::of('period', 'الفترة أو الامتحان', 'Period or exam'), F::of('publishedOn', 'تاريخ النشر', 'Published on', F::DATE),
            F::of('percent', 'النسبة', 'Percent', F::PERCENT), F::of('grade', 'التقدير', 'Grade'), F::of('rank', 'الترتيب', 'Rank', F::NUMBER),
            F::of('classAverage', 'متوسط الفصل', 'Class average', F::PERCENT),
            F::of('outcome', 'النتيجة', 'Outcome', F::ENUM, F::codes(['PASSED', 'ناجح', 'Passed'], ['FAILED', 'راسب', 'Failed'], ['INCOMPLETE', 'غير مكتمل', 'Incomplete'])),
            F::of('failures', 'رسوب', 'Failures', F::NUMBER),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        return TenantDB::transaction(fn (): array => $this->read($query));
    }

    /** @return list<array<string, mixed>> */
    private function read(DatasetQuery $query): array
    {
        $q = TenantDB::table('grading_result', 'r')
            ->leftJoin('grading_assessment as a', static fn ($j) => $j->on('a.id', '=', 'r.period_ref')->on('a.tenant_id', '=', 'r.tenant_id')->where('r.period_kind', '=', 'EXAM'))
            ->whereBetween('r.visible_from', [$query->from->toDateString(), $query->to->toDateString()]);
        // The same rule as the results screen: learners see themselves from the release day, teachers their groups, offices their branches and subjects.
        $kind = $this->access->scope()->kind;
        if ($kind === AccessScope::NONE) {
            return [];
        }
        if ($kind !== AccessScope::TENANT && $kind !== AccessScope::PLATFORM) {
            $learners = $this->access->learnerStudents();
            if ($learners !== null) {
                if ($learners === []) {
                    return [];
                }
                $q->whereIn('r.student_id', $learners)->where('r.visible_from', '<=', $this->access->today()->toDateString());
            } else {
                $mine = $this->access->teacherGroups();
                $teacher = $this->access->isTeacher();
                $seen = [];
                foreach (TenantDB::table('grading_result')->distinct()->get(['class_section_id', 'subject_id'])->all() as $p) {
                    $group = (string) $p->class_section_id;
                    $subject = (string) $p->subject_id;
                    $branch = $teacher ? null : $this->access->branchOfGroup($group);
                    if ($teacher ? in_array("{$group}|{$subject}", $mine, true) : ($branch !== null && $this->access->officeSees($branch, $subject))) {
                        $seen[] = [$group, $subject];
                    }
                }
                if ($seen === []) {
                    return [];
                }
                $q->where(static function ($w) use ($seen): void {
                    foreach ($seen as [$group, $subject]) {
                        $w->orWhere(static fn ($p) => $p->where('r.class_section_id', $group)->where('r.subject_id', $subject));
                    }
                });
            }
        }
        $raw = $q->orderBy('r.visible_from')->orderBy('r.class_section_id')->orderBy('r.subject_id')->orderByRaw('r.class_rank is null, r.class_rank')->orderBy('r.id')
            ->limit($query->maxRows + 1)->get(['r.*', 'a.title as exam_title'])->all();
        $students = [];
        foreach ($this->people->studentSummaries(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->student_id, $raw)))) as $s) {
            $students[$s->id] = $s;
        }
        $classes = $this->academic->classes(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->class_section_id, $raw))));
        $subjects = $this->academic->subjects(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->subject_id, $raw))));
        $periods = [];
        foreach ($raw as $r) {
            if ($r->exam_title === null && ! array_key_exists((string) $r->period_ref, $periods)) {
                $periods[(string) $r->period_ref] = $this->academic->gradingPeriod((string) $r->period_ref)?->name;
            }
        }

        return array_values(array_map(static function (stdClass $r) use ($students, $classes, $subjects, $periods): array {
            $passed = $r->passed === null ? null : (bool) $r->passed;
            $student = $students[(string) $r->student_id] ?? null;

            return [
                'periodKind' => $r->period_kind, 'period' => $r->exam_title !== null ? json_decode((string) $r->exam_title, true) : ($periods[(string) $r->period_ref] ?? null),
                'publishedOn' => substr((string) $r->visible_from, 0, 10), 'percent' => $r->percent === null ? null : (float) $r->percent, 'grade' => $r->letter,
                'rank' => $r->class_rank === null ? null : (int) $r->class_rank, 'classAverage' => $r->class_average === null ? null : (float) $r->class_average,
                'outcome' => match (true) {
                    $r->status === 'INCOMPLETE' => 'INCOMPLETE',
                    $passed === true => 'PASSED',
                    $passed === false => 'FAILED',
                    default => null,
                },
                'failures' => $passed === false ? 1 : 0,
                'studentCode' => $student?->studentCode, 'student' => $student?->fullName, 'class' => ($classes[(string) $r->class_section_id] ?? null)?->name,
                'subject' => ($subjects[(string) $r->subject_id] ?? null)?->name,
            ];
        }, $raw));
    }
}
