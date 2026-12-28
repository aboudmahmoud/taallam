<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\Api\SyllabusCodes;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportSession;

/**
 * Excel/CSV import of questions (R11.4, Kotlin `QuestionImportHandler`, entity `QUESTIONS`): one row per question, up to
 * six options in columns A–F with the correct letter(s) in `correct`; answers of other types in `answer`.
 *
 * @phpstan-import-type QuestionInput from QuestionRules
 */
final readonly class QuestionImportHandler implements ImportHandler
{
    private const array LETTERS = ['A', 'B', 'C', 'D', 'E', 'F'];

    public function __construct(private QuestionService $questions, private AcademicApi $academic, private CurriculumApi $curriculum, private TenancyApi $tenancy) {}

    public function entity(): string
    {
        return 'QUESTIONS';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('subjectCode', 'كود المادة', 'Subject code', true, 'MATH'),
            ImportColumn::of('type', 'نوع السؤال', 'Question type', true, 'SINGLE_CHOICE'),
            ImportColumn::of('stem', 'نص السؤال', 'Question', true, 'ناتج $\\frac{1}{2}+\\frac{1}{4}$ يساوي'),
            ImportColumn::of('optionA', 'الاختيار أ', 'Option A', example: '$\\frac{3}{4}$'),
            ImportColumn::of('optionB', 'الاختيار ب', 'Option B', example: '$\\frac{2}{6}$'),
            ImportColumn::of('optionC', 'الاختيار ج', 'Option C', example: '1'),
            ImportColumn::of('optionD', 'الاختيار د', 'Option D', example: ''),
            ImportColumn::of('optionE', 'الاختيار هـ', 'Option E', example: ''),
            ImportColumn::of('optionF', 'الاختيار و', 'Option F', example: ''),
            ImportColumn::of('correct', 'الإجابة الصحيحة (حرف)', 'Correct option letter(s)', example: 'A'),
            ImportColumn::of('answer', 'الإجابة (لغير الاختيار)', 'Answer (other types)', example: ''),
            ImportColumn::of('marks', 'الدرجة', 'Marks', example: '1'),
            ImportColumn::of('difficulty', 'الصعوبة (1-5)', 'Difficulty (1-5)', example: '2'),
            ImportColumn::of('bloomLevel', 'مستوى بلوم', 'Bloom level', example: 'APPLY'),
            ImportColumn::of('gradeCode', 'كود الصف', 'Grade code', example: ''),
            ImportColumn::of('unitCode', 'كود الوحدة', 'Unit code', example: 'U1'),
            ImportColumn::of('lessonCode', 'كود الدرس', 'Lesson code', example: 'L2'),
            ImportColumn::of('lang', 'اللغة', 'Language', example: 'ar'),
            ImportColumn::of('tags', 'وسوم (مفصولة بفاصلة)', 'Tags (comma separated)', example: 'كسور'),
        ];
    }

    public function open(array $options): ImportSession
    {
        $handler = $this;

        return new class($handler) implements ImportSession
        {
            /** @var array<string, SyllabusCodes> */
            private array $codes = [];

            public function __construct(private readonly QuestionImportHandler $handler) {}

            public function validate(ImportRow $row): array
            {
                ['input' => $r, 'errors' => $errors] = $this->handler->build($row, $this->codes);
                if ($r === null) {
                    return $errors;
                }
                try {
                    QuestionRules::validate($r);
                } catch (DomainProblem $e) {
                    $field = $e->properties()['field'] ?? null;

                    return [new ImportError(is_string($field) ? $field : 'stem', $e->problemCode(), $e->getMessage())];
                }

                return [];
            }

            public function commit(ImportRow $row): ImportCommitted
            {
                $r = $this->handler->build($row, $this->codes)['input'];
                if ($r === null) {
                    throw new DomainProblem('invalid-question', 'Row is not valid');
                }

                return ImportCommitted::created($this->handler->create($r));
            }
        };
    }

    /** @param QuestionInput $w */
    public function create(array $w): string
    {
        return $this->questions->createRaw($w, 'IMPORT');
    }

    /**
     * The row as a question, or its problems.
     *
     * @param  array<string, SyllabusCodes>  $codes  per subject and grade, filled as rows need them
     * @return array{input: QuestionInput|null, errors: list<ImportError>}
     */
    public function build(ImportRow $row, array &$codes): array
    {
        $errors = ImportChecks::required($row, ['subjectCode', 'type', 'stem']);
        if ($errors !== []) {
            return ['input' => null, 'errors' => $errors];
        }
        $subject = $this->academic->subjectByCode(trim((string) $row->get('subjectCode')));
        if ($subject === null) {
            return self::fail(new ImportError('subjectCode', 'unknown', 'Unknown subject code'));
        }
        $type = ImportText::type($row->get('type'));
        if ($type === null) {
            return self::fail(new ImportError('type', 'invalid', 'Unknown question type'));
        }
        $gradeId = null;
        if (($g = $row->get('gradeCode')) !== null) {
            $gradeId = $this->gradeByCode($g);
            if ($gradeId === null) {
                return self::fail(new ImportError('gradeCode', 'unknown', 'Unknown grade code'));
            }
        }
        $unit = null;
        $lesson = null;
        if ($row->get('unitCode') !== null || $row->get('lessonCode') !== null) {
            $key = $subject->id.'|'.($gradeId ?? '');
            $codes[$key] ??= $this->curriculum->syllabusNodesByCode($subject->id, $gradeId);
            if (($u = $row->get('unitCode')) !== null && ($unit = $codes[$key]->units[$u] ?? null) === null) {
                return self::fail(new ImportError('unitCode', 'unknown', "No unit with this code in the subject's syllabus"));
            }
            if (($l = $row->get('lessonCode')) !== null && ($lesson = $codes[$key]->lessons[$l] ?? null) === null) {
                return self::fail(new ImportError('lessonCode', 'unknown', "No lesson with this code in the subject's syllabus"));
            }
        }
        $correct = [];
        foreach (mb_str_split(mb_strtoupper($row->get('correct') ?? '')) as $c) {
            $letter = self::arabicLetter($c);
            if (in_array($letter, self::LETTERS, true)) {
                $correct[$letter] = true;
            }
        }
        $options = [];
        foreach (self::LETTERS as $l) {
            if (($text = $row->get('option'.$l)) !== null) {
                $options[] = ['body' => ImportText::doc($text), 'correct' => isset($correct[$l]), 'fixed' => false];
            }
        }
        $answer = $row->get('answer');
        switch ($type) {
            case 'TRUE_FALSE':
                $b = ImportText::bool($answer);
                if ($b === null) {
                    return self::fail(new ImportError('answer', 'invalid', 'Write true or false (صح / خطأ)'));
                }
                $spec = ['value' => $b];
                break;
            case 'NUMERIC':
                $spec = $answer === null ? null : ImportText::numeric($answer);
                if ($spec === null) {
                    return self::fail(new ImportError('answer', 'invalid', 'Write the number, optionally ± tolerance'));
                }
                break;
            case 'FILL_BLANK':
                if ($answer === null) {
                    return self::fail(new ImportError('answer', 'required', 'List the blanks separated by |'));
                }
                $spec = ['blanks' => array_map(self::alternatives(...), explode('|', $answer))];
                break;
            case 'SHORT_ANSWER':
                $spec = ['accepted' => $answer === null ? [] : self::alternatives($answer)];
                break;
            case 'MATCHING':
                if ($answer === null) {
                    return self::fail(new ImportError('answer', 'required', 'Write pairs as left = right separated by |'));
                }
                $spec = ['pairs' => array_map(self::pair(...), explode('|', $answer))];
                break;
            case 'ORDERING':
                if ($answer === null) {
                    return self::fail(new ImportError('answer', 'required', 'Write the items in the right order separated by |'));
                }
                $spec = ['items' => array_map(trim(...), explode('|', $answer))];
                break;
            default:
                $spec = null;
        }
        $marks = '1';
        if (($m = $row->get('marks')) !== null) {
            $marks = ImportText::decimal($m);
            if ($marks === null) {
                return self::fail(new ImportError('marks', 'invalid', 'Marks must be a number'));
            }
        }
        $difficulty = 3;
        if (($d = $row->get('difficulty')) !== null) {
            $difficulty = ImportChecks::parseInt($d);
            if ($difficulty === null) {
                return self::fail(new ImportError('difficulty', 'invalid', 'Difficulty is 1 to 5'));
            }
        }
        $bloom = null;
        if (($b = $row->get('bloomLevel')) !== null) {
            $bloom = strtoupper(trim($b));
            if (! in_array($bloom, QuestionRules::BLOOM_LEVELS, true)) {
                return self::fail(new ImportError('bloomLevel', 'invalid', 'Unknown Bloom level'));
            }
        }

        return ['errors' => [], 'input' => [
            'subjectId' => $subject->id, 'gradeNodeId' => $gradeId ?? ($lesson !== null ? $lesson->gradeNodeId : $unit?->gradeNodeId), 'unitId' => $lesson !== null ? $lesson->unitId : $unit?->id,
            'lessonId' => $lesson?->id, 'objectiveId' => null, 'type' => $type, 'difficulty' => $difficulty, 'bloomLevel' => $bloom, 'defaultMarks' => $marks,
            'lang' => strtolower(trim($row->get('lang') ?? 'ar')), 'tags' => self::tags($row->get('tags')), 'stem' => ImportText::doc((string) $row->get('stem')),
            'options' => $options, 'answerSpec' => $spec, 'rubric' => null,
        ]];
    }

    /** @return array{input: null, errors: list<ImportError>} */
    private static function fail(ImportError $e): array
    {
        return ['input' => null, 'errors' => [$e]];
    }

    /** @return list<string> */
    public static function alternatives(string $s): array
    {
        return array_values(array_filter(array_map(trim(...), explode('/', $s)), static fn (string $x): bool => $x !== ''));
    }

    /** @return array{left: string, right: string|null} */
    public static function pair(string $p): array
    {
        $kv = explode('=', $p, 2);

        return ['left' => trim($kv[0]), 'right' => isset($kv[1]) ? trim($kv[1]) : null];
    }

    /** @return list<string> */
    public static function tags(?string $raw): array
    {
        return $raw === null ? [] : array_values(array_filter(array_map(trim(...), preg_split('/[,،]/u', $raw) ?: []), static fn (string $x): bool => $x !== ''));
    }

    private function gradeByCode(string $code): ?string
    {
        foreach ($this->tenancy->branchIds() as $b) {
            if (($g = $this->academic->gradeByCode($b, trim($code))) !== null) {
                return $g->id;
            }
        }

        return null;
    }

    private static function arabicLetter(string $c): string
    {
        return match ($c) {
            'أ', 'ا' => 'A',
            'ب' => 'B',
            'ج' => 'C',
            'د' => 'D',
            'ه' => 'E',
            'و' => 'F',
            default => $c,
        };
    }
}
