<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Scheduling\Calendar\CalendarService;
use App\Modules\Scheduling\Calendar\Occurrence;
use App\Modules\Scheduling\Models\Substitution;
use App\Modules\Scheduling\Timetables\SubstitutionService;
use App\Platform\Http\Binding;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Substitutions, calendar views and the iCalendar export (Kotlin `SchedulingController`, R8.3–R8.4). */
final readonly class CalendarController
{
    public function __construct(private SubstitutionService $substitutions, private CalendarService $calendar, private TenantContext $context) {}

    /** @return list<array<string, mixed>> */
    public function substitutions(Request $request): array
    {
        return array_map(self::substitution(...), $this->substitutions->list(Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to'))));
    }

    public function createSubstitution(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);

        return response()->json(self::substitution($this->substitutions->create(
            Binding::uuid($b['entryId'] ?? null), Binding::date($b['onDate'] ?? null), Binding::uuid($b['substituteTeacherId'] ?? null),
            Binding::optionalUuid($b['roomId'] ?? null), Binding::optionalString($b['reason'] ?? null),
        )), 201);
    }

    /** @return list<array<string, mixed>> */
    public function view(Request $request): array
    {
        return array_map(static fn (Occurrence $o): array => $o->toArray(), $this->occurrences($request));
    }

    /** The same occurrences as an iCalendar file for phone and desktop calendar apps (R8.4). */
    public function ical(Request $request): Response
    {
        $language = $this->context->current()?->locale === 'en' ? 'en' : 'ar';
        $body = $this->calendar->ical($this->occurrences($request), $language === 'en' ? "Ta'allam" : 'تعلّم', $language);

        return new Response($body, 200, [
            'Content-Type' => 'text/calendar;charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="taallam.ics"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return list<Occurrence> */
    private function occurrences(Request $request): array
    {
        return $this->calendar->view(
            Binding::enum($request->query('ownerType'), CalendarService::OWNER_TYPES), Binding::optionalUuid($request->query('ownerId')),
            Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')),
        );
    }

    /** @return array<string, mixed> */
    private static function substitution(Substitution $s): array
    {
        return [
            'id' => $s->id, 'entryId' => $s->entry_id, 'onDate' => $s->on_date->toDateString(), 'substituteTeacherId' => $s->substitute_teacher_id,
            'roomId' => $s->room_id, 'reason' => $s->reason,
        ];
    }
}
