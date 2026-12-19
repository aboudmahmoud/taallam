<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Assessment\Exams\ExamService;
use App\Modules\Assessment\Questions\QuestionRules;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Exams (Kotlin `AssessmentController`, exam part, R12).
 *
 * @phpstan-import-type ExamInput from ExamService
 * @phpstan-import-type SectionInput from ExamService
 * @phpstan-import-type BlueprintRule from ExamService
 */
final readonly class ExamsController
{
    public function __construct(private ExamService $exams) {}

    public function list(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $templates = $request->query('templates');

        return self::json($this->exams->list(
            Binding::optionalUuid($request->query('subjectId')), $status === null ? null : Binding::enum($status, ExamService::STATUSES),
            match ($templates) {
                null => null,
                'true' => true,
                'false' => false,
                default => throw new MalformedBodyProblem,
            },
            Binding::optionalString($request->query('q')), Binding::optionalString($request->query('cursor')), Binding::optionalInt($request->query('limit')),
        )->jsonSerialize());
    }

    public function create(Request $request): JsonResponse
    {
        return self::json($this->exams->create(self::input(Binding::object($request->json()->all()))), 201);
    }

    public function get(string $id): JsonResponse
    {
        return self::json($this->exams->get(Binding::uuid($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return self::json($this->exams->update(Binding::uuid($id), self::input(Binding::object($request->json()->all())), Versioning::expected($request)));
    }

    public function delete(string $id): Response
    {
        $this->exams->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function structure(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->exams->saveStructure(Binding::uuid($id), array_map(self::section(...), Binding::list($b['sections'] ?? null)), Versioning::expected($request)));
    }

    public function blueprint(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $seed = $b['seed'] ?? null;
        if ($seed !== null && ! is_int($seed)) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->exams->generateFromBlueprint(Binding::uuid($id), array_map(self::rule(...), Binding::list($b['rules'] ?? null)), $seed, Versioning::expected($request)));
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->exams->review(Binding::uuid($id), Binding::string($b['action'] ?? null), Binding::optionalString($b['note'] ?? null), Versioning::expected($request)));
    }

    public function copy(Request $request, string $id): JsonResponse
    {
        $b = $request->getContent() === '' ? [] : Binding::object($request->json()->all());
        $title = $b['title'] ?? null;

        return self::json($this->exams->copy(
            Binding::uuid($id), $title === null ? null : Binding::text($title), Binding::optionalBool($b['asTemplate'] ?? null) ?? false,
            self::optionalDate($b['heldOn'] ?? null),
        ), 201);
    }

    public function variants(string $id): JsonResponse
    {
        return self::json($this->exams->variants(Binding::uuid($id)));
    }

    /**
     * The Kotlin `ExamWriteDto` with its defaults.
     *
     * @param  array<string, mixed>  $b
     * @return ExamInput
     */
    private static function input(array $b): array
    {
        $term = $b['termLabel'] ?? null;
        $mode = $b['mode'] ?? null;

        return [
            'title' => Binding::text($b['title'] ?? null), 'subjectId' => Binding::uuid($b['subjectId'] ?? null), 'gradeNodeId' => Binding::uuid($b['gradeNodeId'] ?? null),
            'branchId' => Binding::optionalUuid($b['branchId'] ?? null), 'academicYearId' => Binding::optionalUuid($b['academicYearId'] ?? null),
            'instructions' => self::optionalObject($b['instructions'] ?? null), 'durationMin' => Binding::optionalInt($b['durationMin'] ?? null) ?? 60,
            'mode' => $mode === null ? 'PAPER' : Binding::enum($mode, ExamService::MODES), 'lang' => Binding::optionalString($b['lang'] ?? null) ?? 'ar',
            'heldOn' => self::optionalDate($b['heldOn'] ?? null), 'termLabel' => $term === null ? null : Binding::text($term),
            'shuffleQuestions' => Binding::optionalBool($b['shuffleQuestions'] ?? null) ?? true, 'shuffleOptions' => Binding::optionalBool($b['shuffleOptions'] ?? null) ?? true,
            'variantCount' => Binding::optionalInt($b['variantCount'] ?? null) ?? 1, 'isTemplate' => Binding::optionalBool($b['isTemplate'] ?? null) ?? false,
        ];
    }

    /** @return SectionInput */
    private static function section(mixed $s): array
    {
        $s = Binding::object($s);

        return [
            'title' => Binding::text($s['title'] ?? null), 'instructions' => self::optionalObject($s['instructions'] ?? null),
            'questions' => array_map(static function (mixed $q): array {
                $q = Binding::object($q);

                return [
                    'questionId' => strtolower(Binding::uuid($q['questionId'] ?? null)), 'questionVersionId' => self::lowerUuid($q['questionVersionId'] ?? null),
                    'marks' => self::optionalDecimal($q['marks'] ?? null), 'answerLines' => Binding::optionalInt($q['answerLines'] ?? null),
                ];
            }, Binding::list($s['questions'] ?? [])),
        ];
    }

    /** @return BlueprintRule */
    private static function rule(mixed $r): array
    {
        $r = Binding::object($r);
        $type = $r['type'] ?? null;

        return [
            'unitId' => self::lowerUuid($r['unitId'] ?? null), 'lessonId' => self::lowerUuid($r['lessonId'] ?? null), 'difficulty' => Binding::optionalInt($r['difficulty'] ?? null),
            'type' => $type === null ? null : Binding::enum($type, QuestionRules::TYPES), 'count' => Binding::int($r['count'] ?? null),
            'marks' => self::optionalDecimal($r['marks'] ?? null), 'poolId' => self::lowerUuid($r['poolId'] ?? null),
        ];
    }

    private static function lowerUuid(mixed $v): ?string
    {
        $id = Binding::optionalUuid($v);

        return $id === null ? null : strtolower($id);
    }

    private static function optionalDecimal(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
        }
        if (is_string($v) && is_numeric($v)) {
            return $v;
        }
        throw new MalformedBodyProblem;
    }

    private static function optionalDate(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw new MalformedBodyProblem;
        }

        return $v;
    }

    /** @return array<string, mixed>|null */
    private static function optionalObject(mixed $v): ?array
    {
        return $v === null ? null : Binding::object($v);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
