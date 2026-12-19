<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Modules\Academic\AcademicApi;
use App\Modules\Ai\AiApi;
use App\Modules\Ai\Api\AiRequest;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Modules\Curriculum\Api\ObjectiveInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * R11.5 / C6 (Kotlin `AiQuestionDrafts`): the model writes question drafts for one lesson. It is told the subject, grade,
 * lesson and objectives and nothing else: nobody's name, no marks, no school. What comes back is stored as DRAFT with
 * source AI, and a person has to approve it before an exam accepts it.
 *
 * @phpstan-import-type QuestionInput from QuestionRules
 *
 * @phpstan-type DraftBody array{lessonId: string, objectiveIds: list<string>, types: list<string>, difficulty: int|null, count: int, language: string}
 * @phpstan-type Material array{lesson: array{id: string, unitId: string, subjectId: string, gradeNodeId: string, title: array<string, string|null>}, unit: array<string, string|null>|null, subject: array<string, string|null>, grade: array<string, string|null>|null, objectives: list<array{id: string, code: string, text: array<string, string|null>}>}
 */
final readonly class AiQuestionDrafts
{
    private const string INSTRUCTIONS = <<<'TXT'
You write exam questions for school teachers in Egypt. A teacher reviews every question before students see it.
Keep to the lesson and objectives given and to what students of that grade have learned. Each question must have one defensible answer, checked by working it out, and must not depend on a picture or on another question.
Make wrong options plausible mistakes of similar length, and vary which position is correct. Do not write "all of the above".
In FILL_BLANK, mark each blank in the text with ____. Write formulas in LaTeX between dollar signs, such as $x^2$. Use Western digits.
Do not name real people other than figures the subject is about.
TXT;

    public function __construct(
        private AiApi $ai,
        private QuestionService $questions,
        private AssessmentAccess $access,
        private CurriculumApi $curriculum,
        private AcademicApi $academic,
        private JobService $jobs,
    ) {}

    /** @param DraftBody $b */
    public function start(array $b): JobView
    {
        if ($b['count'] < 1 || $b['count'] > 20) {
            throw new DomainProblem('invalid-count', 'Ask for 1 to 20 questions');
        }
        if ($b['difficulty'] !== null && ($b['difficulty'] < 1 || $b['difficulty'] > 5)) {
            throw new DomainProblem('invalid-difficulty', 'Difficulty is 1 to 5');
        }
        if (! in_array($b['language'], ['ar', 'en'], true)) {
            throw new DomainProblem('invalid-language', 'Language is ar or en');
        }
        TenantDB::transaction(fn (): array => $this->material($b));

        return $this->jobs->start('AI_QUESTION_DRAFTS', new AiDraftWork($b));
    }

    /**
     * Run by the job: asks the model and saves the usable drafts.
     *
     * @param  DraftBody  $b
     * @return array{questionIds: list<string>, created: int, dropped: int}
     */
    public function run(array $b, callable $progress): array
    {
        $m = TenantDB::transaction(fn (): array => $this->material($b));
        $types = array_values(array_unique($b['types'])) ?: ['SINGLE_CHOICE', 'TRUE_FALSE', 'SHORT_ANSWER'];
        $progress(10);
        $answer = $this->ai->generate(new AiRequest('QUESTION_DRAFTS', self::INSTRUCTIONS, $this->prompt($b, $m, $types), $this->schema($types, $m['objectives'])));
        $progress(80);
        $decoded = json_decode($answer->json, true);
        $drafts = is_array($decoded) && is_array($decoded['questions'] ?? null) ? array_slice(array_values($decoded['questions']), 0, $b['count']) : [];
        $ids = [];
        foreach ($drafts as $d) {
            // A draft that breaks the question rules (say, two right answers in a single choice) is dropped, not repaired.
            try {
                $ids[] = TenantDB::transaction(fn (): string => $this->questions->createRaw($this->write(is_array($d) ? $d : [], $b, $m), 'AI'));
            } catch (Throwable $e) {
                Log::info('An AI draft was not usable: '.$e->getMessage());
            }
        }
        if ($ids === []) {
            throw new DomainProblem('ai-no-usable-questions', 'The AI service returned no usable question. Try again');
        }

        return ['questionIds' => $ids, 'created' => count($ids), 'dropped' => count($drafts) - count($ids)];
    }

    /**
     * @param  DraftBody  $b
     * @return Material
     */
    private function material(array $b): array
    {
        $lesson = $this->curriculum->lessons([$b['lessonId']])[$b['lessonId']] ?? throw new NotFoundProblem('Lesson', $b['lessonId']);
        if (! $this->access->seesSubject($lesson->subjectId)) {
            throw new NotFoundProblem('Lesson', $b['lessonId']);
        }
        $this->ai->requireAvailable();
        $all = $this->curriculum->objectivesOfLesson($b['lessonId']);
        $known = array_map(static fn (ObjectiveInfo $o): string => $o->id, $all);
        foreach ($b['objectiveIds'] as $id) {
            if (! in_array($id, $known, true)) {
                throw new NotFoundProblem('Objective', $id);
            }
        }
        $subject = $this->academic->subject($lesson->subjectId) ?? throw new NotFoundProblem('Subject', $lesson->subjectId);

        return [
            'lesson' => ['id' => $lesson->id, 'unitId' => $lesson->unitId, 'subjectId' => $lesson->subjectId, 'gradeNodeId' => $lesson->gradeNodeId, 'title' => $lesson->title],
            'unit' => ($this->curriculum->units([$lesson->unitId])[$lesson->unitId] ?? null)?->title, 'subject' => $subject->name,
            'grade' => $this->academic->gradeNode($lesson->gradeNodeId)?->name,
            'objectives' => array_values(array_map(static fn (ObjectiveInfo $o): array => ['id' => $o->id, 'code' => $o->code, 'text' => $o->text],
                array_filter($all, static fn (ObjectiveInfo $o): bool => $b['objectiveIds'] === [] || in_array($o->id, $b['objectiveIds'], true)))),
        ];
    }

    /**
     * @param  DraftBody  $b
     * @param  Material  $m
     * @param  list<string>  $types
     */
    private function prompt(array $b, array $m, array $types): string
    {
        $pick = static fn (array $t): string => (string) ($b['language'] === 'en' ? ($t['en'] ?? $t['ar'] ?? '') : ($t['ar'] ?? ''));
        $lines = ["Write {$b['count']} questions in ".($b['language'] === 'ar' ? 'Arabic' : 'English').'.', 'Subject: '.$pick($m['subject'])];
        if ($m['grade'] !== null) {
            $lines[] = 'Grade: '.$pick($m['grade']);
        }
        if ($m['unit'] !== null) {
            $lines[] = 'Unit: '.$pick($m['unit']);
        }
        $lines[] = 'Lesson: '.$pick($m['lesson']['title']);
        if ($m['objectives'] !== []) {
            $lines[] = 'Learning objectives:';
            foreach ($m['objectives'] as $o) {
                $lines[] = "- {$o['code']}: ".$pick($o['text']);
            }
        }
        $lines[] = 'Question types to use: '.implode(', ', $types);

        return implode("\n", $lines)."\n".($b['difficulty'] !== null ? "Difficulty: {$b['difficulty']} of 5 for every question." : 'Difficulty: a mix, from 2 to 4 of 5.');
    }

    /**
     * `$…$` in generated text is an equation.
     *
     * @return array<string, mixed>
     */
    public static function doc(string $text): array
    {
        $parts = explode('$', trim($text));
        $nodes = [];
        if (count($parts) % 2 === 0) {
            $nodes[] = ['type' => 'text', 'text' => trim($text)];
        } else {
            foreach ($parts as $i => $p) {
                if ($p !== '') {
                    $nodes[] = $i % 2 === 1 ? ['type' => 'mathInline', 'attrs' => ['latex' => trim($p)]] : ['type' => 'text', 'text' => $p];
                }
            }
        }

        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $nodes]]];
    }

    /**
     * @param  array<array-key, mixed>  $d
     * @param  DraftBody  $b
     * @param  Material  $m
     * @return QuestionInput
     */
    private function write(array $d, array $b, array $m): array
    {
        $type = is_string($d['type'] ?? null) && in_array($d['type'], QuestionRules::TYPES, true) ? $d['type'] : 'SHORT_ANSWER';
        $strings = static fn (mixed $v): array => is_array($v) ? array_values(array_map(static fn (mixed $x): string => is_scalar($x) ? (string) $x : '', $v)) : [];
        $objective = null;
        foreach ($m['objectives'] as $o) {
            if ($o['code'] === ($d['objectiveCode'] ?? null)) {
                $objective ??= $o['id'];
            }
        }
        $options = [];
        if (in_array($type, ['SINGLE_CHOICE', 'MULTIPLE_CHOICE'], true)) {
            foreach (is_array($d['options'] ?? null) ? $d['options'] : [] as $o) {
                if (is_array($o)) {
                    $options[] = ['body' => self::doc(is_string($o['text'] ?? null) ? $o['text'] : ''), 'correct' => ($o['correct'] ?? false) === true, 'fixed' => false];
                }
            }
        }
        $spec = match ($type) {
            'TRUE_FALSE' => ['value' => ($d['trueFalseAnswer'] ?? false) === true],
            'NUMERIC' => ['value' => is_int($d['numericAnswer'] ?? null) || is_float($d['numericAnswer'] ?? null) ? (float) $d['numericAnswer'] : 0.0],
            'SHORT_ANSWER' => ['accepted' => $strings($d['acceptedAnswers'] ?? [])],
            'FILL_BLANK' => ['blanks' => array_map($strings, is_array($d['blanks'] ?? null) ? array_values($d['blanks']) : [])],
            'MATCHING' => ['pairs' => array_values(array_map(static fn (mixed $p): array => [
                'left' => is_array($p) && is_string($p['left'] ?? null) ? $p['left'] : '', 'right' => is_array($p) && is_string($p['right'] ?? null) ? $p['right'] : '',
            ], is_array($d['pairs'] ?? null) ? $d['pairs'] : []))],
            'ORDERING' => ['items' => $strings($d['orderedItems'] ?? [])],
            default => null,
        };
        $difficulty = is_int($d['difficulty'] ?? null) ? max(1, min(5, $d['difficulty'])) : 3;
        $bloom = is_string($d['bloomLevel'] ?? null) && in_array($d['bloomLevel'], QuestionRules::BLOOM_LEVELS, true) ? $d['bloomLevel'] : null;

        return [
            'subjectId' => $m['lesson']['subjectId'], 'gradeNodeId' => $m['lesson']['gradeNodeId'], 'unitId' => $m['lesson']['unitId'], 'lessonId' => $m['lesson']['id'],
            'objectiveId' => $objective, 'type' => $type, 'difficulty' => $b['difficulty'] ?? $difficulty, 'bloomLevel' => $bloom, 'defaultMarks' => '1', 'lang' => $b['language'],
            'tags' => [], 'stem' => self::doc(is_string($d['stem'] ?? null) ? $d['stem'] : ''), 'options' => $options, 'answerSpec' => $spec, 'rubric' => null,
        ];
    }

    /**
     * The JSON Schema of the answer (Kotlin `schema`).
     *
     * @param  list<string>  $types
     * @param  list<array{id: string, code: string, text: array<string, string|null>}>  $objectives
     * @return array<string, mixed>
     */
    private function schema(array $types, array $objectives): array
    {
        $obj = static fn (array $p): array => ['type' => 'object', 'properties' => $p, 'required' => array_keys($p), 'additionalProperties' => false];
        $list = static fn (array $item, ?string $description = null): array => ['type' => 'array', 'items' => $item, ...($description === null ? [] : ['description' => $description])];
        $str = static fn (?string $description = null): array => ['type' => 'string', ...($description === null ? [] : ['description' => $description])];
        $question = $obj([
            'type' => ['type' => 'string', 'enum' => $types],
            'difficulty' => ['type' => 'integer', 'enum' => [1, 2, 3, 4, 5]],
            'bloomLevel' => ['type' => 'string', 'enum' => QuestionRules::BLOOM_LEVELS],
            'objectiveCode' => ['type' => 'string', 'enum' => [...array_values(array_unique(array_column($objectives, 'code'))), '']],
            'stem' => $str('The question text'),
            'options' => $list($obj(['text' => $str(), 'correct' => ['type' => 'boolean']]), 'Choice questions: 4 options. Other types: empty'),
            'trueFalseAnswer' => ['type' => 'boolean', 'description' => 'TRUE_FALSE only, else false'],
            'numericAnswer' => ['type' => 'number', 'description' => 'NUMERIC only, else 0'],
            'acceptedAnswers' => $list($str(), 'SHORT_ANSWER: every wording to accept. Other types: empty'),
            'blanks' => $list($list($str()), 'FILL_BLANK: for each blank in order, the accepted answers. Other types: empty'),
            'pairs' => $list($obj(['left' => $str(), 'right' => $str()]), 'MATCHING: 3 to 6 pairs. Other types: empty'),
            'orderedItems' => $list($str(), 'ORDERING: 3 to 6 items in the right order. Other types: empty'),
        ]);

        return $obj(['questions' => $list($question)]);
    }
}
