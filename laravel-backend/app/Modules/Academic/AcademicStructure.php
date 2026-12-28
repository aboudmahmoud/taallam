<?php

declare(strict_types=1);

namespace App\Modules\Academic;

use App\Modules\Academic\Models\CalendarEvent;
use App\Modules\Academic\Models\ClassSection;
use App\Modules\Academic\Models\GradeSubject;
use App\Modules\Academic\Models\Room;
use App\Modules\Academic\Models\StructureNode;
use App\Modules\Academic\Models\StructureNodeType;
use App\Modules\Academic\Models\Subject;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;

/**
 * Structure tree, grade subjects, classes, rooms, subjects and the calendar (R1.4–R1.6; the
 * structure part of Kotlin `AcademicService`).
 */
final readonly class AcademicStructure
{
    public const array ROOM_KINDS = ['CLASSROOM', 'LAB', 'HALL', 'ONLINE', 'OTHER'];

    public const array SUBJECT_CATEGORIES = ['CORE', 'ELECTIVE', 'ACTIVITY'];

    public const array EVENT_KINDS = ['HOLIDAY', 'EVENT', 'EXAM_PERIOD', 'MEETING'];

    public function __construct(
        private AcademicYears $years,
        private ScopeResolver $scope,
        private AuditTrail $audit,
    ) {}

    // ---- structure (R1.4) ----

    /** @return list<StructureNodeType> by depth */
    public function listNodeTypes(): array
    {
        return array_values(StructureNodeType::query()->orderBy('depth')->get()->all());
    }

    /**
     * @param  list<array{key: string, label: array<string, string>, depth: int}>  $input
     * @return list<StructureNodeType>
     */
    public function replaceNodeTypes(array $input): array
    {
        return TenantDB::transaction(function () use ($input): array {
            $keys = array_map(static fn (array $t): string => strtoupper(trim($t['key'])), $input);
            if (count(array_unique($keys)) !== count($keys)) {
                throw new DomainProblem('duplicate-key', 'Node type keys must be unique');
            }
            foreach ($keys as $key) {
                if (preg_match('/^[A-Z][A-Z0-9_]{0,31}$/', $key) !== 1) {
                    throw new DomainProblem('invalid-key', "Invalid node type key {$key}");
                }
            }
            foreach ($input as $t) {
                if ($t['depth'] < 0 || $t['depth'] > 8) {
                    throw new DomainProblem('invalid-depth', 'Depth must be 0..8');
                }
            }
            $existing = [];
            foreach ($this->listNodeTypes() as $type) {
                $existing[$type->type_key] = $type;
            }
            $result = [];
            foreach ($input as $i => $t) {
                $type = $existing[$keys[$i]] ?? new StructureNodeType(['type_key' => $keys[$i]]);
                $type->fill(['label' => $t['label'], 'depth' => $t['depth']]);
                $result[] = $type;
            }
            foreach ($existing as $key => $type) {
                if (in_array($key, $keys, true)) {
                    continue;
                }
                if (StructureNode::query()->where('type_id', $type->id)->exists()) {
                    throw new ConflictProblem('type-in-use', "Node type {$key} is used by structure nodes");
                }
                $type->delete();
            }
            $this->audit->record('academic.node-types.replace', 'StructureNodeType', null, after: ['keys' => $keys]);
            foreach ($result as $type) {
                $type->save();
            }
            usort($result, static fn (StructureNodeType $a, StructureNodeType $b): int => $a->depth <=> $b->depth);

            return $result;
        });
    }

    /** @return list<StructureNode> by sort order, within the caller's branch scope */
    public function listNodes(?string $branchId): array
    {
        $query = StructureNode::query()->orderBy('sort_order');
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        return $this->visible(array_values($query->get()->all()), static fn (StructureNode $n): string => $n->branch_id);
    }

    /** @param array{branchId: string, parentId: string|null, typeId: string, code: string, name: array<string, string>, sortOrder: int|null} $input */
    public function createNode(array $input): StructureNode
    {
        return TenantDB::transaction(function () use ($input): StructureNode {
            $this->validateNode($input, null);
            $sort = $input['sortOrder'];
            if ($sort === null) {
                $max = null;
                foreach ($this->listNodes($input['branchId']) as $n) {
                    if ($n->parent_id === $input['parentId']) {
                        $max = max($max ?? $n->sort_order, $n->sort_order);
                    }
                }
                $sort = $max === null ? 0 : $max + 1;
            }
            $node = StructureNode::query()->create([
                'branch_id' => $input['branchId'], 'parent_id' => $input['parentId'], 'type_id' => $input['typeId'],
                'code' => trim($input['code']), 'name' => $input['name'], 'sort_order' => $sort,
            ]);
            $this->audit->record('academic.node.create', 'StructureNode', $node->id, after: ['code' => $node->code]);

            return $node;
        });
    }

    /** @param array{branchId: string, parentId: string|null, typeId: string, code: string, name: array<string, string>, sortOrder: int|null} $input */
    public function updateNode(string $id, array $input, ?int $expectedVersion): StructureNode
    {
        return TenantDB::transaction(function () use ($id, $input, $expectedVersion): StructureNode {
            $node = $this->node($id);
            Versioning::checkModel($node, $expectedVersion);
            if ($input['branchId'] !== $node->branch_id) {
                throw new DomainProblem('branch-immutable', 'A structure node cannot move between branches');
            }
            $this->validateNode($input, $node);
            $node->fill(['parent_id' => $input['parentId'], 'type_id' => $input['typeId'], 'code' => trim($input['code']), 'name' => $input['name']]);
            if ($input['sortOrder'] !== null) {
                $node->sort_order = $input['sortOrder'];
            }
            $node->save();

            return $node;
        });
    }

    public function deleteNode(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $node = $this->node($id);
            if (StructureNode::query()->where('parent_id', $id)->exists()) {
                throw new ConflictProblem('node-has-children', 'Delete or move the child nodes first');
            }
            if (ClassSection::query()->where('grade_node_id', $id)->exists()) {
                throw new ConflictProblem('node-has-classes', 'The node has classes');
            }
            $node->delete();
            $this->audit->record('academic.node.delete', 'StructureNode', $id);
        });
    }

    /** @param array{branchId: string, parentId: string|null, typeId: string, code: string, name: array<string, string>, sortOrder: int|null} $input */
    private function validateNode(array $input, ?StructureNode $self): void
    {
        $this->years->requireBranch($input['branchId']);
        $code = trim($input['code']);
        if (trim($input['code']) === '' || mb_strlen($input['code']) > 32) {
            throw new DomainProblem('invalid-code', 'code must be 1-32 characters');
        }
        $type = StructureNodeType::query()->find($input['typeId']) ?? throw new NotFoundProblem('StructureNodeType', $input['typeId']);
        if ($input['parentId'] !== null) {
            $parent = $this->node($input['parentId']);
            if ($parent->branch_id !== $input['branchId']) {
                throw new DomainProblem('parent-branch', 'The parent belongs to another branch');
            }
            $parentType = StructureNodeType::query()->withTrashed()->findOrFail($parent->type_id);
            if ($type->depth <= $parentType->depth) {
                throw new DomainProblem('invalid-depth', "A {$type->type_key} node cannot be placed under a {$parentType->type_key} node");
            }
            // No cycles: the new parent must not be the node itself or one of its descendants.
            if ($self !== null) {
                $cursor = $parent;
                while ($cursor !== null) {
                    if ($cursor->id === $self->id) {
                        throw new DomainProblem('cycle', 'A node cannot be moved under itself');
                    }
                    $cursor = $cursor->parent_id === null ? null : StructureNode::query()->withTrashed()->find($cursor->parent_id);
                }
            }
        }
        $same = StructureNode::query()->where('branch_id', $input['branchId'])->where('code', $code)->first();
        if ($same !== null && $same->id !== $self?->id) {
            throw new ConflictProblem('duplicate-code', "Code {$input['code']} is already used in this branch");
        }
    }

    /**
     * @param  list<array{subjectId: string, weeklyPeriods: int|null, graded: bool}>  $input
     * @return list<GradeSubject>
     */
    public function setGradeSubjects(string $gradeNodeId, array $input): array
    {
        return TenantDB::transaction(function () use ($gradeNodeId, $input): array {
            $this->node($gradeNodeId);
            $ids = array_column($input, 'subjectId');
            if (count(array_unique($ids)) !== count($ids)) {
                throw new DomainProblem('duplicate-subject', 'Each subject may appear once');
            }
            foreach ($input as $i) {
                $this->subject($i['subjectId']);
                if ($i['weeklyPeriods'] !== null && ($i['weeklyPeriods'] < 0 || $i['weeklyPeriods'] > 60)) {
                    throw new DomainProblem('invalid-periods', 'weeklyPeriods must be 0..60');
                }
            }
            $existing = [];
            foreach (GradeSubject::query()->where('grade_node_id', $gradeNodeId)->get() as $gs) {
                $existing[$gs->subject_id] = $gs;
            }
            foreach ($existing as $subjectId => $gs) {
                if (! in_array($subjectId, $ids, true)) {
                    $gs->forceDelete();
                }
            }
            $result = [];
            foreach ($input as $i) {
                $gs = $existing[$i['subjectId']] ?? new GradeSubject(['grade_node_id' => $gradeNodeId, 'subject_id' => $i['subjectId']]);
                $gs->fill(['weekly_periods' => $i['weeklyPeriods'], 'graded' => $i['graded']]);
                $result[] = $gs;
            }
            $this->audit->record('academic.grade-subjects.set', 'StructureNode', $gradeNodeId, after: ['subjects' => count($input)]);
            foreach ($result as $gs) {
                $gs->save();
            }

            return $result;
        });
    }

    /** @return list<GradeSubject> */
    public function gradeSubjectsOf(string $gradeNodeId): array
    {
        return array_values(GradeSubject::query()->where('grade_node_id', $gradeNodeId)->get()->all());
    }

    // ---- classes and rooms (R1.4, R1.5) ----

    /** @return list<ClassSection> by code */
    public function listClasses(?string $yearId, ?string $gradeNodeId, ?string $branchId): array
    {
        $query = ClassSection::query()->orderBy('code');
        if ($yearId !== null) {
            $query->where('academic_year_id', $yearId);
        }
        $base = array_values($query->get()->all());
        $branchOf = $this->branchOfNodes(array_map(static fn (ClassSection $c): string => $c->grade_node_id, $base));
        $visible = $this->scope->branches();

        return array_values(array_filter($base, static function (ClassSection $c) use ($gradeNodeId, $branchId, $visible, $branchOf): bool {
            $b = $branchOf[$c->grade_node_id] ?? null;

            return ($gradeNodeId === null || $c->grade_node_id === $gradeNodeId)
                && ($branchId === null || $b === $branchId)
                && ($visible === null || in_array($b, $visible, true));
        }));
    }

    public function getClass(string $id): ClassSection
    {
        $class = $this->classSection($id);
        $this->scope->requireBranch($this->node($class->grade_node_id)->branch_id);

        return $class;
    }

    /** @param array{gradeNodeId: string, academicYearId: string, code: string, name: array<string, string>, capacity: int|null, homeroomTeacherId: string|null, roomId: string|null} $input */
    public function createClass(array $input): ClassSection
    {
        return TenantDB::transaction(function () use ($input): ClassSection {
            $this->validateClass($input, null);
            $class = ClassSection::query()->create([
                'grade_node_id' => $input['gradeNodeId'], 'academic_year_id' => $input['academicYearId'], 'code' => trim($input['code']),
                'name' => $input['name'], 'capacity' => $input['capacity'], 'homeroom_teacher_id' => $input['homeroomTeacherId'], 'room_id' => $input['roomId'],
            ]);
            $this->audit->record('academic.class.create', 'ClassSection', $class->id, after: ['code' => $class->code]);

            return $class;
        });
    }

    /** @param array{gradeNodeId: string, academicYearId: string, code: string, name: array<string, string>, capacity: int|null, homeroomTeacherId: string|null, roomId: string|null} $input */
    public function updateClass(string $id, array $input, ?int $expectedVersion): ClassSection
    {
        return TenantDB::transaction(function () use ($id, $input, $expectedVersion): ClassSection {
            $class = $this->classSection($id);
            Versioning::checkModel($class, $expectedVersion);
            if ($input['academicYearId'] !== $class->academic_year_id) {
                throw new DomainProblem('year-immutable', 'A class cannot move between academic years');
            }
            $this->validateClass($input, $class);
            $class->fill([
                'grade_node_id' => $input['gradeNodeId'], 'code' => trim($input['code']), 'name' => $input['name'], 'capacity' => $input['capacity'],
                'homeroom_teacher_id' => $input['homeroomTeacherId'], 'room_id' => $input['roomId'],
            ])->save();

            return $class;
        });
    }

    /** @param array{gradeNodeId: string, academicYearId: string, code: string, name: array<string, string>, capacity: int|null, homeroomTeacherId: string|null, roomId: string|null} $input */
    private function validateClass(array $input, ?ClassSection $self): void
    {
        $grade = $this->node($input['gradeNodeId']);
        $year = $this->years->year($input['academicYearId']);
        if ($grade->branch_id !== $year->branch_id) {
            throw new DomainProblem('branch-mismatch', 'The grade and the academic year belong to different branches');
        }
        $this->years->requireBranch($grade->branch_id);
        if ($year->status === AcademicYears::CLOSED) {
            throw new ConflictProblem('year-closed', 'Classes of a closed year cannot change');
        }
        if (trim($input['code']) === '' || mb_strlen($input['code']) > 32) {
            throw new DomainProblem('invalid-code', 'code must be 1-32 characters');
        }
        if ($input['capacity'] !== null && $input['capacity'] < 1) {
            throw new DomainProblem('invalid-capacity', 'capacity must be at least 1');
        }
        if ($input['roomId'] !== null) {
            $room = Room::query()->find($input['roomId']);
            if ($room === null || $room->branch_id !== $grade->branch_id) {
                throw new NotFoundProblem('Room', $input['roomId']);
            }
        }
        $same = ClassSection::query()->where('academic_year_id', $input['academicYearId'])->where('code', trim($input['code']))->first();
        if ($same !== null && $same->id !== $self?->id) {
            throw new ConflictProblem('duplicate-code', "Class code {$input['code']} is already used this year");
        }
    }

    /** @return list<Room> by code */
    public function listRooms(?string $branchId): array
    {
        $query = Room::query()->orderBy('code');
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        return $this->visible(array_values($query->get()->all()), static fn (Room $r): string => $r->branch_id);
    }

    /** @param array<string, string> $name */
    public function createRoom(string $branchId, string $code, array $name, string $kind, ?int $capacity): Room
    {
        return TenantDB::transaction(function () use ($branchId, $code, $name, $kind, $capacity): Room {
            $this->years->requireBranch($branchId);
            if (trim($code) === '') {
                throw new DomainProblem('invalid-code', 'code is required');
            }
            if ($capacity !== null && $capacity < 1) {
                throw new DomainProblem('invalid-capacity', 'capacity must be at least 1');
            }
            if (Room::query()->where('branch_id', $branchId)->where('code', trim($code))->exists()) {
                throw new ConflictProblem('duplicate-code', "Room code {$code} is already used in this branch");
            }

            return Room::query()->create(['branch_id' => $branchId, 'code' => trim($code), 'name' => $name, 'kind' => $kind, 'capacity' => $capacity]);
        });
    }

    // ---- subjects (R1.6) ----

    /** @return list<Subject> by code */
    public function listSubjects(): array
    {
        return array_values(Subject::query()->orderBy('code')->get()->all());
    }

    /** @param array{code: string, name: array<string, string>, category: string, creditHours: string|null, color: string|null, language: string|null} $input */
    public function createSubject(array $input): Subject
    {
        return TenantDB::transaction(function () use ($input): Subject {
            $code = strtoupper(trim($input['code']));
            if (preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/', $code) !== 1) {
                throw new DomainProblem('invalid-code', 'Subject code must be 1-32 letters, digits, - or _');
            }
            if (Subject::query()->where('code', $code)->exists()) {
                throw new ConflictProblem('duplicate-code', "Subject code {$code} already exists");
            }
            if ($input['color'] !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $input['color']) !== 1) {
                throw new DomainProblem('invalid-color', 'color must be #RRGGBB');
            }
            if ($input['language'] !== null && ! in_array($input['language'], ['ar', 'en', 'fr', 'de'], true)) {
                throw new DomainProblem('invalid-language', "Unsupported language {$input['language']}");
            }
            if ($input['creditHours'] !== null && str_starts_with($input['creditHours'], '-') && (float) $input['creditHours'] !== 0.0) {
                throw new DomainProblem('invalid-credit', 'creditHours must not be negative');
            }
            $subject = Subject::query()->create([
                'code' => $code, 'name' => $input['name'], 'category' => $input['category'], 'credit_hours' => $input['creditHours'],
                'color' => $input['color'], 'language' => $input['language'],
            ]);
            $this->audit->record('academic.subject.create', 'Subject', $subject->id, after: ['code' => $code]);

            return $subject;
        });
    }

    // ---- calendar ----

    /** @return list<CalendarEvent> overlapping the range, by start */
    public function listEvents(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $f = $from ?? CarbonImmutable::now('UTC')->startOfDay()->subMonthNoOverflow();
        $t = $to ?? $f->addMonthsNoOverflow(12);
        if ($t->isBefore($f)) {
            throw new DomainProblem('invalid-range', 'to must not be before from');
        }
        $visible = $this->scope->branches();

        return array_values(array_filter(
            $this->overlapping($f, $t),
            static fn (CalendarEvent $e): bool => $visible === null || $e->branch_ids === null || $e->branch_ids === [] || array_intersect($e->branch_ids, $visible) !== [],
        ));
    }

    /** @return list<CalendarEvent> */
    public function overlapping(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(CalendarEvent::query()->where('ends_on', '>=', $from->toDateString())->where('starts_on', '<=', $to->toDateString())
            ->oldest('starts_on')->get()->all());
    }

    /**
     * @param  array{academicYearId: string|null, kind: string, title: array<string, string>, startsOn: CarbonImmutable, endsOn: CarbonImmutable, branchIds: list<string>|null, audience: list<string>|null}  $input
     */
    public function createEvent(array $input): CalendarEvent
    {
        return TenantDB::transaction(function () use ($input): CalendarEvent {
            if ($input['endsOn']->isBefore($input['startsOn'])) {
                throw new DomainProblem('invalid-dates', 'endsOn must not be before startsOn');
            }
            if ($input['academicYearId'] !== null) {
                $this->years->year($input['academicYearId']);
            }
            foreach ($input['branchIds'] ?? [] as $branchId) {
                $this->years->requireBranch($branchId);
            }
            foreach ($input['audience'] ?? [] as $a) {
                if (! in_array($a, ['STAFF', 'STUDENTS', 'PARENTS'], true)) {
                    throw new DomainProblem('invalid-audience', "Unknown audience {$a}");
                }
            }

            return CalendarEvent::query()->create([
                'academic_year_id' => $input['academicYearId'], 'kind' => $input['kind'], 'title' => $input['title'],
                'starts_on' => $input['startsOn'], 'ends_on' => $input['endsOn'], 'branch_ids' => $input['branchIds'], 'audience' => $input['audience'],
            ]);
        });
    }

    // ---- helpers ----

    public function node(string $id): StructureNode
    {
        return StructureNode::query()->find($id) ?? throw new NotFoundProblem('StructureNode', $id);
    }

    public function classSection(string $id): ClassSection
    {
        return ClassSection::query()->find($id) ?? throw new NotFoundProblem('ClassSection', $id);
    }

    public function subject(string $id): Subject
    {
        return Subject::query()->find($id) ?? throw new NotFoundProblem('Subject', $id);
    }

    /**
     * @param  list<string>  $nodeIds
     * @return array<string, string> node id => branch id (deleted nodes included)
     */
    public function branchOfNodes(array $nodeIds): array
    {
        if ($nodeIds === []) {
            return [];
        }

        /** @var array<string, string> */
        return StructureNode::query()->withTrashed()->whereIn('id', array_values(array_unique($nodeIds)))->pluck('branch_id', 'id')->all();
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @param  callable(T): string  $branchOf
     * @return list<T>
     */
    private function visible(array $items, callable $branchOf): array
    {
        $visible = $this->scope->branches();

        return $visible === null ? $items : array_values(array_filter($items, static fn (mixed $i): bool => in_array($branchOf($i), $visible, true)));
    }
}
