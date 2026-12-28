<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Platform\Http\Problems\DomainProblem;
use App\Platform\RichText\RichDocs;
use Brick\Math\BigDecimal;

/**
 * Per-type content rules (Kotlin `QuestionRules`, R11.1). Throws `invalid-question` with the field at fault.
 *
 * @phpstan-type QuestionOption array{body: array<string, mixed>, correct: bool, fixed: bool}
 * @phpstan-type QuestionInput array{subjectId: string, gradeNodeId: string|null, unitId: string|null, lessonId: string|null, objectiveId: string|null, type: string, difficulty: int, bloomLevel: string|null, defaultMarks: string, lang: string, tags: list<string>, stem: array<string, mixed>, options: list<QuestionOption>, answerSpec: array<string, mixed>|null, rubric: array<string, mixed>|null}
 */
final class QuestionRules
{
    public const array TYPES = ['SINGLE_CHOICE', 'MULTIPLE_CHOICE', 'TRUE_FALSE', 'FILL_BLANK', 'MATCHING', 'ORDERING', 'NUMERIC', 'SHORT_ANSWER', 'ESSAY'];

    public const array BLOOM_LEVELS = ['REMEMBER', 'UNDERSTAND', 'APPLY', 'ANALYZE', 'EVALUATE', 'CREATE'];

    public const array STATUSES = ['DRAFT', 'APPROVED', 'RETIRED'];

    private static function bad(string $field, string $message): never
    {
        throw new DomainProblem('invalid-question', $message, ['field' => $field]);
    }

    /** @param QuestionInput $w */
    public static function validate(array $w): void
    {
        if ($w['difficulty'] < 1 || $w['difficulty'] > 5) {
            self::bad('difficulty', 'Difficulty is 1 to 5');
        }
        $marks = BigDecimal::of($w['defaultMarks']);
        if ($marks->isLessThanOrEqualTo(0) || $marks->isGreaterThan(1000)) {
            self::bad('defaultMarks', 'Marks must be positive');
        }
        if (! in_array($w['lang'], ['ar', 'en'], true)) {
            self::bad('lang', 'Language is ar or en');
        }
        if (count($w['tags']) > 20 || array_filter($w['tags'], static fn (string $t): bool => trim($t) === '' || mb_strlen($t) > 40) !== []) {
            self::bad('tags', 'At most 20 tags of up to 40 characters');
        }
        RichDocs::validate($w['stem']);
        if (trim(RichDocs::plainText($w['stem'])) === '' && RichDocs::fileIds($w['stem']) === [] && ! self::hasMath($w['stem'])) {
            self::bad('stem', 'The question text is empty');
        }
        foreach ($w['options'] as $o) {
            RichDocs::validate($o['body']);
        }
        $spec = $w['answerSpec'] ?? [];
        $options = $w['options'];
        $correct = count(array_filter($options, static fn (array $o): bool => $o['correct']));
        switch ($w['type']) {
            case 'SINGLE_CHOICE':
                if (count($options) < 2 || count($options) > 6) {
                    self::bad('options', 'A single-choice question has 2 to 6 options');
                }
                if ($correct !== 1) {
                    self::bad('options', 'Exactly one option is correct');
                }
                break;
            case 'MULTIPLE_CHOICE':
                if (count($options) < 2 || count($options) > 8) {
                    self::bad('options', 'A multiple-choice question has 2 to 8 options');
                }
                if ($correct === 0) {
                    self::bad('options', 'At least one option is correct');
                }
                break;
            case 'TRUE_FALSE':
                if (! is_bool($spec['value'] ?? null)) {
                    self::bad('answerSpec.value', 'The answer is true or false');
                }
                break;
            case 'FILL_BLANK':
                $blanks = $spec['blanks'] ?? null;
                if (! is_array($blanks) || $blanks === [] || count($blanks) > 20) {
                    self::bad('answerSpec.blanks', 'List 1 to 20 blanks');
                }
                foreach ($blanks as $b) {
                    if (! is_array($b) || $b === [] || array_filter($b, static fn (mixed $a): bool => ! is_string($a) || trim($a) === '') !== []) {
                        self::bad('answerSpec.blanks', 'Each blank needs at least one accepted answer');
                    }
                }
                break;
            case 'MATCHING':
                $pairs = $spec['pairs'] ?? null;
                if (! is_array($pairs) || count($pairs) < 2 || count($pairs) > 10) {
                    self::bad('answerSpec.pairs', 'Matching has 2 to 10 pairs');
                }
                foreach ($pairs as $p) {
                    if (! is_array($p) || ! is_string($p['left'] ?? null) || trim($p['left']) === '' || ! is_string($p['right'] ?? null) || trim($p['right']) === '') {
                        self::bad('answerSpec.pairs', 'Each pair needs a left and a right text');
                    }
                }
                break;
            case 'ORDERING':
                $items = $spec['items'] ?? null;
                if (! is_array($items) || count($items) < 2 || count($items) > 10 || array_filter($items, static fn (mixed $i): bool => ! is_string($i) || trim($i) === '') !== []) {
                    self::bad('answerSpec.items', 'Ordering has 2 to 10 items in the right order');
                }
                break;
            case 'NUMERIC':
                $value = $spec['value'] ?? null;
                if (! is_int($value) && ! is_float($value)) {
                    self::bad('answerSpec.value', 'The answer is a number');
                }
                $tol = $spec['tolerance'] ?? null;
                if ($tol !== null && ((! is_int($tol) && ! is_float($tol)) || $tol < 0)) {
                    self::bad('answerSpec.tolerance', 'Tolerance is zero or positive');
                }
                break;
            case 'SHORT_ANSWER':
                $accepted = $spec['accepted'] ?? null;
                if (is_array($accepted) && array_filter($accepted, static fn (mixed $a): bool => ! is_string($a) || trim($a) === '') !== []) {
                    self::bad('answerSpec.accepted', 'Accepted answers are text');
                }
                break;
            default:
                break;
        }
        if (! in_array($w['type'], ['SINGLE_CHOICE', 'MULTIPLE_CHOICE'], true) && $options !== []) {
            self::bad('options', 'Only choice questions have options');
        }
        if ($w['rubric'] !== null) {
            self::validateRubric($w['rubric'], $marks);
        }
    }

    /** @param array<string, mixed> $rubric */
    private static function validateRubric(array $rubric, BigDecimal $marks): void
    {
        $criteria = $rubric['criteria'] ?? null;
        if (! is_array($criteria)) {
            self::bad('rubric.criteria', 'A rubric lists criteria');
        }
        if ($criteria === [] || count($criteria) > 12) {
            self::bad('rubric.criteria', 'A rubric has 1 to 12 criteria');
        }
        $sum = BigDecimal::zero();
        foreach ($criteria as $c) {
            if (! is_array($c) || ($c !== [] && array_is_list($c))) {
                self::bad('rubric.criteria', 'Each criterion is an object');
            }
            if (! is_string($c['title'] ?? null) || trim($c['title']) === '') {
                self::bad('rubric.criteria', 'Each criterion has a title');
            }
            $m = $c['marks'] ?? null;
            if (! is_int($m) && ! is_float($m)) {
                self::bad('rubric.criteria', 'Each criterion has marks');
            }
            $m = BigDecimal::of((string) $m);
            if ($m->isLessThanOrEqualTo(0)) {
                self::bad('rubric.criteria', 'Criterion marks are positive');
            }
            $sum = $sum->plus($m);
        }
        if (! $sum->isEqualTo($marks)) {
            self::bad('rubric', "The rubric marks add up to the question's marks");
        }
    }

    /** @param array<string, mixed> $doc */
    private static function hasMath(array $doc): bool
    {
        $walk = static function (mixed $n) use (&$walk): bool {
            if (! is_array($n)) {
                return false;
            }
            if (in_array($n['type'] ?? null, ['mathInline', 'mathBlock'], true)) {
                return true;
            }

            return array_any(is_array($n['content'] ?? null) ? $n['content'] : [], fn ($child): bool => $walk($child));
        };

        return $walk($doc);
    }

    /**
     * Text indexed for search: stem, options and tags, lower case, at most 8000 characters.
     *
     * @param  QuestionInput  $w
     */
    public static function searchText(array $w): string
    {
        $s = RichDocs::plainText($w['stem']);
        foreach ($w['options'] as $o) {
            $s .= ' '.RichDocs::plainText($o['body']);
        }
        foreach ($w['tags'] as $t) {
            $s .= ' '.$t;
        }

        return mb_substr(mb_strtolower($s), 0, 8000);
    }
}
