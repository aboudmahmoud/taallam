<?php

declare(strict_types=1);

namespace Tests\Support\Assessment;

use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;

/**
 * A school with a MATH teacher of G1-A and 20 approved Arabic math questions of the common types (Kotlin `ExamTest`).
 *
 * @phpstan-type ExamSetup array{s: School, tenantId: string, code: string, ownerAuth: array<string, string>, teacherAuth: array<string, string>, teacherId: string, questionIds: list<string>, students: list<string>}
 */
final class ExamSchool
{
    /**
     * A TipTap document of one paragraph; `$…$` becomes an inline equation, as the editor stores it.
     *
     * @return array<string, mixed>
     */
    public static function doc(string $s): array
    {
        return ['type' => 'doc', 'content' => [self::paragraph($s)]];
    }

    /** @return array<string, mixed> */
    public static function paragraph(string $s): array
    {
        $parts = [];
        $rest = $s;
        while (true) {
            $a = mb_strpos($rest, '$');
            $b = $a === false ? false : mb_strpos($rest, '$', $a + 1);
            if ($a === false || $b === false) {
                if ($rest !== '') {
                    $parts[] = ['type' => 'text', 'text' => $rest];
                }
                break;
            }
            if ($a > 0) {
                $parts[] = ['type' => 'text', 'text' => mb_substr($rest, 0, $a)];
            }
            $parts[] = ['type' => 'mathInline', 'attrs' => ['latex' => mb_substr($rest, $a + 1, $b - $a - 1)]];
            $rest = mb_substr($rest, $b + 1);
        }

        return ['type' => 'paragraph', 'content' => $parts];
    }

    /**
     * The 20 questions; markers QnS / QnE (start and last line) let the PDF test find each question's pages.
     *
     * @return list<array<string, mixed>>
     */
    public static function questionBodies(string $math): array
    {
        $list = [];
        for ($i = 1; $i <= 12; $i++) {
            $list[] = [
                'subjectId' => $math, 'type' => 'SINGLE_CHOICE', 'difficulty' => ($i % 5) + 1, 'defaultMarks' => 1,
                'stem' => self::doc("Q{$i}S احسب ناتج \$".$i.' + '.($i * 2).'$ ثم اختر الإجابة الصحيحة من بين الاختيارات التالية'),
                'options' => [
                    ['body' => self::doc((string) ($i * 3)), 'correct' => true],
                    ['body' => self::doc((string) ($i * 3 + 1))],
                    ['body' => self::doc((string) ($i * 3 - 1))],
                    ['body' => self::doc("Q{$i}E لا شيء مما سبق"), 'fixed' => true],
                ],
            ];
        }
        foreach ([13, 14] as $i) {
            $list[] = [
                'subjectId' => $math, 'type' => 'MULTIPLE_CHOICE', 'difficulty' => 3, 'defaultMarks' => 2, 'stem' => self::doc("Q{$i}S اختر كل الأعداد الزوجية"),
                'options' => [['body' => self::doc('2'), 'correct' => true], ['body' => self::doc('3')], ['body' => self::doc('8'), 'correct' => true], ['body' => self::doc("Q{$i}E 9")]],
            ];
        }
        foreach ([15, 16] as $i) {
            $list[] = [
                'subjectId' => $math, 'type' => 'TRUE_FALSE', 'difficulty' => 1, 'defaultMarks' => 1,
                'stem' => self::doc("Q{$i}S العدد ".($i === 15 ? 7 : 9)." عدد أولي Q{$i}E"), 'answerSpec' => ['value' => $i === 15],
            ];
        }
        $list[] = [
            'subjectId' => $math, 'type' => 'MATCHING', 'difficulty' => 2, 'defaultMarks' => 3, 'stem' => self::doc('Q17S صل كل عملية بناتجها'),
            'answerSpec' => ['pairs' => [['left' => '2 × 3', 'right' => '6'], ['left' => '4 × 2', 'right' => '8'], ['left' => 'Q17E 5 × 1', 'right' => '5']]],
        ];
        $list[] = ['subjectId' => $math, 'type' => 'ORDERING', 'difficulty' => 2, 'defaultMarks' => 2, 'stem' => self::doc('Q18S رتب الأعداد تصاعديًا'), 'answerSpec' => ['items' => ['1', '4', 'Q18E 9']]];
        $list[] = [
            'subjectId' => $math, 'type' => 'NUMERIC', 'difficulty' => 4, 'defaultMarks' => 2,
            'stem' => self::doc('Q19S أوجد قيمة $x$ إذا كان $2x + 3 = 11$ Q19E'), 'answerSpec' => ['value' => 4, 'tolerance' => 0],
        ];
        $list[] = [
            'subjectId' => $math, 'type' => 'ESSAY', 'difficulty' => 5, 'defaultMarks' => 4,
            'stem' => self::doc('Q20S اشرح خطوات جمع كسرين $\\frac{1}{2} + \\frac{1}{3}$ Q20E'),
            'rubric' => ['criteria' => [['title' => 'توحيد المقامات', 'marks' => 2], ['title' => 'الناتج الصحيح', 'marks' => 2]]],
        ];

        return $list;
    }

    /**
     * The school, the teacher and the 20 questions (approved by the owner unless `$approve` is false), with `$students`
     * pupils alternating between G1-A and G1-B.
     *
     * @return ExamSetup
     */
    public static function setup(string $code, int $base, CapturingOtpSender $otp, int $students = 0, bool $approve = true): array
    {
        $t = test();
        $tenant = Provisioning::provision($code, "+20100000{$base}");
        $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, "+20100000{$base}", $otp)];
        $today = AttendanceClass::today();
        $s = School::setup($owner, $today->subDays(30)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
        $teacher = AttendanceClass::staff($s, 'المعلمة سارة', "+2010{$base}0009", true);
        $t->postJson('/api/v1/teaching-assignments', [
            'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes['G1-A'],
            'validFrom' => $today->subDays(30)->toDateString(),
        ], $owner)->assertCreated();
        $teacherAuth = AttendanceClass::teacherAuth($s, $tenant->id, $code, $teacher, "+2010{$base}0009", $otp);
        $first = ['أحمد', 'مريم', 'يوسف', 'سلمى', 'عمر', 'ليلى', 'خالد', 'نور'];
        $last = ['محمود', 'حسن', 'علي', 'إبراهيم'];
        $pupils = [];
        for ($i = 1; $i <= $students; $i++) {
            $id = People::createStudent($s, $first[$i % 8].' '.$last[$i % 4]." {$i}");
            People::enroll($s, $id, $i % 2 === 0 ? 'G1-A' : 'G1-B', $today->subDays(20)->toDateString());
            $pupils[] = $id;
        }
        $ids = [];
        foreach (self::questionBodies($s->subjects['MATH']) as $body) {
            $ids[] = (string) $t->postJson('/api/v1/questions', $body, $teacherAuth)->assertCreated()->json('id');
        }
        if ($approve) {
            foreach ($ids as $id) {
                $q = $t->getJson("/api/v1/questions/{$id}", $owner)->assertOk();
                $t->postJson("/api/v1/questions/{$id}/review", ['action' => 'APPROVE'], [...$owner, 'If-Match' => '"'.$q->json('version').'"'])->assertOk();
            }
        }

        return ['s' => $s, 'tenantId' => $tenant->id, 'code' => $code, 'ownerAuth' => $owner, 'teacherAuth' => $teacherAuth, 'teacherId' => $teacher, 'questionIds' => $ids, 'students' => $pupils];
    }

    /**
     * @param  array{version: int|string}|array<string, mixed>  $node
     * @return array<string, string>
     */
    public static function ifMatch(array $node): array
    {
        $v = $node['version'] ?? 0;

        return ['If-Match' => '"'.(is_scalar($v) ? (string) $v : '0').'"'];
    }
}
