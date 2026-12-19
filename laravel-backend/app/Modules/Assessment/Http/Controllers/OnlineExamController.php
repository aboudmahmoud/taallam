<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Assessment\Online\OnlineExamService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * M14 online exams: sittings, the student's attempt, monitoring and essay marking (Kotlin `OnlineExamController`).
 *
 * @phpstan-import-type AnswerInput from OnlineExamService
 * @phpstan-import-type EventInput from OnlineExamService
 */
final readonly class OnlineExamController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private OnlineExamService $online) {}

    public function sittings(string $id): JsonResponse
    {
        return self::json($this->online->sittingsOf(self::id($id)));
    }

    public function schedule(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->online->schedule(self::id($id), [
            'assessmentId' => Binding::optionalUuid($b['assessmentId'] ?? null), 'title' => Binding::optionalText($b['title'] ?? null),
            'classIds' => self::ids($b['classIds'] ?? []), 'windowStart' => Binding::instant($b['windowStart'] ?? null), 'windowEnd' => Binding::instant($b['windowEnd'] ?? null),
            'durationMinutes' => Binding::optionalInt($b['durationMinutes'] ?? null), 'shuffleQuestions' => Binding::optionalBool($b['shuffleQuestions'] ?? null),
            'shuffleOptions' => Binding::optionalBool($b['shuffleOptions'] ?? null), 'maxAttempts' => Binding::optionalInt($b['maxAttempts'] ?? null),
            'offlineGraceSeconds' => Binding::optionalInt($b['offlineGraceSeconds'] ?? null), 'showResultsAt' => Binding::optionalInstant($b['showResultsAt'] ?? null),
        ]), 201);
    }

    public function monitor(string $id): JsonResponse
    {
        return self::json($this->online->monitor(self::id($id)));
    }

    public function accommodations(Request $request, string $id): Response
    {
        $this->online->setAccommodations(self::id($id), array_map(static function (mixed $x): array {
            $a = Binding::object($x);

            return [
                'studentId' => strtolower(Binding::uuid($a['studentId'] ?? null)), 'extraMinutes' => Binding::optionalInt($a['extraMinutes'] ?? null) ?? 0,
                'makeUpWindowStart' => Binding::optionalInstant($a['makeUpWindowStart'] ?? null), 'makeUpWindowEnd' => Binding::optionalInstant($a['makeUpWindowEnd'] ?? null),
            ];
        }, Binding::list($request->json()->all())));

        return response()->noContent();
    }

    public function mine(): JsonResponse
    {
        return self::json($this->online->mine());
    }

    public function ofStudent(string $studentId): JsonResponse
    {
        return self::json($this->online->ofStudent(self::id($studentId)));
    }

    public function start(Request $request, string $id): JsonResponse
    {
        $raw = $request->getContent() === '' ? [] : $request->json()->all();
        $b = Binding::object($raw);
        Binding::optionalInstant($b['clientTime'] ?? null);

        return self::json($this->online->start(self::id($id), Binding::optionalString($b['deviceId'] ?? null)), 201);
    }

    public function resume(string $id): JsonResponse
    {
        return self::json($this->online->resume(self::id($id)));
    }

    public function save(Request $request, string $id): JsonResponse
    {
        return self::json($this->online->save(self::id($id), self::answers($request->json()->all()), $request->header('X-Device-Id')), 202);
    }

    public function events(Request $request, string $id): Response
    {
        $this->online->logEvents(self::id($id), array_map(static function (mixed $x): array {
            $e = Binding::object($x);
            $detail = $e['detail'] ?? null;

            return ['kind' => Binding::enum($e['kind'] ?? null, OnlineExamService::INTEGRITY_KINDS), 'at' => Binding::instant($e['at'] ?? null), 'detail' => $detail === null ? null : Binding::object($detail)];
        }, Binding::list($request->json()->all())), $request->header('X-Device-Id'));

        return response()->noContent();
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $raw = $request->getContent() === '' ? [] : $request->json()->all();

        return self::json($this->online->submit(self::id($id), self::answers($raw), $request->header('X-Device-Id')));
    }

    public function queue(Request $request): JsonResponse
    {
        $sitting = $request->query('sittingId');

        return self::json($this->online->gradingQueue($sitting === null ? null : self::id($sitting)));
    }

    public function gradeEssay(Request $request, string $id): Response
    {
        $b = Binding::object($request->json()->all());
        $rubric = $b['rubricScores'] ?? null;
        $this->online->gradeEssay(self::id($id), [
            'examQuestionId' => strtolower(Binding::uuid($b['examQuestionId'] ?? null)), 'marks' => self::decimal($b['marks'] ?? null),
            'rubricScores' => self::rubric($rubric), 'feedback' => Binding::optionalString($b['feedback'] ?? null),
        ]);

        return response('', 200);
    }

    /**
     * Rubric scores by criterion index. PHP decodes {"0": 2, "1": 1} to a list, so a list is read the same way.
     *
     * @return array<string, string>|null
     */
    private static function rubric(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (! is_array($raw)) {
            throw new MalformedBodyProblem;
        }
        $out = [];
        foreach ($raw as $k => $v) {
            $out[(string) $k] = self::decimal($v);
        }

        return $out;
    }

    /** @return list<AnswerInput> */
    private static function answers(mixed $raw): array
    {
        return array_map(static function (mixed $x): array {
            $a = Binding::object($x);

            return [
                'examQuestionId' => strtolower(Binding::uuid($a['examQuestionId'] ?? null)), 'clientSeq' => Binding::int($a['clientSeq'] ?? null),
                'clientSavedAt' => Binding::instant($a['clientSavedAt'] ?? null), 'response' => Binding::object($a['response'] ?? null),
            ];
        }, Binding::list($raw));
    }

    private static function decimal(mixed $v): string
    {
        return match (true) {
            is_int($v) => (string) $v,
            is_float($v) => sprintf('%.10F', $v),
            is_string($v) && is_numeric($v) => $v,
            default => (string) Binding::int($v),
        };
    }

    /** @return list<string> */
    private static function ids(mixed $v): array
    {
        return array_map(static fn (mixed $x): string => strtolower(Binding::uuid($x)), Binding::list($v));
    }

    private static function id(mixed $v): string
    {
        return strtolower(Binding::uuid($v));
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
