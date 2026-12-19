<?php

declare(strict_types=1);

namespace App\Modules\Grading\Http\Controllers;

use App\Modules\Grading\Calc\AbsentPolicy;
use App\Modules\Grading\Calc\CategoryKey;
use App\Modules\Grading\Calc\ExcusedPolicy;
use App\Modules\Grading\Calc\RankMethod;
use App\Modules\Grading\Calc\Rounding;
use App\Modules\Grading\Calc\ScaleKind;
use App\Modules\Grading\Marks\MarkService;
use App\Modules\Grading\Results\ResultService;
use App\Modules\Grading\Results\SchemeInput;
use App\Modules\Grading\Results\Schemes;
use App\Modules\Grading\Support\Num;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Versioning\Versioning;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Assessments and marks (M15), schemes and results (M16) (Kotlin `GradingController`).
 *
 * @phpstan-import-type MarkWrite from MarkService
 */
final readonly class GradingController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private MarkService $marks, private ResultService $results) {}

    // ─────────────── assessments and marks ───────────────

    public function assessments(Request $request): JsonResponse
    {
        return self::json($this->marks->list(
            self::queryUuid($request, 'teachingAssignmentId'), self::queryUuid($request, 'gradingPeriodId'),
            $request->query('status') === null ? null : Binding::enum($request->query('status'), MarkService::STATUSES),
        ));
    }

    public function createAssessment(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->marks->create([
            'teachingAssignmentId' => self::id($b['teachingAssignmentId'] ?? null), 'categoryKey' => Binding::enum($b['categoryKey'] ?? null, array_column(CategoryKey::cases(), 'value')),
            'gradingPeriodId' => self::id($b['gradingPeriodId'] ?? null), 'title' => Binding::text($b['title'] ?? null), 'heldOn' => Binding::optionalDate($b['heldOn'] ?? null),
            'maxMarks' => Num::of($b['maxMarks'] ?? throw new MalformedBodyProblem), 'examId' => self::optionalId($b['examId'] ?? null),
            'sittingId' => self::optionalId($b['sittingId'] ?? null),
        ]), 201);
    }

    public function sheet(string $id): JsonResponse
    {
        return self::sheetResponse($this->marks->sheet(self::id($id)));
    }

    public function saveMarks(Request $request, string $id): JsonResponse
    {
        $rows = array_map(static function (mixed $x): array {
            $r = Binding::object($x);

            return [
                'studentId' => self::id($r['studentId'] ?? null), 'value' => Num::field($r['value'] ?? null),
                'special' => isset($r['special']) ? Binding::enum($r['special'], MarkService::SPECIALS) : null, 'comment' => Binding::optionalString($r['comment'] ?? null),
                'baseVersion' => Binding::optionalInt($r['baseVersion'] ?? null),
            ];
        }, Binding::list($request->json()->all()));

        return self::sheetResponse($this->marks->save(self::id($id), $rows, Versioning::expected($request)));
    }

    public function workflow(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->marks->transition(self::id($id), Binding::enum($b['action'] ?? null, MarkService::ACTIONS), Binding::optionalString($b['comment'] ?? null),
            Binding::optionalDate($b['releaseOn'] ?? null)));
    }

    public function workflowHistory(string $id): JsonResponse
    {
        return self::json($this->marks->events(self::id($id)));
    }

    public function amend(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->marks->amend(self::id($id), [
            'newValue' => Num::field($b['newValue'] ?? null), 'special' => isset($b['special']) ? Binding::enum($b['special'], MarkService::SPECIALS) : null,
            'reason' => Binding::string($b['reason'] ?? null),
        ]), 201);
    }

    public function history(string $id): JsonResponse
    {
        return self::json($this->marks->history(self::id($id)));
    }

    public function pendingAmendments(): JsonResponse
    {
        return self::json($this->marks->pendingAmendments());
    }

    public function decideAmendment(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->marks->decideAmendment(self::id($id), Binding::bool($b['approve'] ?? null), Binding::optionalString($b['comment'] ?? null)));
    }

    // ─────────────── schemes and results ───────────────

    public function schemes(Request $request): JsonResponse
    {
        return self::json($this->results->listSchemes(self::id($request->query('academicYearId')), self::queryUuid($request, 'gradeNodeId'), self::queryUuid($request, 'subjectId')));
    }

    public function createScheme(Request $request): JsonResponse
    {
        return self::json($this->results->createScheme(self::scheme(Binding::object($request->json()->all()))), 201);
    }

    public function updateScheme(Request $request, string $id): JsonResponse
    {
        return self::json($this->results->updateScheme(self::id($id), self::scheme(Binding::object($request->json()->all())), Versioning::expected($request)));
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->results->preview(self::id($id), [
            'periodKind' => Binding::enum($b['periodKind'] ?? null, ResultService::PERIOD_KINDS), 'periodRef' => self::optionalId($b['periodRef'] ?? null),
            'from' => Binding::optionalDate($b['from'] ?? null), 'to' => Binding::optionalDate($b['to'] ?? null),
            'classIds' => array_map(self::id(...), isset($b['classIds']) ? Binding::list($b['classIds']) : []),
        ]));
    }

    public function results(Request $request): JsonResponse
    {
        $kind = $request->query('periodKind');

        return self::json($this->results->results(
            self::queryUuid($request, 'studentId'), self::queryUuid($request, 'classId'), self::queryUuid($request, 'subjectId'),
            $kind === null ? null : Binding::enum($kind, ResultService::PERIOD_KINDS), self::queryUuid($request, 'periodRef'),
            Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')),
        ));
    }

    /** @param array<string, mixed> $b */
    private static function scheme(array $b): SchemeInput
    {
        return new SchemeInput(
            self::id($b['academicYearId'] ?? null), self::optionalId($b['gradeNodeId'] ?? null), self::optionalId($b['subjectId'] ?? null), Binding::optionalString($b['track'] ?? null),
            ScaleKind::from(Binding::enum($b['scaleKind'] ?? 'PERCENT', array_column(ScaleKind::cases(), 'value'))),
            isset($b['passThreshold']) ? Num::of($b['passThreshold']) : BigDecimal::of(50),
            Rounding::from(Binding::enum($b['rounding'] ?? 'HALF_UP', array_column(Rounding::cases(), 'value'))),
            isset($b['decimals']) ? Binding::int($b['decimals']) : 2,
            RankMethod::from(Binding::enum($b['rankMethod'] ?? 'COMPETITION', array_column(RankMethod::cases(), 'value'))),
            AbsentPolicy::from(Binding::enum($b['absentPolicy'] ?? 'ZERO', array_column(AbsentPolicy::cases(), 'value'))),
            ExcusedPolicy::from(Binding::enum($b['excusedPolicy'] ?? 'EXCLUDE', array_column(ExcusedPolicy::cases(), 'value'))),
            Schemes::categoriesFromBody(Binding::list($b['categories'] ?? null)),
            Schemes::bandsFromBody(isset($b['bands']) ? Binding::list($b['bands']) : []),
        );
    }

    /** @param array<string, mixed> $sheet */
    private static function sheetResponse(array $sheet): JsonResponse
    {
        $r = self::json($sheet);
        $r->headers->set('ETag', (string) $sheet['etag']);

        return $r;
    }

    private static function queryUuid(Request $request, string $name): ?string
    {
        $v = $request->query($name);

        return $v === null ? null : self::id($v);
    }

    private static function id(mixed $v): string
    {
        return strtolower(Binding::uuid($v));
    }

    private static function optionalId(mixed $v): ?string
    {
        return $v === null ? null : self::id($v);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
