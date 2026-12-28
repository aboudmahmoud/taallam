<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Assessment\Questions\QuestionPoolService;
use App\Modules\Assessment\Questions\QuestionRules;
use App\Modules\Assessment\Questions\QuestionService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The question bank and question pools (Kotlin `AssessmentController`, question part, R11, R14.4).
 *
 * @phpstan-import-type QuestionInput from QuestionRules
 * @phpstan-import-type QuestionOption from QuestionRules
 */
final readonly class QuestionsController
{
    public function __construct(private QuestionService $questions, private QuestionPoolService $pools) {}

    public function list(Request $request): JsonResponse
    {
        $type = $request->query('type');
        $status = $request->query('status');

        return self::json($this->questions->list(
            Binding::optionalUuid($request->query('subjectId')), Binding::optionalUuid($request->query('unitId')), Binding::optionalUuid($request->query('lessonId')),
            $type === null ? null : Binding::enum($type, QuestionRules::TYPES), Binding::optionalInt($request->query('difficulty')),
            $status === null ? null : Binding::enum($status, QuestionRules::STATUSES), Binding::optionalString($request->query('q')),
            self::flag($request->query('mine')), Binding::optionalString($request->query('cursor')), Binding::optionalInt($request->query('limit')),
        )->jsonSerialize());
    }

    public function create(Request $request): JsonResponse
    {
        return self::json($this->questions->create(self::input(Binding::object($request->json()->all()))), 201);
    }

    public function get(string $id): JsonResponse
    {
        return self::json($this->questions->get(Binding::uuid($id)));
    }

    public function versions(string $id): JsonResponse
    {
        return self::json($this->questions->history(Binding::uuid($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return self::json($this->questions->update(Binding::uuid($id), self::input(Binding::object($request->json()->all())), Versioning::expected($request)));
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->questions->review(Binding::uuid($id), Binding::string($b['action'] ?? null), Binding::optionalString($b['note'] ?? null), Versioning::expected($request)));
    }

    public function delete(string $id): Response
    {
        $this->questions->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function pools(Request $request): JsonResponse
    {
        return self::json($this->pools->list(Binding::optionalUuid($request->query('subjectId'))));
    }

    public function createPool(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->pools->create(Binding::uuid($b['subjectId'] ?? null), Binding::text($b['name'] ?? null), self::uuids($b['questionIds'] ?? [])), 201);
    }

    public function pool(string $id): JsonResponse
    {
        return self::json($this->pools->get(Binding::uuid($id)));
    }

    public function updatePool(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->pools->update(
            Binding::uuid($id), Binding::uuid($b['subjectId'] ?? null), Binding::text($b['name'] ?? null), self::uuids($b['questionIds'] ?? []), Versioning::expected($request),
        ));
    }

    public function deletePool(string $id): Response
    {
        $this->pools->delete(Binding::uuid($id));

        return response()->noContent();
    }

    /**
     * The Kotlin `QuestionWriteDto` with its defaults (difficulty 3, one mark, Arabic).
     *
     * @param  array<string, mixed>  $b
     * @return QuestionInput
     */
    public static function input(array $b): array
    {
        $bloom = $b['bloomLevel'] ?? null;
        $marks = $b['defaultMarks'] ?? 1;
        if (! is_int($marks) && ! is_float($marks) && ! (is_string($marks) && is_numeric($marks))) {
            throw new MalformedBodyProblem;
        }
        $difficulty = $b['difficulty'] ?? 3;
        if (! is_int($difficulty)) {
            throw new MalformedBodyProblem;
        }

        return [
            'subjectId' => Binding::uuid($b['subjectId'] ?? null), 'gradeNodeId' => Binding::optionalUuid($b['gradeNodeId'] ?? null),
            'unitId' => Binding::optionalUuid($b['unitId'] ?? null), 'lessonId' => Binding::optionalUuid($b['lessonId'] ?? null),
            'objectiveId' => Binding::optionalUuid($b['objectiveId'] ?? null), 'type' => Binding::enum($b['type'] ?? null, QuestionRules::TYPES),
            'difficulty' => $difficulty, 'bloomLevel' => $bloom === null ? null : Binding::enum($bloom, QuestionRules::BLOOM_LEVELS),
            'defaultMarks' => is_float($marks) ? rtrim(rtrim(sprintf('%.6F', $marks), '0'), '.') : (string) $marks, 'lang' => Binding::optionalString($b['lang'] ?? null) ?? 'ar',
            'tags' => array_map(Binding::string(...), Binding::list($b['tags'] ?? [])), 'stem' => Binding::object($b['stem'] ?? null),
            'options' => array_map(self::option(...), Binding::list($b['options'] ?? [])), 'answerSpec' => self::optionalObject($b['answerSpec'] ?? null),
            'rubric' => self::optionalObject($b['rubric'] ?? null),
        ];
    }

    /** @return QuestionOption */
    private static function option(mixed $o): array
    {
        $o = Binding::object($o);

        return ['body' => Binding::object($o['body'] ?? null), 'correct' => Binding::optionalBool($o['correct'] ?? null) ?? false, 'fixed' => Binding::optionalBool($o['fixed'] ?? null) ?? false];
    }

    /** @return array<string, mixed>|null */
    private static function optionalObject(mixed $v): ?array
    {
        return $v === null ? null : Binding::object($v);
    }

    /** A Spring `Boolean` request parameter: true or false, false when absent. */
    private static function flag(mixed $v): bool
    {
        return match ($v) {
            null, 'false' => false,
            'true' => true,
            default => throw new MalformedBodyProblem,
        };
    }

    /** @return list<string> */
    private static function uuids(mixed $value): array
    {
        return array_map(static fn (mixed $v): string => strtolower(Binding::uuid($v)), Binding::list($value ?? []));
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
