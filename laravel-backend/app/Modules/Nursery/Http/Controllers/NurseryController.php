<?php

declare(strict_types=1);

namespace App\Modules\Nursery\Http\Controllers;

use App\Modules\Nursery\Milestones\MilestoneService;
use App\Modules\Nursery\Pickups\PickupService;
use App\Modules\Nursery\Reports\ReportService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M31 nursery mode (Kotlin `NurseryController`). */
final readonly class NurseryController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private ReportService $reports, private PickupService $pickups, private MilestoneService $milestones) {}

    public function reports(Request $request): JsonResponse
    {
        $day = self::query($request, 'day');

        return self::json($this->reports->list(self::uuidQuery($request, 'classId'), self::uuidQuery($request, 'studentId'), $day === null ? null : Binding::date($day)));
    }

    public function save(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentId'], $b['day'])) {
            throw new MalformedBodyProblem;
        }
        $entries = array_map(static function (mixed $e): array {
            $e = Binding::object($e);
            if (! isset($e['kind'], $e['at'])) {
                throw new MalformedBodyProblem;
            }

            return [
                'id' => Binding::optionalUuid($e['id'] ?? null), 'kind' => Binding::string($e['kind']), 'at' => Binding::string($e['at']),
                'data' => isset($e['data']) ? Binding::object($e['data']) : [], 'photoFileId' => Binding::optionalUuid($e['photoFileId'] ?? null),
            ];
        }, isset($b['entries']) ? Binding::list($b['entries']) : []);

        return self::json($this->reports->save([
            'studentId' => Binding::uuid($b['studentId']), 'day' => Binding::date($b['day']), 'mood' => Binding::optionalString($b['mood'] ?? null),
            'notes' => Binding::optionalString($b['notes'] ?? null), 'entries' => $entries,
        ]));
    }

    public function send(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['day'])) {
            throw new MalformedBodyProblem;
        }

        return self::json(['sent' => $this->reports->send(Binding::date($b['day']), Binding::optionalUuid($b['classId'] ?? null))], 202);
    }

    public function settings(): JsonResponse
    {
        return self::json($this->reports->settings());
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['sendAt'], $b['autoSend'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->reports->saveSettings(Binding::string($b['sendAt']), Binding::bool($b['autoSend'])));
    }

    public function incidents(Request $request): JsonResponse
    {
        return self::json($this->reports->incidents(self::requiredUuid($request, 'studentId')));
    }

    public function incident(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentId'], $b['kind'], $b['description'], $b['at'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->reports->incident([
            'studentId' => Binding::uuid($b['studentId']), 'kind' => Binding::string($b['kind']), 'description' => Binding::string($b['description']),
            'actionTaken' => Binding::optionalString($b['actionTaken'] ?? null), 'at' => Binding::instant($b['at']),
            'notifyParentNow' => isset($b['notifyParentNow']) ? Binding::bool($b['notifyParentNow']) : true,
        ]), 201);
    }

    public function milestones(Request $request): JsonResponse
    {
        return self::json($this->milestones->progress(self::uuidQuery($request, 'studentId')));
    }

    public function rate(Request $request): Response
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentId'], $b['milestoneId'], $b['rating'])) {
            throw new MalformedBodyProblem;
        }
        $this->milestones->rate(Binding::uuid($b['studentId']), Binding::uuid($b['milestoneId']), Binding::string($b['rating']), Binding::optionalString($b['note'] ?? null));

        return response()->noContent(201);
    }

    public function authorizations(Request $request): JsonResponse
    {
        return self::json($this->pickups->list(self::requiredUuid($request, 'studentId')));
    }

    public function authorize(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentId'], $b['fullName'], $b['phone'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->pickups->add([
            'studentId' => Binding::uuid($b['studentId']), 'fullName' => Binding::string($b['fullName']), 'relation' => Binding::optionalString($b['relation'] ?? null),
            'phone' => Binding::string($b['phone']), 'photoFileId' => Binding::optionalUuid($b['photoFileId'] ?? null), 'validTo' => Binding::optionalDate($b['validTo'] ?? null),
        ]), 201);
    }

    public function revoke(string $id): Response
    {
        $this->pickups->revoke(Binding::uuid($id));

        return response()->noContent();
    }

    public function code(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentId'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->pickups->sendCode(Binding::uuid($b['studentId']), Binding::uuid($id)), 201);
    }

    public function pickups(Request $request): JsonResponse
    {
        $day = self::query($request, 'day');

        return self::json($this->pickups->pickups($day === null ? null : Binding::date($day)));
    }

    public function verify(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentId'], $b['method'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->pickups->verify([
            'studentId' => Binding::uuid($b['studentId']), 'authorizationId' => Binding::optionalUuid($b['authorizationId'] ?? null),
            'method' => Binding::string($b['method']), 'code' => Binding::optionalString($b['code'] ?? null),
        ]), 201);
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

        return $v === null ? null : Binding::uuid($v);
    }

    private static function requiredUuid(Request $request, string $name): string
    {
        return Binding::uuid(self::query($request, $name) ?? throw new MalformedBodyProblem);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
