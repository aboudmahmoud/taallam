<?php

declare(strict_types=1);

namespace App\Modules\Academic\Http\Controllers;

use App\Modules\Academic\AcademicStructure;
use App\Modules\Academic\Api\EnrollmentCounter;
use App\Modules\Academic\Models\CalendarEvent;
use App\Modules\Academic\Models\ClassSection;
use App\Modules\Academic\Models\GradeSubject;
use App\Modules\Academic\Models\Room;
use App\Modules\Academic\Models\StructureNode;
use App\Modules\Academic\Models\StructureNodeType;
use App\Modules\Academic\Models\Subject;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Structure, classes, rooms, subjects and the calendar (Kotlin `AcademicController`). */
final readonly class StructureController
{
    public function __construct(private AcademicStructure $structure) {}

    // ---- structure ----

    /** @return list<array<string, mixed>> */
    public function nodeTypes(): array
    {
        return array_map(self::nodeType(...), $this->structure->listNodeTypes());
    }

    /** @return list<array<string, mixed>> */
    public function replaceNodeTypes(Request $request): array
    {
        $input = array_map(static function (mixed $t): array {
            $t = Binding::object($t);
            Binding::optionalUuid($t['id'] ?? null);

            return ['key' => Binding::string($t['key'] ?? null), 'label' => Binding::store(Binding::text($t['label'] ?? null)), 'depth' => Binding::int($t['depth'] ?? null)];
        }, Binding::list($request->json()->all()));

        return array_map(self::nodeType(...), $this->structure->replaceNodeTypes($input));
    }

    /**
     * The structure as a forest (roots with nested children), ordered by sortOrder.
     *
     * @return list<array<string, mixed>>
     */
    public function tree(Request $request): array
    {
        $all = $this->structure->listNodes(Binding::optionalUuid($request->query('branchId')));
        $ids = array_fill_keys(array_map(static fn (StructureNode $n): string => $n->id, $all), true);
        $byParent = [];
        foreach ($all as $n) {
            $parent = $n->parent_id !== null && isset($ids[$n->parent_id]) ? $n->parent_id : '';
            $byParent[$parent][] = $n;
        }
        $build = function (StructureNode $n) use (&$build, $byParent): array {
            return self::node($n, array_map($build, self::sorted($byParent[$n->id] ?? [])));
        };

        return array_map($build, self::sorted($byParent[''] ?? []));
    }

    public function createNode(Request $request): JsonResponse
    {
        return response()->json(self::node($this->structure->createNode(self::nodeInput($request)), []), 201);
    }

    /** @return array<string, mixed> */
    public function updateNode(Request $request, string $id): array
    {
        return self::node($this->structure->updateNode(strtolower($id), self::nodeInput($request), Versioning::expected($request)), []);
    }

    public function deleteNode(string $id): Response
    {
        $this->structure->deleteNode(strtolower($id));

        return response()->noContent();
    }

    /** @return list<array<string, mixed>> */
    public function gradeSubjects(string $id): array
    {
        return array_map(self::gradeSubject(...), $this->structure->gradeSubjectsOf(strtolower($id)));
    }

    /** @return list<array<string, mixed>> */
    public function setGradeSubjects(Request $request, string $id): array
    {
        $input = array_map(static function (mixed $g): array {
            $g = Binding::object($g);

            return [
                'subjectId' => Binding::uuid($g['subjectId'] ?? null), 'weeklyPeriods' => Binding::optionalInt($g['weeklyPeriods'] ?? null),
                'graded' => Binding::optionalBool($g['graded'] ?? null) ?? true,
            ];
        }, Binding::list($request->json()->all()));

        return array_map(self::gradeSubject(...), $this->structure->setGradeSubjects(strtolower($id), $input));
    }

    // ---- classes, rooms ----

    /** @return list<array<string, mixed>> */
    public function classes(Request $request): array
    {
        return $this->classViews($this->structure->listClasses(
            Binding::optionalUuid($request->query('academicYearId')), Binding::optionalUuid($request->query('gradeNodeId')), Binding::optionalUuid($request->query('branchId')),
        ));
    }

    /** @return array<string, mixed> */
    public function getClass(string $id): array
    {
        return $this->classViews([$this->structure->getClass(strtolower($id))])[0];
    }

    public function createClass(Request $request): JsonResponse
    {
        return response()->json($this->classViews([$this->structure->createClass(self::classInput($request))])[0], 201);
    }

    /** @return array<string, mixed> */
    public function updateClass(Request $request, string $id): array
    {
        return $this->classViews([$this->structure->updateClass(strtolower($id), self::classInput($request), Versioning::expected($request))])[0];
    }

    /** @return list<array<string, mixed>> */
    public function rooms(Request $request): array
    {
        return array_map(self::room(...), $this->structure->listRooms(Binding::optionalUuid($request->query('branchId'))));
    }

    public function createRoom(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        $room = $this->structure->createRoom(
            Binding::uuid($b['branchId'] ?? null), Binding::string($b['code'] ?? null), Binding::store(Binding::text($b['name'] ?? null)),
            Binding::enum($b['kind'] ?? null, AcademicStructure::ROOM_KINDS), Binding::optionalInt($b['capacity'] ?? null),
        );

        return response()->json(self::room($room), 201);
    }

    // ---- subjects, calendar ----

    /** @return list<array<string, mixed>> */
    public function subjects(): array
    {
        return array_map(self::subject(...), $this->structure->listSubjects());
    }

    public function createSubject(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        $credit = $b['creditHours'] ?? null;
        if ($credit !== null && ! is_int($credit) && ! is_float($credit) && ! (is_string($credit) && is_numeric($credit))) {
            throw new MalformedBodyProblem;
        }
        $subject = $this->structure->createSubject([
            'code' => Binding::string($b['code'] ?? null), 'name' => Binding::store(Binding::text($b['name'] ?? null)),
            'category' => Binding::enum($b['category'] ?? null, AcademicStructure::SUBJECT_CATEGORIES),
            'creditHours' => $credit === null ? null : (string) $credit,
            'color' => Binding::optionalString($b['color'] ?? null), 'language' => Binding::optionalString($b['language'] ?? null),
        ]);

        return response()->json(self::subject($subject), 201);
    }

    /** @return list<array<string, mixed>> */
    public function events(Request $request): array
    {
        return array_map(self::event(...), $this->structure->listEvents(
            Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')),
        ));
    }

    public function createEvent(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        $branchIds = ($b['branchIds'] ?? null) === null ? null : array_map(Binding::uuid(...), Binding::list($b['branchIds']));
        $audience = ($b['audience'] ?? null) === null ? null : array_map(Binding::string(...), Binding::list($b['audience']));
        $event = $this->structure->createEvent([
            'academicYearId' => Binding::optionalUuid($b['academicYearId'] ?? null), 'kind' => Binding::enum($b['kind'] ?? null, AcademicStructure::EVENT_KINDS),
            'title' => Binding::store(Binding::text($b['title'] ?? null)), 'startsOn' => Binding::date($b['startsOn'] ?? null), 'endsOn' => Binding::date($b['endsOn'] ?? null),
            'branchIds' => $branchIds, 'audience' => $audience,
        ]);

        return response()->json(self::event($event), 201);
    }

    // ---- mapping ----

    /**
     * @param  list<ClassSection>  $list
     * @return list<array<string, mixed>> contract `ClassSection`
     */
    private function classViews(array $list): array
    {
        $counter = app()->bound(EnrollmentCounter::class) ? resolve(EnrollmentCounter::class) : null;
        $counts = $counter instanceof EnrollmentCounter ? $counter->enrolledCounts(array_map(static fn (ClassSection $c): string => $c->id, $list)) : [];

        return array_map(static fn (ClassSection $c): array => [
            'id' => $c->id, 'gradeNodeId' => $c->grade_node_id, 'academicYearId' => $c->academic_year_id, 'code' => $c->code, 'name' => Binding::show($c->name),
            'capacity' => $c->capacity, 'homeroomTeacherId' => $c->homeroom_teacher_id, 'roomId' => $c->room_id, 'enrolledCount' => $counts[$c->id] ?? 0,
            'version' => $c->currentVersion(),
        ], $list);
    }

    /**
     * @param  list<StructureNode>  $nodes
     * @return list<StructureNode>
     */
    private static function sorted(array $nodes): array
    {
        usort($nodes, static fn (StructureNode $a, StructureNode $b): int => [$a->sort_order, $a->code] <=> [$b->sort_order, $b->code]);

        return $nodes;
    }

    /** @return array{branchId: string, parentId: string|null, typeId: string, code: string, name: array<string, string>, sortOrder: int|null} */
    private static function nodeInput(Request $request): array
    {
        $b = Binding::object($request->json()->all());

        return [
            'branchId' => Binding::uuid($b['branchId'] ?? null), 'parentId' => Binding::optionalUuid($b['parentId'] ?? null), 'typeId' => Binding::uuid($b['typeId'] ?? null),
            'code' => Binding::string($b['code'] ?? null), 'name' => Binding::store(Binding::text($b['name'] ?? null)), 'sortOrder' => Binding::optionalInt($b['sortOrder'] ?? null),
        ];
    }

    /** @return array{gradeNodeId: string, academicYearId: string, code: string, name: array<string, string>, capacity: int|null, homeroomTeacherId: string|null, roomId: string|null} */
    private static function classInput(Request $request): array
    {
        $b = Binding::object($request->json()->all());

        return [
            'gradeNodeId' => Binding::uuid($b['gradeNodeId'] ?? null), 'academicYearId' => Binding::uuid($b['academicYearId'] ?? null),
            'code' => Binding::string($b['code'] ?? null), 'name' => Binding::store(Binding::text($b['name'] ?? null)), 'capacity' => Binding::optionalInt($b['capacity'] ?? null),
            'homeroomTeacherId' => Binding::optionalUuid($b['homeroomTeacherId'] ?? null), 'roomId' => Binding::optionalUuid($b['roomId'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private static function nodeType(StructureNodeType $t): array
    {
        return ['id' => $t->id, 'key' => $t->type_key, 'label' => Binding::show($t->label), 'depth' => $t->depth];
    }

    /**
     * @param  list<array<string, mixed>>  $children
     * @return array<string, mixed>
     */
    private static function node(StructureNode $n, array $children): array
    {
        return [
            'id' => $n->id, 'branchId' => $n->branch_id, 'parentId' => $n->parent_id, 'typeId' => $n->type_id, 'code' => $n->code,
            'name' => Binding::show($n->name), 'sortOrder' => $n->sort_order, 'children' => $children, 'version' => $n->currentVersion(),
        ];
    }

    /** @return array<string, mixed> */
    private static function gradeSubject(GradeSubject $g): array
    {
        return ['subjectId' => $g->subject_id, 'weeklyPeriods' => $g->weekly_periods, 'graded' => $g->graded];
    }

    /** @return array<string, mixed> */
    private static function room(Room $r): array
    {
        return ['id' => $r->id, 'branchId' => $r->branch_id, 'code' => $r->code, 'name' => Binding::show($r->name), 'kind' => $r->kind, 'capacity' => $r->capacity];
    }

    /** @return array<string, mixed> */
    private static function subject(Subject $s): array
    {
        return [
            'id' => $s->id, 'code' => $s->code, 'name' => Binding::show($s->name), 'category' => $s->category,
            'creditHours' => $s->credit_hours === null ? null : self::decimal($s->credit_hours), 'color' => $s->color, 'language' => $s->language,
        ];
    }

    /** @return array<string, mixed> */
    private static function event(CalendarEvent $e): array
    {
        return [
            'id' => $e->id, 'academicYearId' => $e->academic_year_id, 'kind' => $e->kind, 'title' => Binding::show($e->title),
            'startsOn' => $e->starts_on->toDateString(), 'endsOn' => $e->ends_on->toDateString(), 'branchIds' => $e->branch_ids, 'audience' => $e->audience,
        ];
    }

    /** BigDecimal as Jackson writes it: a JSON number with the stored scale. */
    private static function decimal(string $value): float|int
    {
        return str_contains($value, '.') ? (float) $value : (int) $value;
    }
}
