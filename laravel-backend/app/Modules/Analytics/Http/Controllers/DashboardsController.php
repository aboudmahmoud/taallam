<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Dashboards\Dashboards;
use App\Modules\Analytics\Support\Periods;
use App\Modules\Analytics\Surveys\Surveys;
use App\Modules\Analytics\Teachers\Observations;
use App\Platform\Cache\ResultCache;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Dashboards, classroom observations and surveys (M28, M30; Kotlin `AnalyticsController`). */
final readonly class DashboardsController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private Dashboards $dashboards, private Periods $periods, private ResultCache $cache, private Observations $observations, private Surveys $surveys) {}

    public function dashboard(Request $request, string $kind): JsonResponse
    {
        $scope = self::query($request, 'scopeId');
        $scope = $scope === null ? null : Binding::uuid($scope);
        $ref = self::query($request, 'periodRef');
        $period = $this->periods->resolve(self::query($request, 'periodKind'), $ref === null ? null : Binding::uuid($ref),
            Binding::optionalDate(self::query($request, 'from')), Binding::optionalDate(self::query($request, 'to')));
        // The platform console counts institutions with a few small queries and must show a new one at once.
        $build = fn (): array => $this->dashboards->build($kind, $scope, $period);

        return self::json($kind === 'platform' ? $build() : $this->cache->get('dashboard', [$kind, $scope, $period->json()], $build));
    }

    public function observe(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['teacherId'], $b['observedOn'], $b['scores'])) {
            throw new MalformedBodyProblem;
        }
        $scores = [];
        foreach (Binding::object($b['scores']) as $k => $v) {
            if (! is_int($v) && ! is_float($v)) {
                throw new MalformedBodyProblem;
            }
            $scores[(string) $k] = (float) $v;
        }

        return self::json(['id' => $this->observations->observe(
            Binding::uuid($b['teacherId']), Binding::optionalUuid($b['classSectionId'] ?? null), Binding::optionalUuid($b['subjectId'] ?? null),
            Binding::date($b['observedOn']), Binding::optionalUuid($b['formId'] ?? null), $scores, Binding::optionalString($b['notes'] ?? null),
            Binding::optionalBool($b['sharedWithTeacher'] ?? null) ?? true,
        )], 201);
    }

    public function surveys(): JsonResponse
    {
        return self::json($this->surveys->list());
    }

    public function createSurvey(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['title'], $b['questions'], $b['audience'], $b['opensOn'], $b['closesOn'])) {
            throw new MalformedBodyProblem;
        }
        $questions = array_map(static function (mixed $q): array {
            $q = Binding::object($q);

            return ['key' => Binding::string($q['key'] ?? null), 'text' => Binding::text($q['text'] ?? null)];
        }, Binding::list($b['questions']));

        return self::json($this->surveys->create(Binding::text($b['title']), $questions, Binding::string($b['audience']),
            Binding::date($b['opensOn']), Binding::date($b['closesOn'])), 201);
    }

    public function surveyTeachers(string $id): JsonResponse
    {
        return self::json($this->surveys->teachers(Binding::uuid($id)));
    }

    public function respond(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! array_key_exists('answers', $b)) {
            throw new MalformedBodyProblem;
        }

        return self::json(['id' => $this->surveys->respond(Binding::uuid($id), Binding::optionalUuid($b['subjectTeacherId'] ?? null), Binding::object($b['answers']))], 201);
    }

    private static function query(Request $request, string $name): ?string
    {
        $v = $request->query($name);

        return is_string($v) ? $v : null;
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
