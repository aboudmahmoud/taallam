<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Models\PeriodSlot;
use App\Modules\Scheduling\Models\PeriodTemplate;
use App\Modules\Scheduling\Models\Timetable;
use App\Modules\Scheduling\Models\TimetableEntry;
use App\Modules\Scheduling\Timetables\Lessons;
use App\Modules\Scheduling\Timetables\TimetableService;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Period templates, timetables, entries, conflict checks and publishing (Kotlin `SchedulingController`).
 *
 * @phpstan-import-type EntryInput from TimetableService
 * @phpstan-import-type Conflict from TimetableService
 */
final readonly class TimetablesController
{
    public function __construct(private TimetableService $service) {}

    /** @return list<array<string, mixed>> */
    public function templates(Request $request): array
    {
        return array_map($this->template(...), $this->service->listTemplates(Binding::optionalUuid($request->query('branchId'))));
    }

    public function createTemplate(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        $slots = array_map(static function (mixed $raw): array {
            $s = Binding::object($raw);
            Binding::optionalUuid($s['id'] ?? null);

            return [
                'dayOfWeek' => Binding::int($s['dayOfWeek'] ?? null), 'periodNo' => Binding::int($s['periodNo'] ?? null),
                'startsAt' => Binding::string($s['startsAt'] ?? null), 'endsAt' => Binding::string($s['endsAt'] ?? null),
                'isBreak' => Binding::optionalBool($s['isBreak'] ?? null) ?? false,
            ];
        }, Binding::list($b['slots'] ?? null));

        return response()->json($this->template($this->service->createTemplate(Binding::uuid($b['branchId'] ?? null), Binding::store(Binding::text($b['name'] ?? null)), $slots)), 201);
    }

    /** @return list<array<string, mixed>> */
    public function timetables(Request $request): array
    {
        return array_map(self::timetable(...), $this->service->listTimetables(Binding::optionalUuid($request->query('branchId')), Binding::optionalUuid($request->query('academicYearId'))));
    }

    public function createTimetable(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        if (($b['status'] ?? null) !== null) {
            Binding::enum($b['status'], TimetableService::STATUSES);
        }

        return response()->json(self::timetable($this->service->createTimetable(
            Binding::uuid($b['branchId'] ?? null), Binding::uuid($b['academicYearId'] ?? null), Binding::optionalUuid($b['termId'] ?? null),
            Binding::uuid($b['periodTemplateId'] ?? null), Binding::date($b['effectiveFrom'] ?? null),
        )), 201);
    }

    /** @return list<array<string, mixed>> */
    public function entries(string $id): array
    {
        return array_map(self::entry(...), $this->service->listEntries(Binding::uuid($id)));
    }

    public function addEntry(Request $request, string $id): JsonResponse
    {
        return response()->json(self::entry($this->service->addEntry(Binding::uuid($id), self::entryInput($request->json()->all()))), 201);
    }

    public function removeEntry(string $id, string $entryId): Response
    {
        $this->service->removeEntry(Binding::uuid($id), Binding::uuid($entryId));

        return response()->noContent();
    }

    /** @return list<Conflict> */
    public function conflicts(Request $request, string $id): array
    {
        return $this->service->checkConflicts(Binding::uuid($id), array_map(self::entryInput(...), Binding::list($request->json()->all())));
    }

    /** @return array<string, mixed> */
    public function publish(string $id): array
    {
        return self::timetable($this->service->publish(Binding::uuid($id)));
    }

    /** @return EntryInput */
    private static function entryInput(mixed $raw): array
    {
        $b = Binding::object($raw);

        return [
            'id' => Binding::optionalUuid($b['id'] ?? null), 'periodSlotId' => Binding::uuid($b['periodSlotId'] ?? null),
            'classSectionId' => Binding::optionalUuid($b['classSectionId'] ?? null), 'electiveGroupId' => Binding::optionalUuid($b['electiveGroupId'] ?? null),
            'subjectId' => Binding::uuid($b['subjectId'] ?? null), 'teacherId' => Binding::uuid($b['teacherId'] ?? null), 'roomId' => Binding::optionalUuid($b['roomId'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function template(PeriodTemplate $t): array
    {
        return [
            'id' => $t->id, 'branchId' => $t->branch_id, 'name' => Binding::show($t->name),
            'slots' => array_map(static fn (PeriodSlot $s): array => [
                'id' => $s->id, 'dayOfWeek' => $s->day_of_week, 'periodNo' => $s->period_no, 'startsAt' => Lessons::hhmm($s->starts_at),
                'endsAt' => Lessons::hhmm($s->ends_at), 'isBreak' => $s->is_break,
            ], $this->service->slotsOfTemplate($t->id)),
        ];
    }

    /** @return array<string, mixed> */
    private static function timetable(Timetable $t): array
    {
        return [
            'id' => $t->id, 'branchId' => $t->branch_id, 'academicYearId' => $t->academic_year_id, 'termId' => $t->term_id,
            'periodTemplateId' => $t->period_template_id, 'status' => $t->status, 'effectiveFrom' => $t->effective_from->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private static function entry(TimetableEntry $e): array
    {
        return [
            'id' => $e->id, 'periodSlotId' => $e->period_slot_id, 'classSectionId' => $e->class_section_id, 'electiveGroupId' => $e->elective_group_id,
            'subjectId' => $e->subject_id, 'teacherId' => $e->teacher_id, 'roomId' => $e->room_id,
        ];
    }
}
