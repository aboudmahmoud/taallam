<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass;

use App\Modules\Academic\AcademicApi;
use App\Modules\Addons\LiveClass\Meetings\Meeting;
use App\Modules\Addons\LiveClass\Meetings\MeetingProviderException;
use App\Modules\Addons\LiveClass\Meetings\MeetingProviders;
use App\Modules\Addons\LiveClass\Meetings\MeetingRequest;
use App\Modules\Booking\BookingApi;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\Api\StudentAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Scheduling\SchedulingApi;
use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * M34 live classes (Kotlin `LiveClassService`): an online meeting for a timetable lesson or a tutoring session. The class sees
 * the join link; only the teacher and whoever created it see the host link.
 *
 * @phpstan-type Target array{title: array{ar: string, en: string}, branchId: string, teacherId: string, classId: string|null, groupId: string|null, learners: list<string>}
 * @phpstan-type Body array{provider: string, timetableEntryId: string|null, tutoringSessionId: string|null, startsAt: CarbonImmutable, durationMinutes: int}
 */
final readonly class LiveClassService
{
    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private PeopleApi $people,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private SchedulingApi $scheduling,
        private BookingApi $tutoring,
        private IdentityApi $identity,
        private MeetingProviders $providers,
        private NotificationApi $notifications,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /**
     * The provider is called outside any transaction; if saving fails afterwards, the meeting is removed again.
     *
     * @param  Body  $b
     * @return array<string, mixed>
     */
    public function create(array $b): array
    {
        $provider = $this->providers->get($b['provider'])
            ?? throw new DomainProblem('provider-not-configured', "{$b['provider']} is not set up on this server", ['available' => $this->providers->keys()]);
        if ($b['durationMinutes'] < 5 || $b['durationMinutes'] > 600) {
            throw new DomainProblem('invalid-duration', 'The class lasts 5 to 600 minutes');
        }
        if ($b['startsAt']->addMinutes($b['durationMinutes'])->lessThan($this->clock->now())) {
            throw new DomainProblem('starts-in-past', 'The class is over');
        }
        $ref = $b['timetableEntryId'] ?? (string) $b['tutoringSessionId'];
        $t = TenantDB::transaction(function () use ($b, $ref): array {
            $t = $this->target($b);
            $scope = $this->access->scope();
            if ($scope->kind === AccessScope::ASSIGNMENTS ? $scope->teacherId !== $t['teacherId'] : ! $this->access->inBranch($t['branchId'])) {
                throw new NotFoundProblem('Lesson', $ref);
            }
            if ($this->existing($b)) {
                throw new ConflictProblem('live-class-exists', 'This lesson already has a live class');
            }

            return $t;
        });
        try {
            $meeting = $provider->create(new MeetingRequest($t['title']['ar'], $b['startsAt'], $b['durationMinutes'], $this->clock->zone()));
        } catch (MeetingProviderException $e) {
            Log::warning("Live class provider {$b['provider']} failed: ".$e->getMessage());

            throw new DomainProblem('provider-failed', 'The meeting service did not answer. Try again');
        }
        try {
            return TenantDB::transaction(fn (): array => $this->save($b, $t, $meeting));
        } catch (Throwable $e) {
            if ($meeting->ref !== null) {
                try {
                    $provider->cancel($meeting->ref);
                } catch (Throwable $c) {
                    Log::warning("Meeting {$meeting->ref} was left at {$b['provider']}: ".$c->getMessage());
                }
            }

            throw $e;
        }
    }

    /**
     * Classes not finished yet that the caller teaches, attends (or whose child does), or runs the branch of.
     *
     * @return array{providers: list<string>, items: list<array<string, mixed>>}
     */
    public function list(): array
    {
        $live = $this->rows(TenantDB::table('addon_liveclass_live_class')->whereNull('cancelled_at')
            ->whereRaw('date_add(starts_at, interval duration_minutes minute) > ?', [Instant::toDb($this->clock->now())])->oldest('starts_at')->limit(500));
        $family = $this->access->family();
        if ($family === null) {
            $scope = $this->access->scope();
            $me = $scope->kind === AccessScope::ASSIGNMENTS ? $scope->teacherId : null;
            $seen = array_filter($live, fn (array $r): bool => $me !== null ? $r['teacherId'] === $me : $this->access->inBranch($r['branchId']));
        } else {
            $classes = array_values($this->people->currentClasses($family));
            $groups = array_merge([], ...array_values($this->curriculum->electiveGroupsOfStudents($family, $this->clock->today())));
            $seen = array_filter($live, function (array $r) use ($classes, $groups, $family): bool {
                if (in_array($r['classId'], $classes, true) || in_array($r['groupId'], $groups, true)) {
                    return true;
                }
                $s = $r['session'] === null ? null : $this->tutoring->session($r['session']);

                return $s !== null && array_intersect($s->learnerIds, $family) !== [];
            });
        }

        return ['providers' => $this->providers->keys(), 'items' => array_values(array_map($this->dto(...), $seen))];
    }

    public function cancel(string $id): void
    {
        $r = TenantDB::transaction(function () use ($id): array {
            $r = $this->rows(TenantDB::table('addon_liveclass_live_class')->where('id', $id)->whereNull('cancelled_at')->lockForUpdate())[0] ?? throw new NotFoundProblem('LiveClass', $id);
            $scope = $this->access->scope();
            if ($scope->kind === AccessScope::ASSIGNMENTS ? $scope->teacherId !== $r['teacherId'] : ! $this->access->inBranch($r['branchId'])) {
                throw new NotFoundProblem('LiveClass', $id);
            }
            TenantDB::table('addon_liveclass_live_class')->where('id', $id)->update(['cancelled_at' => Instant::toDb($this->clock->now())]);
            if ($r['session'] !== null) {
                $this->tutoring->setOnlineUrl($r['session'], null);
            }
            $this->audit->record('liveclass.cancel', 'LiveClass', $id);

            return $r;
        });
        if ($r['ref'] !== null) {
            try {
                $this->providers->get($r['provider'])?->cancel($r['ref']);
            } catch (Throwable $e) {
                Log::warning("Meeting {$r['ref']} was left at {$r['provider']}: ".$e->getMessage());
            }
        }
    }

    /**
     * @param  Body  $b
     * @return Target
     */
    private function target(array $b): array
    {
        if (($b['timetableEntryId'] === null) === ($b['tutoringSessionId'] === null)) {
            throw new DomainProblem('lesson-or-session', 'Choose a lesson or a tutoring session');
        }
        if ($b['tutoringSessionId'] !== null) {
            $s = $this->tutoring->session($b['tutoringSessionId']) ?? throw new NotFoundProblem('TutoringSession', $b['tutoringSessionId']);
            $ar = $s->title['ar'];

            return ['title' => ['ar' => $ar, 'en' => (string) ($s->title['en'] ?? $ar)], 'branchId' => $s->branchId, 'teacherId' => $s->teacherId, 'classId' => null, 'groupId' => null,
                'learners' => $s->learnerIds];
        }
        $entry = (string) $b['timetableEntryId'];
        $day = $b['startsAt']->setTimezone($this->clock->zone())->startOfDay();
        $l = $this->scheduling->lesson($entry, $day) ?? throw new DomainProblem('no-lesson-that-day', "This lesson is not taught on {$day->toDateString()}");
        $subject = $this->academic->subject($l->subjectId)->name ?? ['ar' => 'حصة', 'en' => 'Lesson'];
        $klass = $l->classSectionId === null ? null : $this->academic->classInfo($l->classSectionId);
        $group = $l->electiveGroupId === null ? null : ($this->curriculum->electiveGroups([$l->electiveGroupId])[$l->electiveGroupId] ?? null);
        $year = $group === null ? null : $this->academic->year($group->academicYearId);
        $branch = $klass->branchId ?? $year->branchId ?? throw new NotFoundProblem('Lesson', $entry);
        $who = $klass->name ?? $group->name ?? ['ar' => ''];
        $learners = $l->classSectionId !== null
            ? $this->people->rosters([$l->classSectionId], $day)[$l->classSectionId] ?? []
            : $this->curriculum->electiveMembers([(string) $l->electiveGroupId], $day)[(string) $l->electiveGroupId] ?? [];
        $en = static fn (array $t): string => (string) (($t['en'] ?? null) ?: ($t['ar'] ?? ''));

        return [
            'title' => ['ar' => ($subject['ar'] ?? '').' — '.($who['ar'] ?? ''), 'en' => $en($subject).' — '.$en($who)],
            'branchId' => $branch, 'teacherId' => $l->teacherId, 'classId' => $l->classSectionId, 'groupId' => $l->electiveGroupId, 'learners' => $learners,
        ];
    }

    /** @param  Body  $b */
    private function existing(array $b): bool
    {
        $q = TenantDB::table('addon_liveclass_live_class')->whereNull('cancelled_at');

        return ($b['tutoringSessionId'] !== null
            ? $q->where('tutoring_session_id', $b['tutoringSessionId'])
            : $q->where('timetable_entry_id', $b['timetableEntryId'])->where('starts_at', Instant::toDb($b['startsAt'])))->exists();
    }

    /**
     * @param  Body  $b
     * @param  Target  $t
     * @return array<string, mixed>
     */
    private function save(array $b, array $t, Meeting $m): array
    {
        $id = (string) Str::uuid7();
        try {
            TenantDB::insert('addon_liveclass_live_class', [
                'id' => $id, 'provider' => $b['provider'], 'provider_ref' => $m->ref, 'title' => json_encode($t['title'], JSON_UNESCAPED_UNICODE),
                'timetable_entry_id' => $b['timetableEntryId'], 'tutoring_session_id' => $b['tutoringSessionId'], 'branch_id' => $t['branchId'], 'teacher_id' => $t['teacherId'],
                'class_section_id' => $t['classId'], 'elective_group_id' => $t['groupId'], 'starts_at' => Instant::toDb($b['startsAt']), 'duration_minutes' => $b['durationMinutes'],
                'join_url' => $m->joinUrl, 'host_url' => $m->hostUrl, 'created_at' => Instant::toDb($this->clock->now()), 'created_by' => $this->context->require()->requireUser(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new ConflictProblem('live-class-exists', 'This lesson already has a live class');
        }
        if ($b['tutoringSessionId'] !== null) {
            $this->tutoring->setOnlineUrl($b['tutoringSessionId'], $m->joinUrl);
        }
        $users = array_values(array_unique(array_merge(
            array_merge([], ...array_values($this->identity->usersOfPersons($t['learners']))),
            array_merge([], ...array_values($this->people->guardianUsers($t['learners']))),
        )));
        if ($users !== []) {
            $this->notifications->notify(new NotificationRequest(
                $users, 'liveclass.created', NotificationCategory::Schedule, ['title' => $t['title']['ar'], 'startsAt' => $this->clock->shown($b['startsAt'])],
                "liveclass:{$id}", "taallam://live/{$id}",
            ));
        }
        $this->audit->record('liveclass.create', 'LiveClass', $id, after: ['provider' => $b['provider'], 'startsAt' => Instant::toJson($b['startsAt'])]);

        return $this->dto($this->rows(TenantDB::table('addon_liveclass_live_class')->where('id', $id))[0]);
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function dto(array $r): array
    {
        $host = $r['createdBy'] === $this->context->require()->userId || $r['teacherId'] === $this->access->staffId();
        $out = ['id' => $r['id'], 'provider' => $r['provider'], 'title' => $r['title'], 'startsAt' => Instant::toJson($r['startsAt']), 'durationMinutes' => $r['minutes'], 'joinUrl' => $r['joinUrl']];
        if ($host) {
            $out['hostUrl'] = $r['hostUrl'];
        }

        return $out + ['teacherId' => $r['teacherId']];
    }

    /** @return list<array{id: string, provider: string, ref: string|null, title: array<string, string|null>, session: string|null, branchId: string, teacherId: string, classId: string|null, groupId: string|null, startsAt: CarbonImmutable, minutes: int, joinUrl: string, hostUrl: string, createdBy: string}> */
    private function rows(Builder $q): array
    {
        $s = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

        return array_values(array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'provider' => (string) $r->provider, 'ref' => $s($r->provider_ref), 'title' => (array) json_decode((string) $r->title, true),
            'session' => $s($r->tutoring_session_id), 'branchId' => (string) $r->branch_id, 'teacherId' => (string) $r->teacher_id, 'classId' => $s($r->class_section_id),
            'groupId' => $s($r->elective_group_id), 'startsAt' => CarbonImmutable::instance(Instant::fromDb((string) $r->starts_at)), 'minutes' => (int) $r->duration_minutes,
            'joinUrl' => (string) $r->join_url, 'hostUrl' => (string) $r->host_url, 'createdBy' => (string) $r->created_by,
        ], $q->get()->all()));
    }
}
