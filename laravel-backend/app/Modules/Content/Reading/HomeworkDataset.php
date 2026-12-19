<?php

declare(strict_types=1);

namespace App\Modules\Content\Reading;

use App\Modules\Academic\AcademicApi;
use App\Modules\Content\Homework\HomeworkService;
use App\Modules\Content\Support\ContentAccess;
use App\Modules\People\PeopleApi;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/** Homework handed in and still missing (Kotlin `HomeworkDataset`): one row per student each homework was set for. */
final readonly class HomeworkDataset implements Dataset
{
    public function __construct(private HomeworkService $homework, private PeopleApi $people, private AcademicApi $academic, private ContentAccess $access) {}

    public function key(): string
    {
        return 'homework';
    }

    public function label(): array
    {
        return ['ar' => 'الواجبات والتسليمات', 'en' => 'Homework and submissions'];
    }

    public function permission(): string
    {
        return 'homework:submission:view';
    }

    public function dateField(): string
    {
        return 'dueOn';
    }

    public function defaultDays(): int
    {
        return 90;
    }

    public function fields(): array
    {
        return [
            F::of('homework', 'الواجب', 'Homework'), F::of('subject', 'المادة', 'Subject'), F::of('teacher', 'المعلم', 'Teacher'), F::of('class', 'الفصل', 'Class'),
            F::of('dueOn', 'موعد التسليم', 'Due on', F::DATE), F::of('studentCode', 'كود الطالب', 'Student code'), F::of('student', 'الطالب', 'Student'),
            F::of('status', 'حالة التسليم', 'Submission', F::ENUM, F::codes(
                ['MISSING', 'لم يُسلَّم', 'Missing'], ['SUBMITTED', 'سُلِّم', 'Handed in'], ['LATE', 'سُلِّم متأخرًا', 'Handed in late'],
                ['GRADED', 'مُصحَّح', 'Graded'], ['RETURNED', 'أُعيد للتعديل', 'Returned'])),
            F::of('submittedOn', 'تاريخ التسليم', 'Handed in on', F::DATE), F::of('marks', 'الدرجة', 'Marks', F::NUMBER), F::of('maxMarks', 'من', 'Out of', F::NUMBER),
            F::of('percent', 'النسبة', 'Percent', F::PERCENT), F::of('missing', 'غير مُسلَّم', 'Missing count', F::NUMBER),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        $zone = $this->access->zone();
        $start = static fn (CarbonImmutable $d): CarbonImmutable => CarbonImmutable::parse($d->toDateString(), $zone)->utc();

        return TenantDB::transaction(function () use ($query, $zone, $start): array {
            $list = $this->homework->targetsForReport($start($query->from), $start($query->to->addDay()), $query->maxRows + 1);
            $students = [];
            foreach ($this->people->studentSummaries(array_values(array_unique(array_column($list, 'studentId')))) as $s) {
                $students[$s->id] = $s;
            }
            $staff = $this->people->staff(array_values(array_unique(array_map(static fn (array $t): string => $t['homework']->teacher_id, $list))));
            $classes = $this->academic->classes(array_values(array_unique(array_filter(array_map(static fn (array $t): ?string => $t['homework']->class_section_id, $list)))));
            $subjects = $this->academic->subjects(array_values(array_unique(array_map(static fn (array $t): string => $t['homework']->subject_id, $list))));
            $day = static fn (?CarbonImmutable $at): ?string => $at?->setTimezone($zone)->toDateString();

            return array_map(static function (array $t) use ($students, $staff, $classes, $subjects, $day): array {
                $h = $t['homework'];
                $s = $t['submission'];
                $student = $students[$t['studentId']] ?? null;

                return [
                    'homework' => $h->title, 'subject' => ($subjects[$h->subject_id] ?? null)?->name, 'teacher' => ($staff[$h->teacher_id] ?? null)?->fullName,
                    'class' => $h->class_section_id === null ? null : ($classes[$h->class_section_id] ?? null)?->name, 'dueOn' => $day($h->due_at),
                    'studentCode' => $student?->studentCode, 'student' => $student?->fullName,
                    'status' => match (true) {
                        $s === null => 'MISSING',
                        $s->status === 'GRADED' => 'GRADED',
                        $s->status === 'RETURNED' => 'RETURNED',
                        $s->late => 'LATE',
                        default => 'SUBMITTED',
                    },
                    'submittedOn' => $day($s?->submitted_at), 'marks' => $s?->marks === null ? null : (float) $s->marks, 'maxMarks' => (float) $h->max_marks,
                    'percent' => $s?->marks === null || (float) $h->max_marks == 0.0 ? null : round((float) $s->marks * 100 / (float) $h->max_marks, 2),
                    'missing' => $s === null ? 1 : 0,
                ];
            }, $list);
        });
    }
}
