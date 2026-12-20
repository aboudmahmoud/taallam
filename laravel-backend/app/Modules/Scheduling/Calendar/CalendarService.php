<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Calendar;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\CalendarEventInfo;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Modules\Scheduling\Api\Lesson;
use App\Modules\Scheduling\Timetables\Lessons;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/** Calendar views of lessons, substitutions and school events, and their iCalendar export (Kotlin `CalendarService`, R8.4). */
final readonly class CalendarService
{
    public const array OWNER_TYPES = ['STUDENT', 'TEACHER', 'CLASS', 'ROOM', 'ME'];

    public function __construct(
        private Lessons $lessons,
        private AcademicApi $academic,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private TenancyApi $tenancy,
        private ScopeResolver $scope,
        private TenantContext $context,
    ) {}

    /** @return list<Occurrence> */
    public function view(string $ownerType, ?string $ownerId, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $start = $from ?? CarbonImmutable::now('UTC')->startOfDay();
        $end = $to ?? $start->addDays(6);
        if ($end->lt($start) || $start->addDays(62)->lt($end)) {
            throw new DomainProblem('invalid-range', 'Give a range of at most 62 days');
        }

        return $this->occurrences($this->target($ownerType, $ownerId, $start), $start, $end);
    }

    /** @return list<Occurrence> */
    public function occurrences(CalendarTarget $target, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($target->branchIds === []) {
            return [];
        }
        $zone = $this->zone();
        $byDay = [];
        for ($day = $start; ! $day->gt($end); $day = $day->addDay()) {
            $lessons = [];
            foreach ($target->branchIds as $branch) {
                foreach ($this->lessons->ofBranch($branch, $day) as $l) {
                    if ($target->matches($l)) {
                        $lessons[] = $l;
                    }
                }
            }
            $byDay[$day->toDateString()] = $lessons;
        }
        $all = array_merge([], ...array_values($byDay));
        $subjects = $this->academic->subjects(array_values(array_unique(array_map(static fn (Lesson $l): string => $l->subjectId, $all))));
        $classes = $this->academic->classes(array_values(array_unique(array_filter(array_map(static fn (Lesson $l): ?string => $l->classSectionId, $all)))));
        $groups = $this->curriculum->electiveGroups(array_values(array_unique(array_filter(array_map(static fn (Lesson $l): ?string => $l->electiveGroupId, $all)))));
        $out = [];
        foreach ($byDay as $date => $lessons) {
            foreach ($lessons as $l) {
                $subject = ($subjects[$l->subjectId] ?? null)->name ?? ['ar' => '—'];
                $group = $l->classSectionId !== null ? ($classes[$l->classSectionId] ?? null)?->name : ($l->electiveGroupId === null ? null : ($groups[$l->electiveGroupId] ?? null)?->name);
                $title = $subject;
                if ($target->teacherView() && $group !== null) {
                    $title = ['ar' => ($subject['ar'] ?? '').' · '.($group['ar'] ?? '')];
                    if (($subject['en'] ?? null) !== null) {
                        $title['en'] = $subject['en'].' · '.($group['en'] ?? $group['ar'] ?? '');
                    }
                }
                $out[] = new Occurrence(
                    $l->substitutionId !== null ? 'SUBSTITUTION' : 'LESSON', $title, self::at($date, $l->startsAt, $zone), self::at($date, $l->endsAt, $zone),
                    $l->subjectId, $l->teacherId, $l->roomId, $l->classSectionId, $l->substitutionId ?? $l->entryId,
                );
            }
        }
        $seen = [];
        foreach ($target->branchIds as $branch) {
            foreach ($this->academic->events($branch, $start, $end) as $e) {
                if (isset($seen[$e->id])) {
                    continue;
                }
                $seen[$e->id] = true;
                $out[] = new Occurrence(self::eventKind($e), $e->title, self::at($e->startsOn->toDateString(), '00:00', $zone), self::at($e->endsOn->addDay()->toDateString(), '00:00', $zone), refId: $e->id, allDay: true);
            }
        }
        $order = array_flip(Occurrence::KINDS);
        usort($out, static fn (Occurrence $a, Occurrence $b): int => [$a->startsAt, $order[$a->kind]] <=> [$b->startsAt, $order[$b->kind]]);

        return $out;
    }

    /** Resolves and authorizes the requested owner. Anything outside the caller's scope is reported as not found. */
    public function target(string $ownerType, ?string $ownerId, CarbonImmutable $day): CalendarTarget
    {
        $ctx = $this->context->require();
        $scope = $ctx->scope;
        if ($ownerType === 'ME') {
            return $this->me($scope, $ctx->userId, $day);
        }
        $id = $ownerId ?? throw new DomainProblem('owner-required', "ownerId is required for {$ownerType}");
        $denied = static fn (): NotFoundProblem => new NotFoundProblem(ucfirst(strtolower($ownerType)), $id);
        $allowed = $this->scope->branches();
        $inBranches = static fn (?string $branch): bool => $allowed === null || in_array($branch, $allowed, true);

        switch ($ownerType) {
            case 'STUDENT':
                $branch = $this->people->studentBranches([$id])[$id] ?? throw $denied();
                $ok = match ($scope->kind) {
                    AccessScope::CHILDREN => in_array($id, $scope->studentIds, true),
                    AccessScope::SELF => $id === $scope->personId,
                    AccessScope::ASSIGNMENTS => (function () use ($scope, $day, $id): bool {
                        [$classes, $students] = $this->teaches((string) $scope->teacherId, $day);

                        return in_array($this->people->currentClasses([$id])[$id] ?? null, $classes, true) || in_array($id, $students, true);
                    })(),
                    AccessScope::NONE => false,
                    default => $inBranches($branch),
                };
                if (! $ok) {
                    throw $denied();
                }

                return $this->studentTarget([$id], $day);
            case 'TEACHER':
                $staff = $this->people->staff([$id])[$id] ?? throw $denied();
                $ok = match ($scope->kind) {
                    AccessScope::ASSIGNMENTS => $id === $scope->teacherId,
                    AccessScope::SELF => $id === $scope->personId,
                    AccessScope::CHILDREN, AccessScope::NONE => false,
                    default => $inBranches($staff->branchId),
                };
                if (! $ok) {
                    throw $denied();
                }

                return new CalendarTarget([$staff->branchId], teacherId: $id);
            case 'CLASS':
                $c = $this->academic->classInfo($id) ?? throw $denied();
                $ok = match ($scope->kind) {
                    AccessScope::CHILDREN => in_array($id, array_values($this->people->currentClasses($scope->studentIds)), true),
                    AccessScope::SELF => $scope->personId !== null && ($this->people->currentClasses([$scope->personId])[$scope->personId] ?? null) === $id,
                    AccessScope::ASSIGNMENTS => in_array($id, $this->teaches((string) $scope->teacherId, $day)[0], true),
                    AccessScope::NONE => false,
                    default => $inBranches($c->branchId),
                };
                if (! $ok) {
                    throw $denied();
                }

                return new CalendarTarget([$c->branchId], classIds: [$id]);
            default: // ROOM
                $room = $this->academic->rooms([$id])[$id] ?? throw $denied();
                $ok = match ($scope->kind) {
                    AccessScope::CHILDREN, AccessScope::SELF, AccessScope::NONE => false,
                    AccessScope::ASSIGNMENTS => true,
                    default => $inBranches($room->branchId),
                };
                if (! $ok) {
                    throw $denied();
                }

                return new CalendarTarget([$room->branchId], roomId: $id);
        }
    }

    public function zone(): string
    {
        $tenant = $this->context->tenantIdOrNull();
        $zone = $tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings->timeZone;

        return $zone !== null && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'Africa/Cairo';
    }

    // ---- iCalendar (RFC 5545) export, R8.4

    /** @param list<Occurrence> $occurrences */
    public function ical(array $occurrences, string $calendarName, string $language): string
    {
        $utc = new DateTimeZone('UTC');
        $zone = new DateTimeZone($this->zone());
        $stamp = (new DateTimeImmutable('now', $utc))->format('Ymd\THis\Z');
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', "PRODID:-//Taallam//Calendar//{$language}", 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:'.self::escape($calendarName)];
        foreach ($occurrences as $o) {
            $title = $language === 'en' ? ($o->title['en'] ?? $o->title['ar'] ?? '') : ($o->title['ar'] ?? '');
            $start = $o->startsAt->setTimezone($utc)->format('Ymd\THis\Z');
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.strtolower($o->kind)."-{$o->refId}-{$start}@taallam.app";
            $lines[] = "DTSTAMP:{$stamp}";
            if ($o->allDay) {
                $lines[] = 'DTSTART;VALUE=DATE:'.$o->startsAt->setTimezone($zone)->format('Ymd');
                $lines[] = 'DTEND;VALUE=DATE:'.$o->endsAt->setTimezone($zone)->format('Ymd');
                $lines[] = 'TRANSP:TRANSPARENT';
            } else {
                $lines[] = "DTSTART:{$start}";
                $lines[] = 'DTEND:'.$o->endsAt->setTimezone($utc)->format('Ymd\THis\Z');
            }
            $lines[] = 'SUMMARY:'.self::escape($title);
            $lines[] = "CATEGORIES:{$o->kind}";
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode('', array_map(static fn (string $l): string => self::fold($l)."\r\n", $lines));
    }

    private static function escape(string $s): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\\,', '\\n', '\\n'], $s);
    }

    /** Folds content lines longer than 75 octets without splitting a UTF-8 character (RFC 5545 §3.1). */
    private static function fold(string $line): string
    {
        $out = '';
        $octets = 0;
        $limit = 75;
        foreach (mb_str_split($line) as $ch) {
            $size = strlen($ch);
            if ($octets + $size > $limit) {
                $out .= "\r\n ";
                $octets = 0;
                $limit = 74; // the leading space counts
            }
            $out .= $ch;
            $octets += $size;
        }

        return $out;
    }

    private static function eventKind(CalendarEventInfo $e): string
    {
        return match ($e->kind) {
            'HOLIDAY' => 'HOLIDAY',
            'EXAM_PERIOD' => 'EXAM',
            default => 'EVENT',
        };
    }

    private static function at(string $date, string $time, string $zone): DateTimeImmutable
    {
        return (new DateTimeImmutable("{$date} {$time}", new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'));
    }

    private function me(AccessScope $scope, ?string $userId, CarbonImmutable $day): CalendarTarget
    {
        return match ($scope->kind) {
            AccessScope::ASSIGNMENTS => $this->teacherTarget((string) $scope->teacherId),
            AccessScope::CHILDREN => $this->studentTarget($scope->studentIds, $day),
            AccessScope::SELF => $scope->personId === null ? new CalendarTarget([])
                : ($this->people->studentBranches([$scope->personId]) !== [] ? $this->studentTarget([$scope->personId], $day) : $this->teacherTarget($scope->personId)),
            // Administrators who also teach see their own lessons.
            default => ($staff = $userId === null ? null : $this->people->staffByUser($userId)) === null ? new CalendarTarget([]) : $this->teacherTarget($staff->id),
        };
    }

    private function teacherTarget(string $teacherId): CalendarTarget
    {
        $staff = $this->people->staff([$teacherId])[$teacherId] ?? null;

        return $staff === null ? new CalendarTarget([]) : new CalendarTarget([$staff->branchId], teacherId: $teacherId);
    }

    /** @param list<string> $studentIds */
    private function studentTarget(array $studentIds, CarbonImmutable $day): CalendarTarget
    {
        return new CalendarTarget(
            array_values(array_unique(array_values($this->people->studentBranches($studentIds)))),
            array_values(array_unique(array_values($this->people->currentClasses($studentIds)))),
            array_values(array_unique(array_merge([], ...array_values($this->curriculum->electiveGroupsOfStudents($studentIds, $day))))),
        );
    }

    /**
     * Classes a teacher teaches on `$day`, and the students of their elective groups.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function teaches(string $teacherId, CarbonImmutable $day): array
    {
        $active = $this->curriculum->activeAssignments($day, $teacherId);
        $groups = array_values(array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->electiveGroupId, $active)));

        return [
            array_values(array_unique(array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->classSectionId, $active)))),
            array_values(array_unique(array_merge([], ...array_values($this->curriculum->electiveMembers($groups, $day))))),
        ];
    }
}
