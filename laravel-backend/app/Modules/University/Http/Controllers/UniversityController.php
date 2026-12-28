<?php

declare(strict_types=1);

namespace App\Modules\University\Http\Controllers;

use App\Modules\University\Catalog\CatalogService;
use App\Modules\University\Registrations\RegistrationService;
use App\Modules\University\Rules\UniversityRules;
use App\Modules\University\Support\Dec;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M32 university mode (Kotlin `UniversityController`). */
final readonly class UniversityController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private CatalogService $catalog, private RegistrationService $registrations) {}

    public function courses(Request $request): JsonResponse
    {
        return self::json(array_map(CatalogService::courseJson(...), $this->catalog->courses(self::uuidQuery($request, 'departmentId'), self::query($request, 'q'))));
    }

    public function createCourse(Request $request): JsonResponse
    {
        return self::json(CatalogService::courseJson($this->catalog->saveCourse(null, self::course($request))), 201);
    }

    public function updateCourse(Request $request, string $id): JsonResponse
    {
        return self::json(CatalogService::courseJson($this->catalog->saveCourse(Binding::uuid($id), self::course($request))));
    }

    public function terms(): JsonResponse
    {
        return self::json($this->catalog->terms());
    }

    public function sections(Request $request): JsonResponse
    {
        $term = self::uuidQuery($request, 'termId') ?? throw new MalformedBodyProblem;

        return self::json(array_map(CatalogService::sectionJson(...), $this->catalog->sections($term, self::uuidQuery($request, 'courseId'))));
    }

    public function createSection(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['courseId'], $b['termId'], $b['code'], $b['capacity'])) {
            throw new MalformedBodyProblem;
        }
        $meetings = array_map(static function (mixed $m): array {
            $m = Binding::object($m);
            if (! isset($m['dayOfWeek'], $m['startsAt'], $m['endsAt'])) {
                throw new MalformedBodyProblem;
            }

            return ['dayOfWeek' => Binding::int($m['dayOfWeek']), 'startsAt' => Binding::string($m['startsAt']), 'endsAt' => Binding::string($m['endsAt'])];
        }, isset($b['meetings']) ? Binding::list($b['meetings']) : []);

        return self::json(CatalogService::sectionJson($this->catalog->createSection([
            'courseId' => Binding::uuid($b['courseId']), 'termId' => Binding::uuid($b['termId']), 'code' => Binding::string($b['code']),
            'instructorId' => Binding::optionalUuid($b['instructorId'] ?? null), 'capacity' => Binding::int($b['capacity']), 'roomId' => Binding::optionalUuid($b['roomId'] ?? null),
            'meetings' => $meetings,
        ])), 201);
    }

    public function grade(Request $request, string $id): JsonResponse
    {
        $entries = array_map(static function (mixed $e): array {
            $e = Binding::object($e);
            if (! isset($e['studentId'], $e['letter'])) {
                throw new MalformedBodyProblem;
            }

            return ['studentId' => Binding::uuid($e['studentId']), 'letter' => Binding::string($e['letter'])];
        }, Binding::list($request->json()->all()));

        return self::json(array_map(RegistrationService::json(...), $this->registrations->grade(Binding::uuid($id), $entries)));
    }

    public function window(string $id): JsonResponse
    {
        $termId = Binding::uuid($id);

        return self::json(CatalogService::windowJson($this->catalog->window($termId) ?? throw new NotFoundProblem('RegistrationWindow', $termId)));
    }

    public function saveWindow(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['opensAt'], $b['closesAt'], $b['withdrawUntil'])) {
            throw new MalformedBodyProblem;
        }

        return self::json(CatalogService::windowJson($this->catalog->saveWindow(
            Binding::uuid($id), Binding::instant($b['opensAt']), Binding::instant($b['closesAt']), Binding::instant($b['withdrawUntil']),
        )));
    }

    public function rules(): JsonResponse
    {
        return self::json($this->catalog->rules()->toArray());
    }

    public function saveRules(Request $request): JsonResponse
    {
        return self::json($this->catalog->saveRules(UniversityRules::fromArray(Binding::object($request->json()->all())))->toArray());
    }

    public function registrations(Request $request): JsonResponse
    {
        return self::json(array_map(RegistrationService::json(...), $this->registrations->list(
            self::uuidQuery($request, 'studentId'), self::uuidQuery($request, 'termId'), self::uuidQuery($request, 'sectionId'),
        )));
    }

    public function register(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['sectionId'])) {
            throw new MalformedBodyProblem;
        }

        return self::json(RegistrationService::json($this->registrations->register(Binding::uuid($b['sectionId']), Binding::optionalUuid($b['studentId'] ?? null))), 201);
    }

    public function drop(string $id): JsonResponse
    {
        return self::json(RegistrationService::json($this->registrations->drop(Binding::uuid($id))));
    }

    public function standing(string $id): JsonResponse
    {
        return self::json($this->registrations->standing(Binding::uuid($id)));
    }

    /** @return array{departmentNodeId: string, code: string, title: array{ar: string, en: string|null}, creditHours: BigDecimal, prerequisite: mixed} */
    private static function course(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['departmentNodeId'], $b['code'], $b['title'], $b['creditHours'])) {
            throw new MalformedBodyProblem;
        }

        return [
            'departmentNodeId' => Binding::uuid($b['departmentNodeId']), 'code' => Binding::string($b['code']), 'title' => Binding::text($b['title']),
            'creditHours' => Dec::of($b['creditHours']), 'prerequisite' => $b['prerequisite'] ?? null,
        ];
    }

    private static function query(Request $request, string $name): ?string
    {
        $v = $request->query($name);
        if ($v !== null && ! is_string($v)) {
            throw new MalformedBodyProblem;
        }

        return $v;
    }

    private static function uuidQuery(Request $request, string $name): ?string
    {
        $v = self::query($request, $name);

        return $v === null || $v === '' ? null : Binding::uuid($v);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
