<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Imports;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\YearInfo;
use App\Modules\Curriculum\Models\LearningObjective;
use App\Modules\Curriculum\Models\Syllabus;
use App\Modules\Curriculum\Models\SyllabusLesson;
use App\Modules\Curriculum\Models\SyllabusUnit;
use App\Modules\Curriculum\Teaching\SyllabusService;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportRowOutcome;
use App\Platform\Imports\ImportSession;

/**
 * SYLLABUS import (R5.1, Kotlin `SyllabusImportHandler`): one row per learning objective (or per lesson without
 * objectives). Units, lessons and objectives are matched by code within the syllabus of the row's subject and grade, so a
 * file can be imported again to update titles.
 */
final readonly class SyllabusImportHandler implements ImportHandler
{
    public function __construct(private AcademicApi $academic) {}

    public function entity(): string
    {
        return 'SYLLABUS';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('subjectCode', 'رمز المادة', 'Subject code', true, 'MATH'),
            ImportColumn::of('gradeCode', 'رمز الصف', 'Grade code', true, 'G1'),
            ImportColumn::of('unitCode', 'رمز الوحدة', 'Unit code', true, 'U1'),
            ImportColumn::of('unitTitleAr', 'عنوان الوحدة', 'Unit title (Arabic)', true, 'الأعداد'),
            ImportColumn::of('unitTitleEn', 'عنوان الوحدة بالإنجليزية', 'Unit title (English)', example: 'Numbers'),
            ImportColumn::of('lessonCode', 'رمز الدرس', 'Lesson code', true, 'U1-L1'),
            ImportColumn::of('lessonTitleAr', 'عنوان الدرس', 'Lesson title (Arabic)', true, 'العد حتى ١٠'),
            ImportColumn::of('lessonTitleEn', 'عنوان الدرس بالإنجليزية', 'Lesson title (English)', example: 'Counting to 10'),
            ImportColumn::of('plannedPeriods', 'عدد الحصص', 'Planned periods', example: '2'),
            ImportColumn::of('objectiveCode', 'رمز الهدف', 'Objective code', example: 'U1-L1-O1'),
            ImportColumn::of('objectiveAr', 'نص الهدف', 'Objective (Arabic)', example: 'يعد التلميذ حتى ١٠'),
            ImportColumn::of('objectiveEn', 'نص الهدف بالإنجليزية', 'Objective (English)', example: 'Counts to 10'),
            ImportColumn::of('bloomLevel', 'مستوى بلوم', 'Bloom level', example: 'REMEMBER'),
        ];
    }

    public function open(array $options): ImportSession
    {
        $raw = $options['academicYearId'] ?? null;
        $year = is_string($raw) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $raw) === 1 ? $this->academic->year(strtolower($raw)) : null;
        if (! is_string($raw)) {
            throw new DomainProblem('academic-year-required', 'Choose the academic year to import the syllabus into');
        }
        if (! $year instanceof YearInfo) {
            throw new DomainProblem('academic-year-required', 'Unknown academic year');
        }

        return new readonly class($this->academic, $year) implements ImportSession
        {
            public function __construct(private AcademicApi $academic, private YearInfo $year) {}

            public function validate(ImportRow $row): array
            {
                $errors = ImportChecks::required($row, ['subjectCode', 'gradeCode', 'unitCode', 'unitTitleAr', 'lessonCode', 'lessonTitleAr']);
                if (($c = $row->get('subjectCode')) !== null && $this->academic->subjectByCode(strtoupper(trim($c))) === null) {
                    $errors[] = new ImportError('subjectCode', 'unknown-subject', "No subject {$c}");
                }
                if (($g = $row->get('gradeCode')) !== null && $this->academic->gradeByCode($this->year->branchId, trim($g)) === null) {
                    $errors[] = new ImportError('gradeCode', 'unknown-grade', "No grade {$g} in this branch");
                }
                $periods = ImportChecks::parseInt($row->get('plannedPeriods'));
                if ($row->get('plannedPeriods') !== null && ($periods === null || $periods < 1 || $periods > 100)) {
                    $errors[] = new ImportError('plannedPeriods', 'invalid-number', 'Use a whole number 1–100');
                }
                if (($b = $row->get('bloomLevel')) !== null && ! in_array(strtoupper(trim($b)), SyllabusService::BLOOM, true)) {
                    $errors[] = new ImportError('bloomLevel', 'invalid-bloom', 'Use REMEMBER … CREATE');
                }
                if ($row->get('objectiveCode') !== null && trim($row->get('objectiveAr') ?? '') === '') {
                    $errors[] = new ImportError('objectiveAr', 'required', 'The objective needs a text');
                }

                return $errors;
            }

            public function commit(ImportRow $row): ImportCommitted
            {
                $subject = $this->academic->subjectByCode(strtoupper(trim((string) $row->get('subjectCode')))) ?? throw new DomainProblem('unknown-subject', 'Unknown subject');
                $grade = $this->academic->gradeByCode($this->year->branchId, trim((string) $row->get('gradeCode'))) ?? throw new DomainProblem('unknown-grade', 'Unknown grade');
                $created = false;
                $s = Syllabus::query()->where('subject_id', $subject->id)->where('grade_node_id', $grade->id)->where('academic_year_id', $this->year->id)->first();
                if ($s === null) {
                    $s = Syllabus::query()->create(['subject_id' => $subject->id, 'grade_node_id' => $grade->id, 'academic_year_id' => $this->year->id, 'status' => 'DRAFT']);
                    $created = true;
                }
                $units = SyllabusUnit::query()->where('syllabus_id', $s->id)->get();
                $unitCode = trim((string) $row->get('unitCode'));
                $unitTitle = self::text($row->get('unitTitleAr'), $row->get('unitTitleEn'));
                $unit = $units->first(static fn (SyllabusUnit $u): bool => strcasecmp($u->code, $unitCode) === 0);
                if ($unit !== null) {
                    $unit->title = $unitTitle;
                    $unit->save();
                } else {
                    $unit = SyllabusUnit::query()->create(['syllabus_id' => $s->id, 'code' => $unitCode, 'title' => $unitTitle, 'ordinal' => $units->count() + 1]);
                    $created = true;
                }
                $lessons = SyllabusLesson::query()->where('syllabus_id', $s->id)->get();
                $lessonCode = trim((string) $row->get('lessonCode'));
                $lessonTitle = self::text($row->get('lessonTitleAr'), $row->get('lessonTitleEn'));
                $periods = ImportChecks::parseInt($row->get('plannedPeriods')) ?? 1;
                $lesson = $lessons->first(static fn (SyllabusLesson $l): bool => strcasecmp($l->code, $lessonCode) === 0);
                if ($lesson !== null) {
                    $lesson->fill(['unit_id' => $unit->id, 'title' => $lessonTitle, 'planned_periods' => $periods])->save();
                } else {
                    $lesson = SyllabusLesson::query()->create([
                        'syllabus_id' => $s->id, 'unit_id' => $unit->id, 'code' => $lessonCode, 'title' => $lessonTitle,
                        'ordinal' => $lessons->where('unit_id', $unit->id)->count() + 1, 'planned_periods' => $periods,
                    ]);
                    $created = true;
                }
                if (($code = $row->get('objectiveCode')) !== null) {
                    $code = trim($code);
                    $text = self::text($row->get('objectiveAr'), $row->get('objectiveEn'));
                    $bloom = ($b = $row->get('bloomLevel')) === null ? null : strtoupper(trim($b));
                    $o = LearningObjective::query()->where('lesson_id', $lesson->id)->get()->first(static fn (LearningObjective $o): bool => strcasecmp($o->code, $code) === 0);
                    if ($o !== null) {
                        $o->fill(['text' => $text, 'bloom_level' => $bloom])->save();
                    } else {
                        LearningObjective::query()->create(['lesson_id' => $lesson->id, 'code' => $code, 'text' => $text, 'bloom_level' => $bloom]);
                        $created = true;
                    }
                }

                return new ImportCommitted($created ? ImportRowOutcome::Created : ImportRowOutcome::Updated, $s->id);
            }

            /** @return array<string, string> */
            private static function text(?string $ar, ?string $en): array
            {
                return $en === null ? ['ar' => (string) $ar] : ['ar' => (string) $ar, 'en' => $en];
            }
        };
    }
}
