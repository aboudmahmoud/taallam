<?php

declare(strict_types=1);

namespace Tests\Support\Assessment;

use Tests\Support\Academic\AttendanceClass;

/**
 * The 3-variant MATH exam of Kotlin `ExamTest.examSetup`: questions 1–14 in the first section, 15–20 in the second,
 * submitted by the teacher and approved by the owner unless `$approve` is false.
 *
 * @phpstan-import-type ExamSetup from ExamSchool
 */
final class ExamFixture
{
    /**
     * @param  ExamSetup  $e
     * @return array<string, mixed>
     */
    public static function build(array $e, bool $approve = true, string $mode = 'PAPER'): array
    {
        $t = test();
        $exam = $t->postJson('/api/v1/exams', [
            'title' => ['ar' => 'امتحان الرياضيات — الشهر الأول'], 'subjectId' => $e['s']->subjects['MATH'], 'gradeNodeId' => $e['s']->grades['G1'],
            'academicYearId' => $e['s']->yearId, 'durationMin' => 60, 'variantCount' => 3, 'mode' => $mode,
            'heldOn' => AttendanceClass::today()->addDays(7)->toDateString(), 'instructions' => ExamSchool::doc('أجب عن جميع الأسئلة. لا يُسمح باستخدام الآلة الحاسبة.'),
        ], $e['teacherAuth'])->assertCreated()->json();
        $place = static fn (array $ids): array => array_map(static fn (string $id): array => ['questionId' => $id], $ids);
        $sections = [
            ['title' => ['ar' => 'السؤال الأول: اختر الإجابة الصحيحة'], 'questions' => $place(array_slice($e['questionIds'], 0, 14))],
            ['title' => ['ar' => 'السؤال الثاني: أجب عما يلي'], 'questions' => $place(array_slice($e['questionIds'], 14))],
        ];
        $exam = $t->putJson("/api/v1/exams/{$exam['id']}/structure", ['sections' => $sections], [...$e['teacherAuth'], ...ExamSchool::ifMatch($exam)])->assertOk()->json();
        if ($approve) {
            $exam = $t->postJson("/api/v1/exams/{$exam['id']}/review", ['action' => 'SUBMIT'], [...$e['teacherAuth'], ...ExamSchool::ifMatch($exam)])->assertOk()->json();
            $exam = $t->postJson("/api/v1/exams/{$exam['id']}/review", ['action' => 'APPROVE'], [...$e['ownerAuth'], ...ExamSchool::ifMatch($exam)])->assertOk()->json();
        }

        return $exam;
    }
}
