<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Printing;

/** Fixed printed wording in the exam's language (Kotlin `Texts`). */
final readonly class Texts
{
    private const array AR_LETTERS = ['أ', 'ب', 'ج', 'د', 'هـ', 'و', 'ز', 'ح', 'ط', 'ي'];

    public bool $ar;

    public function __construct(string $lang)
    {
        $this->ar = $lang !== 'en';
    }

    /** The word for `$key` (a key of the table below) in the exam's language. */
    public function w(string $key): string
    {
        $w = self::WORDS[$key] ?? [$key, $key];

        return $this->ar ? $w[0] : $w[1];
    }

    public function letter(int $i): string
    {
        return $this->ar ? (self::AR_LETTERS[$i] ?? (string) ($i + 1)) : chr(ord('A') + $i);
    }

    private const array WORDS = [
        'subject' => ['المادة', 'Subject'], 'grade' => ['الصف', 'Grade'], 'duration' => ['الزمن', 'Time'], 'minutes' => ['دقيقة', 'minutes'],
        'total' => ['الدرجة الكلية', 'Total'], 'marks' => ['درجة', 'marks'], 'date' => ['التاريخ', 'Date'], 'variant' => ['النموذج', 'Version'],
        'name' => ['الاسم', 'Name'], 'klass' => ['الفصل', 'Class'], 'seat' => ['رقم الجلوس', 'Seat'], 'code' => ['الكود', 'Code'],
        'end' => ['انتهت الأسئلة — مع تمنياتنا بالتوفيق', 'End of questions — good luck'], 'colA' => ['العمود (أ)', 'Column A'], 'colB' => ['العمود (ب)', 'Column B'],
        'answerKey' => ['نموذج الإجابة', 'Answer key'], 'number' => ['السؤال', 'No.'], 'answer' => ['الإجابة', 'Answer'], 'trueWord' => ['صح', 'True'],
        'falseWord' => ['خطأ', 'False'], 'trueShort' => ['ص', 'T'], 'falseShort' => ['خ', 'F'], 'manual' => ['يُصحَّح يدويًا', 'Marked by hand'],
        'seeRubric' => ['انظر سلّم التقدير', 'See the rubric'], 'rubric' => ['سلّم التقدير', 'Marking rubric'], 'criterion' => ['المعيار', 'Criterion'],
        'description' => ['الوصف', 'Description'], 'noRubric' => ['لا يوجد سلّم تقدير لهذا السؤال', 'No rubric for this question'],
        'noEssays' => ['لا توجد أسئلة مقالية في هذا الامتحان', 'This exam has no essay questions'],
        'sheetHint' => ['ظلّل دائرة واحدة لكل سؤال بقلم رصاص أو أزرق. لا تكتب خارج المربعات.', 'Fill one circle per question in pencil or blue ink. Do not write outside the boxes.'],
        'seatingPlan' => ['خريطة الجلوس', 'Seating plan'], 'hallList' => ['كشف اللجنة', 'Hall list'], 'signature' => ['التوقيع', 'Signature'],
        'invigilator' => ['الملاحظ', 'Invigilator'], 'draft' => ['مسودة', 'DRAFT'], 'listSep' => ['، ', ', '],
    ];
}
