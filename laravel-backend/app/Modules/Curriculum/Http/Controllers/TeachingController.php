<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Http\Controllers;

use App\Modules\Curriculum\Models\LessonDelivery;
use App\Modules\Curriculum\Models\PlanItem;
use App\Modules\Curriculum\Models\Syllabus;
use App\Modules\Curriculum\Models\TeachingPlan;
use App\Modules\Curriculum\Teaching\PlanService;
use App\Modules\Curriculum\Teaching\SyllabusService;
use App\Platform\Http\Binding;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Syllabi, teaching plans, deliveries and coverage (Kotlin `TeachingController`).
 *
 * @phpstan-import-type SyllabusInput from SyllabusService
 * @phpstan-import-type UnitInput from SyllabusService
 * @phpstan-import-type ItemInput from PlanService
 */
final readonly class TeachingController
{
    public function __construct(private SyllabusService $syllabi, private PlanService $plans) {}

    /** @return list<array<string, mixed>> */
    public function syllabi(Request $request): array
    {
        return array_map(fn (Syllabus $s): array => $this->syllabus($s, false), $this->syllabi->list(
            Binding::optionalUuid($request->query('subjectId')), Binding::optionalUuid($request->query('gradeNodeId')), Binding::optionalUuid($request->query('academicYearId')),
        ));
    }

    public function createSyllabus(Request $request): JsonResponse
    {
        return response()->json($this->syllabus($this->syllabi->create(self::syllabusInput($request)), true), 201);
    }

    /** @return array<string, mixed> */
    public function showSyllabus(string $id): array
    {
        return $this->syllabus($this->syllabi->load(Binding::uuid($id)), true);
    }

    /** @return array<string, mixed> */
    public function replaceSyllabus(Request $request, string $id): array
    {
        return $this->syllabus($this->syllabi->replace(Binding::uuid($id), self::syllabusInput($request), Versioning::expected($request)), true);
    }

    /** @return list<array<string, mixed>> */
    public function plans(Request $request): array
    {
        return array_map($this->plan(...), $this->plans->list(
            Binding::optionalUuid($request->query('classId')), Binding::optionalUuid($request->query('subjectId')), Binding::optionalUuid($request->query('termId')),
        ));
    }

    public function createPlan(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);

        return response()->json($this->plan($this->plans->create(
            Binding::uuid($b['syllabusId'] ?? null), Binding::uuid($b['classSectionId'] ?? null), Binding::uuid($b['termId'] ?? null), self::items($b['items'] ?? null),
        )), 201);
    }

    /** @return array<string, mixed> */
    public function showPlan(string $id): array
    {
        return $this->plan($this->plans->loadVisible(Binding::uuid($id)));
    }

    /** @return array<string, mixed> */
    public function replacePlan(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());
        $status = ($b['status'] ?? null) === null ? null : Binding::enum($b['status'], PlanService::STATUSES);

        return $this->plan($this->plans->replace(Binding::uuid($id), $status, self::items($b['items'] ?? null), Versioning::expected($request)));
    }

    /** @return list<array<string, mixed>> */
    public function deliveries(string $id): array
    {
        return array_map(self::delivery(...), $this->plans->deliveriesOf(Binding::uuid($id)));
    }

    public function markTaught(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json(self::delivery($this->plans->markTaught(
            Binding::uuid($id), Binding::uuid($b['lessonId'] ?? null), Binding::date($b['taughtOn'] ?? null), Binding::optionalInt($b['periodNo'] ?? null), Binding::optionalString($b['notes'] ?? null),
        )), 201);
    }

    /** Decimals keep their fraction (`-1.0`) as Kotlin's BigDecimal did. */
    public function coverage(Request $request): JsonResponse
    {
        return self::decimals(array_map(static fn (array $r): array => [...$r, 'weeksDelta' => (float) $r['weeksDelta']], $this->plans->coverage(
            Binding::optionalUuid($request->query('classId')), Binding::optionalUuid($request->query('teacherId')),
            Binding::optionalUuid($request->query('subjectId')), Binding::optionalDate($request->query('asOf')),
        )));
    }

    public function settings(): JsonResponse
    {
        return self::decimals(['coverageToleranceWeeks' => $this->plans->tolerance()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $v = $b['coverageToleranceWeeks'] ?? null;
        if (! is_int($v) && ! is_float($v) && ! (is_string($v) && is_numeric($v))) {
            Binding::int($v);
        }

        return self::decimals(['coverageToleranceWeeks' => $this->plans->updateTolerance((float) $v)]);
    }

    /** @param array<array-key, mixed> $data */
    private static function decimals(array $data): JsonResponse
    {
        return response()->json($data, 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return SyllabusInput */
    private static function syllabusInput(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);

        return [
            'subjectId' => Binding::uuid($b['subjectId'] ?? null), 'gradeNodeId' => Binding::uuid($b['gradeNodeId'] ?? null),
            'academicYearId' => Binding::uuid($b['academicYearId'] ?? null),
            'status' => ($b['status'] ?? null) === null ? null : Binding::enum($b['status'], SyllabusService::STATUSES),
            'units' => ($b['units'] ?? null) === null ? null : array_map(self::unit(...), Binding::list($b['units'])),
        ];
    }

    /** @return UnitInput */
    private static function unit(mixed $raw): array
    {
        $u = Binding::object($raw);

        return [
            'id' => Binding::optionalUuid($u['id'] ?? null), 'code' => Binding::string($u['code'] ?? null), 'title' => Binding::store(Binding::text($u['title'] ?? null)),
            'ordinal' => Binding::optionalInt($u['ordinal'] ?? null),
            'lessons' => array_map(static function (mixed $raw): array {
                $l = Binding::object($raw);

                return [
                    'id' => Binding::optionalUuid($l['id'] ?? null), 'code' => Binding::string($l['code'] ?? null), 'title' => Binding::store(Binding::text($l['title'] ?? null)),
                    'ordinal' => Binding::optionalInt($l['ordinal'] ?? null), 'plannedPeriods' => Binding::optionalInt($l['plannedPeriods'] ?? null),
                    'objectives' => array_map(static function (mixed $raw): array {
                        $o = Binding::object($raw);

                        return [
                            'id' => Binding::optionalUuid($o['id'] ?? null), 'code' => Binding::string($o['code'] ?? null), 'text' => Binding::store(Binding::text($o['text'] ?? null)),
                            'bloomLevel' => ($o['bloomLevel'] ?? null) === null ? null : Binding::enum($o['bloomLevel'], SyllabusService::BLOOM),
                        ];
                    }, ($l['objectives'] ?? null) === null ? [] : Binding::list($l['objectives'])),
                ];
            }, ($u['lessons'] ?? null) === null ? [] : Binding::list($u['lessons'])),
        ];
    }

    /** @return list<ItemInput> */
    private static function items(mixed $raw): array
    {
        return array_map(static function (mixed $raw): array {
            $i = Binding::object($raw);

            return ['lessonId' => Binding::uuid($i['lessonId'] ?? null), 'weekStart' => Binding::date($i['weekStart'] ?? null), 'ordinal' => Binding::optionalInt($i['ordinal'] ?? null)];
        }, $raw === null ? [] : Binding::list($raw));
    }

    /** @return array<string, mixed> */
    private function syllabus(Syllabus $s, bool $withTree): array
    {
        return [
            'id' => $s->id, 'subjectId' => $s->subject_id, 'gradeNodeId' => $s->grade_node_id, 'academicYearId' => $s->academic_year_id, 'status' => $s->status,
            'units' => $withTree ? $this->syllabi->tree($s->id) : null, 'version' => $s->currentVersion(),
        ];
    }

    /** @return array<string, mixed> */
    private function plan(TeachingPlan $p): array
    {
        return [
            'id' => $p->id, 'syllabusId' => $p->syllabus_id, 'classSectionId' => $p->class_section_id, 'termId' => $p->term_id, 'subjectId' => $p->subject_id,
            'status' => $p->status,
            'items' => array_map(static fn (PlanItem $i): array => ['lessonId' => $i->lesson_id, 'weekStart' => $i->week_start->toDateString(), 'ordinal' => $i->ordinal], $this->plans->items($p->id)),
            'version' => $p->currentVersion(),
        ];
    }

    /** @return array<string, mixed> */
    private static function delivery(LessonDelivery $d): array
    {
        return [
            'id' => $d->id, 'lessonId' => $d->lesson_id, 'taughtOn' => $d->taught_on->toDateString(), 'periodNo' => $d->period_no, 'notes' => $d->notes,
            'teacherId' => $d->teacher_id, 'planId' => $d->plan_id,
        ];
    }
}
