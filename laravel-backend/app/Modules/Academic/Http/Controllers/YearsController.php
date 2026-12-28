<?php

declare(strict_types=1);

namespace App\Modules\Academic\Http\Controllers;

use App\Modules\Academic\AcademicYears;
use App\Modules\Academic\Api\RolloverCommand;
use App\Modules\Academic\Api\RolloverException;
use App\Modules\Academic\Api\RolloverRunner;
use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\GradingPeriod;
use App\Modules\Academic\Models\Term;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Jobs\JobService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Academic years, terms, grading periods and rollover (the year part of Kotlin `AcademicController`). */
final readonly class YearsController
{
    public function __construct(private AcademicYears $years, private JobService $jobs) {}

    /** @return list<array<string, mixed>> */
    public function index(Request $request): array
    {
        return array_map(self::year(...), $this->years->listYears(Binding::optionalUuid($request->query('branchId'))));
    }

    public function store(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $year = $this->years->createYear(
            Binding::uuid($b['branchId'] ?? null), Binding::store(Binding::text($b['name'] ?? null)),
            Binding::date($b['startsOn'] ?? null), Binding::date($b['endsOn'] ?? null),
        );

        return response()->json(self::year($year), 201);
    }

    /** @return array<string, mixed> */
    public function activate(string $id): array
    {
        return self::year($this->years->activateYear(strtolower($id)));
    }

    /** @return list<array<string, mixed>> */
    public function terms(string $id): array
    {
        return array_map(self::term(...), $this->years->listTerms(strtolower($id)));
    }

    /** @return list<array<string, mixed>> */
    public function replaceTerms(Request $request, string $id): array
    {
        $input = array_map(static function (mixed $t): array {
            $t = Binding::object($t);

            return [
                'id' => Binding::optionalUuid($t['id'] ?? null), 'name' => Binding::store(Binding::text($t['name'] ?? null)),
                'ordinal' => Binding::int($t['ordinal'] ?? null), 'startsOn' => Binding::date($t['startsOn'] ?? null), 'endsOn' => Binding::date($t['endsOn'] ?? null),
            ];
        }, Binding::list($request->json()->all()));

        return array_map(self::term(...), $this->years->replaceTerms(strtolower($id), $input));
    }

    /** @return list<array<string, mixed>> */
    public function periods(string $id): array
    {
        return array_map(self::period(...), $this->years->listPeriods(strtolower($id)));
    }

    public function createPeriod(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $period = $this->years->createPeriod(
            strtolower($id), Binding::optionalUuid($b['termId'] ?? null), Binding::enum($b['kind'] ?? null, AcademicYears::PERIOD_KINDS),
            Binding::store(Binding::text($b['name'] ?? null)), Binding::date($b['startsOn'] ?? null), Binding::date($b['endsOn'] ?? null),
        );

        return response()->json(self::period($period), 201);
    }

    /** `POST /academic-years/{id}/rollover` → 202 with the job; the people module runs it. */
    public function rollover(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $target = Binding::uuid($b['targetAcademicYearId'] ?? null);
        $dryRun = Binding::bool($b['dryRun'] ?? null);
        $rule = Binding::optionalString($b['promotionRule'] ?? null);
        $copy = Binding::optionalBool($b['copyClasses'] ?? null);
        Binding::optionalBool($b['copyFeeStructures'] ?? null);
        Binding::optionalBool($b['copyTimetableTemplates'] ?? null);
        $exceptions = array_map(static function (mixed $e): RolloverException {
            $e = Binding::object($e);

            return new RolloverException(Binding::uuid($e['studentId'] ?? null), Binding::string($e['action'] ?? null), Binding::optionalUuid($e['targetClassId'] ?? null));
        }, array_key_exists('exceptions', $b) && $b['exceptions'] !== null ? Binding::list($b['exceptions']) : []);

        $runner = app()->bound(RolloverRunner::class) ? resolve(RolloverRunner::class) : null;
        if (! $runner instanceof RolloverRunner) {
            throw new DomainProblem('rollover-unavailable', 'Rollover is not available');
        }
        $rule ??= 'ALL';
        if (! in_array($rule, ['PASSED_ONLY', 'ALL', 'MANUAL'], true)) {
            throw new DomainProblem('invalid-rule', "Unknown promotion rule {$rule}");
        }
        $jobId = $runner->start(strtolower($id), new RolloverCommand($target, $dryRun, $rule, $copy ?? true, $exceptions));

        return response()->json($this->jobs->get($jobId), 202)->header('Location', "/api/v1/jobs/{$jobId}");
    }

    /** @return array<string, mixed> contract `AcademicYear` */
    public static function year(AcademicYear $y): array
    {
        return [
            'id' => $y->id, 'branchId' => $y->branch_id, 'name' => Binding::show($y->name), 'startsOn' => $y->starts_on->toDateString(),
            'endsOn' => $y->ends_on->toDateString(), 'status' => $y->status, 'version' => $y->currentVersion(),
        ];
    }

    /** @return array<string, mixed> contract `Term` */
    public static function term(Term $t): array
    {
        return ['id' => $t->id, 'name' => Binding::show($t->name), 'ordinal' => $t->ordinal, 'startsOn' => $t->starts_on->toDateString(), 'endsOn' => $t->ends_on->toDateString()];
    }

    /** @return array<string, mixed> contract `GradingPeriod` */
    public static function period(GradingPeriod $p): array
    {
        return [
            'id' => $p->id, 'termId' => $p->term_id, 'kind' => $p->kind, 'name' => Binding::show($p->name),
            'startsOn' => $p->starts_on->toDateString(), 'endsOn' => $p->ends_on->toDateString(),
        ];
    }
}
