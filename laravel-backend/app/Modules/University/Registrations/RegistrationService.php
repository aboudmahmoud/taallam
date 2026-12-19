<?php

declare(strict_types=1);

namespace App\Modules\University\Registrations;

use App\Modules\Academic\AcademicApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Modules\University\Catalog\CatalogService;
use App\Modules\University\Rules\Gpa;
use App\Modules\University\Rules\Prerequisite;
use App\Modules\University\Rules\UniversityRules;
use App\Modules\University\Support\Dec;
use App\Modules\University\Support\UniversityAccess;
use App\Platform\Audit\AuditTrail;
use App\Platform\Cache\TenantLocks;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use stdClass;

/**
 * R32.1 registration, add/drop, letters and standing (Kotlin `RegistrationService`). A student's registrations are taken one
 * at a time (credit limit, clashes) and then the section's seats one at a time, always in that order. Waitlisted courses
 * count towards credits and clashes, so a promotion later can never break a rule.
 *
 * @phpstan-import-type Standing from Gpa
 *
 * @phpstan-type Registration array{id: string, sectionId: string, studentId: string, status: string, finalLetter: string|null, gpaPoints: BigDecimal|null,
 *     termId: string, sectionCode: string, courseId: string, courseCode: string, courseTitle: array<string, string|null>, creditHours: BigDecimal,
 *     studentName: array<string, string|null>|null, studentCode: string|null, waitlistPosition: int|null, registeredAt: string}
 */
final readonly class RegistrationService
{
    private const array LIVE = ['REGISTERED', 'WAITLISTED', 'COMPLETED'];

    public function __construct(
        private CatalogService $catalog,
        private AcademicApi $academic,
        private PeopleApi $people,
        private UniversityAccess $access,
        private NotificationApi $notifications,
        private TenantContext $context,
        private TenantLocks $locks,
        private AuditTrail $audit,
    ) {}

    /** @return list<Registration> */
    public function list(?string $studentId, ?string $termId, ?string $sectionId): array
    {
        $teacher = $this->access->teacher();
        if ($studentId !== null && $teacher === null) {
            $this->access->requireStudent($studentId);
        }
        $student = $studentId ?? $this->access->self();
        $children = $this->access->children();
        if ($student === null && $sectionId === null && $children === null && $teacher === null) {
            throw new DomainProblem('filter-required', 'Choose a student or a section');
        }
        $rows = $this->query(static fn (Builder $q): Builder => $q
            ->when($student !== null, static fn (Builder $b): Builder => $b->where('r.student_id', $student))
            ->when($termId !== null, static fn (Builder $b): Builder => $b->where('r.term_id', $termId))
            ->when($sectionId !== null, static fn (Builder $b): Builder => $b->where('r.section_id', $sectionId))
            ->when($teacher !== null, static fn (Builder $b): Builder => $b->where('s.instructor_id', $teacher)));
        // A teacher sees their own sections (the query above); offices only students of their branches.
        if ($teacher === null) {
            $visible = array_values(array_filter(array_unique(array_column($rows, 'studentId')), $this->access->sees(...)));
            $rows = array_values(array_filter($rows, static fn (array $r): bool => in_array($r['studentId'], $visible, true)));
        }
        $names = [];
        foreach ($this->people->studentSummaries(array_values(array_unique(array_column($rows, 'studentId')))) as $s) {
            $names[$s->id] = $s;
        }

        return array_map(static fn (array $r): array => [
            ...$r, 'studentName' => ($names[$r['studentId']] ?? null)?->fullName, 'studentCode' => ($names[$r['studentId']] ?? null)?->studentCode,
        ], $rows);
    }

    /** @return Registration */
    public function register(string $sectionId, ?string $studentId): array
    {
        $student = $studentId ?? $this->access->self() ?? throw new DomainProblem('student-required', 'Choose the student');
        $this->access->requireStudent($student);
        $section = $this->catalog->sections(null, null, [$sectionId])[0] ?? throw new NotFoundProblem('CourseSection', $sectionId);
        $now = CarbonImmutable::now('UTC');
        // The registrar can still add a student after the window closes; the student cannot.
        if (! $this->access->isOffice()) {
            $w = $this->catalog->window($section['termId']);
            if ($w === null || $now->lessThan($w['opensAt']) || $now->greaterThan($w['closesAt'])) {
                throw new DomainProblem('registration-closed', 'Registration for this term is not open');
            }
        }

        return $this->locks->lock("university-student:{$student}", 30)->block(10, fn (): array => TenantDB::transaction(function () use ($student, $section, $now): array {
            $rules = $this->catalog->rules();
            $mine = $this->query(static fn (Builder $q): Builder => $q->where('r.student_id', $student));
            if (array_any($mine, static fn (array $r): bool => $r['courseCode'] === $section['courseCode'] && $r['termId'] === $section['termId'] && in_array($r['status'], self::LIVE, true))) {
                throw new ConflictProblem('already-registered', "The student already has {$section['courseCode']} this term");
            }
            $best = [];
            foreach ($mine as $r) {
                if ($r['status'] === 'COMPLETED' && $r['gpaPoints'] !== null && (! isset($best[$r['courseCode']]) || $r['gpaPoints']->isGreaterThan($best[$r['courseCode']]))) {
                    $best[$r['courseCode']] = $r['gpaPoints'];
                }
            }
            $lookup = static fn (string $c): ?BigDecimal => $best[$c] ?? null;
            $course = $this->catalog->courseById($section['courseId']);
            if ($course['prerequisite'] !== null) {
                $p = Prerequisite::parse($course['prerequisite'], $rules);
                if (! $p->satisfied($lookup)) {
                    $missing = $p->missing($lookup);
                    throw new DomainProblem('prerequisite-unmet', 'Prerequisites not met: '.implode('، ', $missing), ['missing' => $missing]);
                }
            }
            $standing = $this->standingOf($student, $rules);
            if ($standing['standing'] === 'SUSPENDED' && ! $this->access->isOffice()) {
                throw new DomainProblem('suspended', 'Academic standing is suspended. Contact student affairs');
            }
            $term = array_values(array_filter($mine, static fn (array $r): bool => $r['termId'] === $section['termId'] && in_array($r['status'], ['REGISTERED', 'WAITLISTED'], true)));
            $credits = $course['creditHours'];
            foreach ($term as $r) {
                $credits = $credits->plus($r['creditHours']);
            }
            $limit = self::limit($standing['standing'], $rules);
            if ($credits->isGreaterThan($limit)) {
                throw new DomainProblem('credit-limit', 'That would be '.Dec::plain($credits).' credit hours; the limit is '.Dec::plain($limit), ['limit' => Dec::json($limit)]);
            }
            foreach ($this->catalog->sections(null, null, array_column($term, 'sectionId')) as $other) {
                foreach ($other['meetings'] as $a) {
                    foreach ($section['meetings'] as $m) {
                        if ($a['dayOfWeek'] === $m['dayOfWeek'] && $a['startsAt'] < $m['endsAt'] && $m['startsAt'] < $a['endsAt']) {
                            throw new DomainProblem('time-clash', "The time clashes with {$other['courseCode']}", ['course' => $other['courseCode']]);
                        }
                    }
                }
            }
            $capacity = $this->lockSection($section['id']);
            $taken = TenantDB::table('university_registration')->where('section_id', $section['id'])->whereIn('status', ['REGISTERED', 'COMPLETED'])->count();
            $status = $taken < $capacity ? 'REGISTERED' : 'WAITLISTED';
            $id = (string) Str::uuid7();
            try {
                TenantDB::insert('university_registration', [
                    'id' => $id, 'section_id' => $section['id'], 'student_id' => $student, 'course_id' => $section['courseId'], 'term_id' => $section['termId'], 'status' => $status,
                    'registered_at' => Instant::toDb($now), 'registered_by' => $this->context->require()->userId,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new ConflictProblem('already-registered', "The student already has {$section['courseCode']} this term");
            }
            $this->audit->record('university.registration.create', 'CourseRegistration', $id, after: ['studentId' => $student, 'course' => $section['courseCode'], 'status' => $status]);

            return $this->one($id);
        }));
    }

    /**
     * Within the window the course disappears from the record; after it, until the withdrawal date, it stays as withdrawn.
     *
     * @return Registration
     */
    public function drop(string $id): array
    {
        $r = $this->query(static fn (Builder $q): Builder => $q->where('r.id', $id))[0] ?? null;
        if ($r === null || ! $this->access->sees($r['studentId'])) {
            throw new NotFoundProblem('CourseRegistration', $id);
        }
        if (! in_array($r['status'], ['REGISTERED', 'WAITLISTED'], true)) {
            throw new ConflictProblem('not-registered', 'The course is '.strtolower($r['status']));
        }
        $now = CarbonImmutable::now('UTC');
        $w = $this->catalog->window($r['termId']);
        $status = match (true) {
            $r['status'] === 'WAITLISTED' || ($w !== null && ! $now->greaterThan($w['closesAt'])) => 'DROPPED',
            ($w !== null && ! $now->greaterThan($w['withdrawUntil'])) || $this->access->isOffice() => 'WITHDRAWN',
            default => throw new DomainProblem('drop-closed', 'The time to drop or withdraw has passed'),
        };

        return $this->locks->lock("university-student:{$r['studentId']}", 30)->block(10, fn (): array => TenantDB::transaction(function () use ($r, $id, $status, $now): array {
            $capacity = $this->lockSection($r['sectionId']);
            $changed = TenantDB::table('university_registration')->where('id', $id)->whereIn('status', ['REGISTERED', 'WAITLISTED'])
                ->update(['status' => $status, 'ended_at' => Instant::toDb($now)]);
            if ($changed === 0) {
                throw new ConflictProblem('not-registered', 'The registration has changed');
            }
            $this->audit->record('university.registration.drop', 'CourseRegistration', $id, before: ['status' => $r['status']], after: ['status' => $status]);
            $this->promote($r['sectionId'], $capacity);

            return $this->one($id);
        }));
    }

    /**
     * Final letters for a section, by its instructor or the office. Entering one again corrects it; both values stay in the
     * audit log.
     *
     * @param  list<array{studentId: string, letter: string}>  $entries
     * @return list<Registration>
     */
    public function grade(string $sectionId, array $entries): array
    {
        $section = $this->catalog->sections(null, null, [$sectionId])[0] ?? throw new NotFoundProblem('CourseSection', $sectionId);
        $teacher = $this->access->teacher();
        if ($teacher !== null && $section['instructorId'] !== $teacher) {
            throw new NotFoundProblem('CourseSection', $sectionId);
        }
        if ($teacher === null) {
            if (! $this->access->isOffice()) {
                throw new ForbiddenProblem('forbidden', 'Only the instructor or the office enters grades');
            }
            $this->access->requireBranch($this->access->departmentBranch($this->catalog->courseById($section['courseId'])['departmentNodeId']));
        }
        $rules = $this->catalog->rules();
        TenantDB::transaction(function () use ($sectionId, $entries, $rules): void {
            $this->lockSection($sectionId);
            $roster = [];
            foreach ($this->query(static fn (Builder $q): Builder => $q->where('r.section_id', $sectionId)->whereIn('r.status', ['REGISTERED', 'COMPLETED'])) as $r) {
                $roster[$r['studentId']] = $r;
            }
            foreach ($entries as $e) {
                $r = $roster[$e['studentId']] ?? throw new DomainProblem('not-registered', 'A student in the list is not registered in this section');
                $points = $rules->points($e['letter']) ?? throw new DomainProblem('invalid-letter', "Unknown grade {$e['letter']}");
                if ($r['finalLetter'] === $e['letter']) {
                    continue;
                }
                TenantDB::table('university_registration')->where('id', $r['id'])->update([
                    'status' => 'COMPLETED', 'final_letter' => $e['letter'], 'gpa_points' => (string) $points, 'graded_by' => $this->context->require()->requireUser(),
                    'graded_at' => Instant::toDb(CarbonImmutable::now('UTC')),
                ]);
                $this->audit->record('university.grade.enter', 'CourseRegistration', $r['id'], before: ['letter' => $r['finalLetter']], after: ['letter' => $e['letter']]);
            }
        });

        return $this->list(null, null, $sectionId);
    }

    /** @return array<string, mixed> */
    public function standing(string $studentId): array
    {
        $teacher = $this->access->teacher();
        $teaches = $teacher !== null && TenantDB::table('university_registration', 'r')
            ->join('university_section as s', static fn (JoinClause $j): JoinClause => $j->on('s.tenant_id', '=', 'r.tenant_id')->on('s.id', '=', 'r.section_id'))
            ->where('r.student_id', $studentId)->where('s.instructor_id', $teacher)->whereIn('r.status', ['REGISTERED', 'COMPLETED'])->exists();
        if (! $teaches) {
            $this->access->requireStudent($studentId);
        }
        $rules = $this->catalog->rules();
        $s = $this->standingOf($studentId, $rules);

        return [
            'studentId' => $studentId, 'termGpa' => Dec::json($s['termGpa']), 'cumulativeGpa' => Dec::json($s['cumulativeGpa']), 'creditsAttempted' => Dec::json($s['attempted']),
            'creditsEarned' => Dec::json($s['earned']), 'standing' => $s['standing'], 'maxCredits' => Dec::json(self::limit($s['standing'], $rules)),
            'terms' => array_map(Gpa::termJson(...), $s['terms']),
        ];
    }

    /**
     * @param  Registration  $r
     * @return array<string, mixed>
     */
    public static function json(array $r): array
    {
        unset($r['courseId'], $r['registeredAt']);

        return [...$r, 'gpaPoints' => Dec::json($r['gpaPoints']), 'creditHours' => Dec::json($r['creditHours'])];
    }

    private function promote(string $sectionId, int $capacity): void
    {
        $taken = TenantDB::table('university_registration')->where('section_id', $sectionId)->whereIn('status', ['REGISTERED', 'COMPLETED'])->count();
        if ($taken >= $capacity) {
            return;
        }
        $waiting = $this->query(static fn (Builder $q): Builder => $q->where('r.section_id', $sectionId)->where('r.status', 'WAITLISTED'));
        usort($waiting, static fn (array $a, array $b): int => $a['waitlistPosition'] <=> $b['waitlistPosition']);
        foreach (array_slice($waiting, 0, $capacity - $taken) as $next) {
            TenantDB::table('university_registration')->where('id', $next['id'])->where('status', 'WAITLISTED')->update(['status' => 'REGISTERED']);
            $this->audit->record('university.registration.promote', 'CourseRegistration', $next['id'], after: ['studentId' => $next['studentId'], 'course' => $next['courseCode']]);
            $user = $this->people->studentUsers([$next['studentId']])[$next['studentId']] ?? null;
            $this->notifications->notify(new NotificationRequest(
                $user === null ? [] : [$user], 'university.seat-available', NotificationCategory::Schedule, ['course' => (string) ($next['courseTitle']['ar'] ?? '')],
                "university-seat:{$next['id']}", deepLink: '/university', payload: ['registrationId' => $next['id']],
            ));
        }
    }

    private function lockSection(string $id): int
    {
        $capacity = TenantDB::table('university_section')->where('id', $id)->lockForUpdate()->value('capacity');

        return $capacity === null ? throw new NotFoundProblem('CourseSection', $id) : (int) $capacity;
    }

    private static function limit(string $standing, UniversityRules $rules): BigDecimal
    {
        return in_array($standing, ['WARNING', 'PROBATION', 'SUSPENDED'], true) ? $rules->probationMaxCredits : $rules->maxCredits;
    }

    /** @return Standing */
    private function standingOf(string $studentId, UniversityRules $rules): array
    {
        $done = TenantDB::table('university_registration', 'r')
            ->join('university_course as c', static fn (JoinClause $j): JoinClause => $j->on('c.tenant_id', '=', 'r.tenant_id')->on('c.id', '=', 'r.course_id'))
            ->where('r.student_id', $studentId)->where('r.status', 'COMPLETED')->get(['r.course_id', 'r.term_id', 'c.credit_hours', 'r.gpa_points'])->all();
        $terms = [];
        foreach (array_unique(array_map(static fn (stdClass $r): string => (string) $r->term_id, $done)) as $t) {
            $info = $this->academic->term($t);
            if ($info !== null) {
                $terms[$t] = $info->startsOn;
            }
        }
        asort($terms);
        $order = array_flip(array_keys($terms));
        $attempts = [];
        foreach ($done as $r) {
            $t = (string) $r->term_id;
            if (isset($order[$t])) {
                $attempts[] = [
                    'courseId' => (string) $r->course_id, 'termId' => $t, 'termIndex' => $order[$t], 'credits' => Dec::of((string) $r->credit_hours),
                    'points' => Dec::of((string) $r->gpa_points),
                ];
            }
        }

        return Gpa::standing($attempts, $rules);
    }

    /** @return Registration */
    private function one(string $id): array
    {
        return $this->query(static fn (Builder $q): Builder => $q->where('r.id', $id))[0] ?? throw new NotFoundProblem('CourseRegistration', $id);
    }

    /**
     * @param  Closure(Builder): Builder  $where
     * @return list<Registration>
     */
    private function query(Closure $where): array
    {
        $q = TenantDB::table('university_registration', 'r')
            ->join('university_section as s', static fn (JoinClause $j): JoinClause => $j->on('s.tenant_id', '=', 'r.tenant_id')->on('s.id', '=', 'r.section_id'))
            ->join('university_course as c', static fn (JoinClause $j): JoinClause => $j->on('c.tenant_id', '=', 'r.tenant_id')->on('c.id', '=', 'r.course_id'))
            ->select(['r.id', 'r.section_id', 'r.student_id', 'r.status', 'r.final_letter', 'r.gpa_points', 'r.term_id', 'r.registered_at', 's.code as section_code', 'r.course_id',
                'c.code as course_code', 'c.title', 'c.credit_hours'])
            ->selectRaw("case when r.status = 'WAITLISTED' then (select count(*) from university_registration w where w.tenant_id = r.tenant_id and w.section_id = r.section_id
                and w.status = 'WAITLISTED' and (w.registered_at, w.id) <= (r.registered_at, r.id)) end as waitlist_position")
            ->latest('r.registered_at')->limit(2000);

        return array_values(array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'sectionId' => (string) $r->section_id, 'studentId' => (string) $r->student_id, 'status' => (string) $r->status,
            'finalLetter' => $r->final_letter === null ? null : (string) $r->final_letter, 'gpaPoints' => $r->gpa_points === null ? null : Dec::of((string) $r->gpa_points),
            'termId' => (string) $r->term_id, 'sectionCode' => (string) $r->section_code, 'courseId' => (string) $r->course_id, 'courseCode' => (string) $r->course_code,
            'courseTitle' => CatalogService::text($r->title), 'creditHours' => Dec::of((string) $r->credit_hours), 'studentName' => null, 'studentCode' => null,
            'waitlistPosition' => $r->waitlist_position === null ? null : (int) $r->waitlist_position, 'registeredAt' => (string) $r->registered_at,
        ], $where($q)->get()->all()));
    }
}
