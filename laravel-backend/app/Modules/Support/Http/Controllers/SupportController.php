<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Modules\Support\Lessons\LessonQaService;
use App\Modules\Support\Plans\ImprovementPlanService;
use App\Modules\Support\Tickets\TicketService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M10 endpoints (Kotlin `SupportController`): tickets, lesson Q&A and improvement plans. */
final readonly class SupportController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private TicketService $tickets, private LessonQaService $qa, private ImprovementPlanService $plans) {}

    public function tickets(Request $request): JsonResponse
    {
        return self::json($this->tickets->list(self::query($request, 'status'), self::query($request, 'cursor'), Binding::optionalInt(self::queryInt($request, 'limit'))));
    }

    public function createTicket(Request $request): JsonResponse
    {
        return self::json($this->tickets->create(self::ticketInput($request)), 201);
    }

    public function ticket(string $id): JsonResponse
    {
        $t = $this->tickets->get(Binding::uuid($id));

        return self::json($t)->setEtag((string) $t['version']);
    }

    public function updateTicket(Request $request, string $id): JsonResponse
    {
        $t = $this->tickets->update(Binding::uuid($id), self::ticketInput($request), Versioning::expected($request));

        return self::json($t)->setEtag((string) $t['version']);
    }

    public function comment(Request $request, string $id): JsonResponse
    {
        $b = self::body($request);
        if (! array_key_exists('body', $b)) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->tickets->comment(Binding::uuid($id), Binding::string($b['body']), Binding::optionalBool($b['internal'] ?? null) ?? false), 201);
    }

    public function questions(string $id): JsonResponse
    {
        return self::json($this->qa->list(Binding::uuid($id)));
    }

    public function ask(Request $request, string $id): JsonResponse
    {
        return self::json($this->qa->ask(Binding::uuid($id), self::text($request)), 201);
    }

    public function answer(Request $request, string $id): JsonResponse
    {
        return self::json($this->qa->answer(Binding::uuid($id), self::text($request)), 201);
    }

    public function plans(Request $request): JsonResponse
    {
        $student = self::query($request, 'studentId');

        return self::json($this->plans->list($student === null ? null : Binding::uuid($student)));
    }

    public function createPlan(Request $request): JsonResponse
    {
        return self::json($this->plans->create(self::plan($request)), 201);
    }

    public function updatePlan(Request $request, string $id): JsonResponse
    {
        $p = $this->plans->update(Binding::uuid($id), self::plan($request), Versioning::expected($request));

        return self::json($p)->setEtag((string) $p['version']);
    }

    /** @return array{kind: string|null, category: string|null, subject: string|null, body: string|null, studentId: string|null, status: string|null, priority: string|null, assigneeId: string|null, satisfaction: int|null} */
    private static function ticketInput(Request $request): array
    {
        $b = self::body($request);

        return [
            'kind' => Binding::optionalString($b['kind'] ?? null), 'category' => Binding::optionalString($b['category'] ?? null),
            'subject' => Binding::optionalString($b['subject'] ?? null), 'body' => Binding::optionalString($b['body'] ?? null),
            'studentId' => Binding::optionalUuid($b['studentId'] ?? null), 'status' => Binding::optionalString($b['status'] ?? null),
            'priority' => Binding::optionalString($b['priority'] ?? null), 'assigneeId' => Binding::optionalUuid($b['assigneeId'] ?? null),
            'satisfaction' => Binding::optionalInt($b['satisfaction'] ?? null),
        ];
    }

    /**
     * @return array{studentId: string, ownerId: string|null, status: string, startsOn: CarbonImmutable, reviewsOn: CarbonImmutable, parentVisible: bool,
     *     goals: list<array{id: string|null, subjectId: string|null, description: array{ar: string, en: string|null}, measure: string|null, status: string, followUps: list<array{dueOn: string, doneOn: string|null, note: string|null}>}>}
     */
    private static function plan(Request $request): array
    {
        $b = self::body($request);
        if (! isset($b['studentId'], $b['startsOn'], $b['reviewsOn'])) {
            throw new MalformedBodyProblem;
        }
        $goals = [];
        foreach (Binding::list($b['goals'] ?? []) as $g) {
            $g = Binding::object($g);
            $d = Binding::object($g['description'] ?? null);
            if (! array_key_exists('ar', $d)) {
                throw new MalformedBodyProblem;
            }
            $followUps = [];
            foreach (Binding::list($g['followUps'] ?? []) as $f) {
                $f = Binding::object($f);
                if (! array_key_exists('dueOn', $f)) {
                    throw new MalformedBodyProblem;
                }
                $done = Binding::optionalDate($f['doneOn'] ?? null);
                $followUps[] = ['dueOn' => Binding::date($f['dueOn'])->toDateString(), 'doneOn' => $done?->toDateString(), 'note' => Binding::optionalString($f['note'] ?? null)];
            }
            $goals[] = [
                'id' => Binding::optionalUuid($g['id'] ?? null), 'subjectId' => Binding::optionalUuid($g['subjectId'] ?? null),
                'description' => ['ar' => Binding::string($d['ar']), 'en' => Binding::optionalString($d['en'] ?? null)],
                'measure' => Binding::optionalString($g['measure'] ?? null), 'status' => Binding::optionalString($g['status'] ?? null) ?? 'OPEN', 'followUps' => $followUps,
            ];
        }

        return [
            'studentId' => Binding::uuid($b['studentId']), 'ownerId' => Binding::optionalUuid($b['ownerId'] ?? null),
            'status' => Binding::optionalString($b['status'] ?? null) ?? 'ACTIVE', 'startsOn' => Binding::date($b['startsOn']), 'reviewsOn' => Binding::date($b['reviewsOn']),
            'parentVisible' => Binding::optionalBool($b['parentVisible'] ?? null) ?? false, 'goals' => $goals,
        ];
    }

    private static function text(Request $request): string
    {
        $b = self::body($request);
        if (! array_key_exists('body', $b)) {
            throw new MalformedBodyProblem;
        }

        return Binding::string($b['body']);
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        return Binding::object($request->json()->all());
    }

    private static function query(Request $request, string $name): ?string
    {
        $v = $request->query($name);

        return is_string($v) ? $v : null;
    }

    private static function queryInt(Request $request, string $name): ?int
    {
        $v = self::query($request, $name);
        if ($v === null) {
            return null;
        }
        if (preg_match('/^-?\d+$/', $v) !== 1) {
            throw new MalformedBodyProblem;
        }

        return (int) $v;
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
