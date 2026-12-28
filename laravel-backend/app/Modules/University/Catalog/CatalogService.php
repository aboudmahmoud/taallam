<?php

declare(strict_types=1);

namespace App\Modules\University\Catalog;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\TermInfo;
use App\Modules\People\PeopleApi;
use App\Modules\University\Rules\Prerequisite;
use App\Modules\University\Rules\UniversityRules;
use App\Modules\University\Support\Dec;
use App\Modules\University\Support\UniversityAccess;
use App\Platform\Audit\AuditTrail;
use App\Platform\Cache\TenantLocks;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use stdClass;

/**
 * R32.1 catalogue, sections, registration windows and the university's rules (Kotlin `CatalogService`).
 *
 * @phpstan-type Course array{id: string, departmentNodeId: string, code: string, title: array<string, string|null>, creditHours: BigDecimal, prerequisite: array<mixed>|null}
 * @phpstan-type Meeting array{dayOfWeek: int, startsAt: string, endsAt: string}
 * @phpstan-type Section array{id: string, courseId: string, termId: string, code: string, instructorId: string|null, capacity: int, enrolled: int, waitlisted: int,
 *     roomId: string|null, meetings: list<Meeting>, courseCode: string, courseTitle: array<string, string|null>, creditHours: BigDecimal,
 *     instructorName: array<string, string|null>|null, roomName: array<string, string|null>|null}
 * @phpstan-type CourseInput array{departmentNodeId: string, code: string, title: array{ar: string, en: string|null}, creditHours: BigDecimal, prerequisite: mixed}
 * @phpstan-type SectionInput array{courseId: string, termId: string, code: string, instructorId: string|null, capacity: int, roomId: string|null, meetings: list<Meeting>}
 * @phpstan-type Window array{termId: string, opensAt: CarbonImmutable, closesAt: CarbonImmutable, withdrawUntil: CarbonImmutable}
 */
final readonly class CatalogService
{
    private const string TIME = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    public function __construct(
        private AcademicApi $academic,
        private PeopleApi $people,
        private UniversityAccess $access,
        private TenantContext $context,
        private TenantLocks $locks,
        private AuditTrail $audit,
    ) {}

    public function rules(): UniversityRules
    {
        $stored = TenantDB::table('university_setting')->value('rules');
        $a = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($a) ? UniversityRules::fromArray($a) : UniversityRules::defaults();
    }

    public function saveRules(UniversityRules $r): UniversityRules
    {
        $r->validate();
        $before = $this->rules();
        $json = (string) json_encode($r->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        TenantDB::transaction(function () use ($before, $json): void {
            TenantDB::upsert('university_setting', ['rules' => $json], ['tenant_id'], ['rules']);
            $this->audit->record('university.rules.update', 'UniversitySetting', null,
                before: ['rules' => json_encode($before->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)], after: ['rules' => $json]);
        });

        return $r;
    }

    // ── courses

    /** @return list<Course> */
    public function courses(?string $departmentId, ?string $q): array
    {
        $query = TenantDB::table('university_course')->when($departmentId !== null, static fn (Builder $b): Builder => $b->where('department_node_id', $departmentId));
        $term = $q === null ? '' : trim($q);
        if ($term !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($term)).'%';
            $query->where(static fn (Builder $w): Builder => $w->whereRaw('lower(code) like ?', [$like])
                ->orWhereRaw("lower(json_unquote(json_extract(title, '$.ar'))) like ?", [$like])
                ->orWhereRaw("lower(json_unquote(json_extract(title, '$.en'))) like ?", [$like]));
        }

        return array_values(array_map(self::course(...), $query->orderBy('code')->limit(1000)->get()->all()));
    }

    /** @return Course */
    public function courseById(string $id): array
    {
        $row = TenantDB::table('university_course')->where('id', $id)->first();

        return $row === null ? throw new NotFoundProblem('Course', $id) : self::course($row);
    }

    /**
     * Creates a course, or changes the one with `$id`. Prerequisites must name existing courses and never lead back to the course.
     *
     * @param  CourseInput  $b
     * @return Course
     */
    public function saveCourse(?string $id, array $b): array
    {
        $branch = $this->access->departmentBranch($b['departmentNodeId']);
        $this->access->requireBranch($branch);
        if ($id !== null) {
            $was = TenantDB::table('university_course')->where('id', $id)->value('branch_id');
            $this->access->requireBranch(is_string($was) ? $was : throw new NotFoundProblem('Course', $id));
        }
        $code = mb_strtoupper(trim($b['code']));
        if (preg_match('/^[\p{L}0-9][\p{L}0-9 -]{1,19}$/u', $code) !== 1) {
            throw new DomainProblem('invalid-code', 'A course code is 2-20 letters and digits');
        }
        if (trim($b['title']['ar']) === '') {
            throw new DomainProblem('title-required', 'Enter the course title');
        }
        if (! $b['creditHours']->isPositive() || $b['creditHours']->isGreaterThan(30)) {
            throw new DomainProblem('invalid-credits', 'Credit hours must be above 0 and at most 30');
        }
        $tree = $b['prerequisite'];
        $tree = $tree === null || $tree === [] ? null : $tree;
        if ($tree !== null) {
            $this->checkPrerequisite($code, Prerequisite::parse($tree, $this->rules()));
        }
        $now = Instant::toDb(CarbonImmutable::now('UTC'));
        $key = $id ?? (string) Str::uuid7();
        $values = [
            'department_node_id' => $b['departmentNodeId'], 'branch_id' => $branch, 'code' => $code, 'title' => json_encode($b['title'], JSON_UNESCAPED_UNICODE),
            'credit_hours' => (string) $b['creditHours'], 'prerequisite' => $tree === null ? null : json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), 'updated_at' => $now,
        ];
        TenantDB::transaction(function () use ($id, $key, $values, $now, $code, $b, $tree): void {
            try {
                if ($id === null) {
                    TenantDB::insert('university_course', ['id' => $key, ...$values, 'created_at' => $now, 'created_by' => $this->context->require()->userId]);
                } else {
                    TenantDB::table('university_course')->where('id', $key)->update($values);
                }
            } catch (UniqueConstraintViolationException) {
                throw new ConflictProblem('duplicate-code', "Course {$code} already exists");
            }
            $this->audit->record($id === null ? 'university.course.create' : 'university.course.update', 'Course', $key,
                after: ['code' => $code, 'creditHours' => Dec::json($b['creditHours']), 'prerequisite' => $tree === null ? null : json_encode($tree, JSON_UNESCAPED_UNICODE)]);
        });

        return $this->courseById($key);
    }

    // ── sections

    /**
     * @param  list<string>|null  $ids
     * @return list<Section>
     */
    public function sections(?string $termId, ?string $courseId, ?array $ids = null): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = TenantDB::table('university_section', 's')
            ->join('university_course as c', static fn (JoinClause $j): JoinClause => $j->on('c.tenant_id', '=', 's.tenant_id')->on('c.id', '=', 's.course_id'))
            ->when($termId !== null, static fn (Builder $q): Builder => $q->where('s.term_id', $termId))
            ->when($courseId !== null, static fn (Builder $q): Builder => $q->where('s.course_id', $courseId))
            ->when($ids !== null, static fn (Builder $q): Builder => $q->whereIn('s.id', $ids ?? []))
            ->orderBy('c.code')->orderBy('s.code')
            ->select(['s.id', 's.course_id', 's.term_id', 's.code', 's.instructor_id', 's.capacity', 's.room_id', 'c.code as course_code', 'c.title', 'c.credit_hours'])
            ->selectRaw("(select count(*) from university_registration r where r.tenant_id = s.tenant_id and r.section_id = s.id and r.status in ('REGISTERED', 'COMPLETED')) as enrolled")
            ->selectRaw("(select count(*) from university_registration r where r.tenant_id = s.tenant_id and r.section_id = s.id and r.status = 'WAITLISTED') as waitlisted")
            ->get()->all();
        if ($rows === []) {
            return [];
        }
        $meetings = [];
        foreach (TenantDB::table('university_section_meeting')->whereIn('section_id', array_map(static fn (stdClass $r): string => (string) $r->id, $rows))
            ->orderBy('day_of_week')->oldest('starts_at')->get()->all() as $m) {
            $meetings[(string) $m->section_id][] = ['dayOfWeek' => (int) $m->day_of_week, 'startsAt' => substr((string) $m->starts_at, 0, 5), 'endsAt' => substr((string) $m->ends_at, 0, 5)];
        }
        $staff = $this->people->staff(array_values(array_unique(array_filter(array_map(static fn (stdClass $r): ?string => $r->instructor_id === null ? null : (string) $r->instructor_id, $rows)))));
        $rooms = $this->academic->rooms(array_values(array_unique(array_filter(array_map(static fn (stdClass $r): ?string => $r->room_id === null ? null : (string) $r->room_id, $rows)))));

        return array_values(array_map(static function (stdClass $r) use ($meetings, $staff, $rooms): array {
            $instructor = $r->instructor_id === null ? null : (string) $r->instructor_id;
            $room = $r->room_id === null ? null : (string) $r->room_id;

            return [
                'id' => (string) $r->id, 'courseId' => (string) $r->course_id, 'termId' => (string) $r->term_id, 'code' => (string) $r->code, 'instructorId' => $instructor,
                'capacity' => (int) $r->capacity, 'enrolled' => (int) $r->enrolled, 'waitlisted' => (int) $r->waitlisted, 'roomId' => $room,
                'meetings' => $meetings[(string) $r->id] ?? [], 'courseCode' => (string) $r->course_code, 'courseTitle' => self::text($r->title), 'creditHours' => Dec::of((string) $r->credit_hours),
                'instructorName' => $instructor === null ? null : ($staff[$instructor]->fullName ?? null), 'roomName' => $room === null ? null : ($rooms[$room]->name ?? null),
            ];
        }, $rows));
    }

    /**
     * @param  SectionInput  $b
     * @return Section
     */
    public function createSection(array $b): array
    {
        $course = $this->courseById($b['courseId']);
        $this->access->requireBranch($this->access->departmentBranch($course['departmentNodeId']));
        if ($this->academic->term($b['termId']) === null) {
            throw new NotFoundProblem('Term', $b['termId']);
        }
        $code = trim($b['code']);
        if ($code === '' || mb_strlen($code) > 20) {
            throw new DomainProblem('invalid-code', 'Enter a section code');
        }
        if ($b['capacity'] < 1 || $b['capacity'] > 5000) {
            throw new DomainProblem('invalid-capacity', 'Capacity must be 1 to 5000');
        }
        if ($b['instructorId'] !== null && ! isset($this->people->staff([$b['instructorId']])[$b['instructorId']])) {
            throw new NotFoundProblem('Staff', $b['instructorId']);
        }
        $room = null;
        if ($b['roomId'] !== null) {
            $room = $this->academic->rooms([$b['roomId']])[$b['roomId']] ?? throw new NotFoundProblem('Room', $b['roomId']);
        }
        if ($room?->capacity !== null && $room->capacity < $b['capacity']) {
            throw new DomainProblem('room-too-small', "The hall holds {$room->capacity}");
        }
        $times = [];
        foreach ($b['meetings'] as $m) {
            if (preg_match(self::TIME, $m['startsAt']) !== 1 || preg_match(self::TIME, $m['endsAt']) !== 1) {
                throw new DomainProblem('invalid-time', 'Use HH:mm');
            }
            if ($m['dayOfWeek'] < 1 || $m['dayOfWeek'] > 7 || $m['endsAt'] <= $m['startsAt']) {
                throw new DomainProblem('invalid-time', 'Check the meeting times');
            }
            $times[] = $m;
        }
        foreach ($times as $i => $a) {
            foreach (array_slice($times, $i + 1) as $o) {
                if (self::overlap($a, $o)) {
                    throw new DomainProblem('invalid-time', 'Two meetings of the section overlap');
                }
            }
        }
        // Sections of a term are planned one at a time, so two requests cannot take the same hall at once.
        $id = (string) Str::uuid7();
        $this->locks->lock("university-term:{$b['termId']}", 30)->block(10, function () use ($b, $times, $id, $code, $course): void {
            TenantDB::transaction(function () use ($b, $times, $id, $code, $course): void {
                foreach ($times as $m) {
                    if ($b['roomId'] === null && $b['instructorId'] === null) {
                        break;
                    }
                    $busy = TenantDB::table('university_section_meeting', 'm')
                        ->join('university_section as s', static fn (JoinClause $j): JoinClause => $j->on('s.tenant_id', '=', 'm.tenant_id')->on('s.id', '=', 'm.section_id'))
                        ->join('university_course as c', static fn (JoinClause $j): JoinClause => $j->on('c.tenant_id', '=', 's.tenant_id')->on('c.id', '=', 's.course_id'))
                        ->where('s.term_id', $b['termId'])->where('m.day_of_week', $m['dayOfWeek'])->where('m.starts_at', '<', $m['endsAt'].':00')->where('m.ends_at', '>', $m['startsAt'].':00')
                        ->where(static fn (Builder $w): Builder => $w->when($b['roomId'] !== null, static fn (Builder $q): Builder => $q->orWhere('s.room_id', $b['roomId']))
                            ->when($b['instructorId'] !== null, static fn (Builder $q): Builder => $q->orWhere('s.instructor_id', $b['instructorId'])))
                        ->first(['s.room_id', 'c.code as course_code', 's.code']);
                    if ($busy !== null) {
                        $room = $b['roomId'] !== null && $busy->room_id === $b['roomId'];
                        throw new ConflictProblem($room ? 'room-busy' : 'instructor-busy', ($room ? 'The hall' : 'The instructor')." is taken by {$busy->course_code} {$busy->code} at that time");
                    }
                }
                try {
                    TenantDB::insert('university_section', [
                        'id' => $id, 'course_id' => $b['courseId'], 'term_id' => $b['termId'], 'code' => $code, 'instructor_id' => $b['instructorId'], 'capacity' => $b['capacity'],
                        'room_id' => $b['roomId'], 'created_at' => Instant::toDb(CarbonImmutable::now('UTC')), 'created_by' => $this->context->require()->userId,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw new ConflictProblem('duplicate-code', "Section {$code} of {$course['code']} already exists in this term");
                }
                foreach ($times as $m) {
                    TenantDB::insert('university_section_meeting', [
                        'id' => (string) Str::uuid7(), 'section_id' => $id, 'day_of_week' => $m['dayOfWeek'], 'starts_at' => $m['startsAt'].':00', 'ends_at' => $m['endsAt'].':00',
                    ]);
                }
                $this->audit->record('university.section.create', 'CourseSection', $id, after: ['course' => $course['code'], 'code' => $code, 'capacity' => $b['capacity']]);
            });
        });

        return $this->sections(null, null, [$id])[0];
    }

    // ── registration windows

    /** @return Window|null */
    public function window(string $termId): ?array
    {
        $r = TenantDB::table('university_registration_window')->where('term_id', $termId)->first();

        return $r === null ? null : [
            'termId' => $termId, 'opensAt' => CarbonImmutable::parse((string) $r->opens_at, 'UTC'), 'closesAt' => CarbonImmutable::parse((string) $r->closes_at, 'UTC'),
            'withdrawUntil' => CarbonImmutable::parse((string) $r->withdraw_until, 'UTC'),
        ];
    }

    /** @return list<array{id: string, name: array<string, string>, startsOn: string, endsOn: string}> the terms a student can choose from */
    public function terms(): array
    {
        return array_map(static fn (TermInfo $t): array => [
            'id' => $t->id, 'name' => $t->name, 'startsOn' => $t->startsOn->toDateString(), 'endsOn' => $t->endsOn->toDateString(),
        ], $this->academic->currentTerms());
    }

    /** @return Window */
    public function saveWindow(string $termId, CarbonImmutable $opensAt, CarbonImmutable $closesAt, CarbonImmutable $withdrawUntil): array
    {
        if ($this->academic->term($termId) === null) {
            throw new NotFoundProblem('Term', $termId);
        }
        if (! $closesAt->greaterThan($opensAt) || $withdrawUntil->lessThan($closesAt)) {
            throw new DomainProblem('invalid-dates', 'The window must open, close, then end withdrawal, in that order');
        }
        TenantDB::transaction(function () use ($termId, $opensAt, $closesAt, $withdrawUntil): void {
            TenantDB::upsert('university_registration_window', [
                'term_id' => $termId, 'opens_at' => Instant::toDb($opensAt), 'closes_at' => Instant::toDb($closesAt), 'withdraw_until' => Instant::toDb($withdrawUntil),
            ], ['tenant_id', 'term_id'], ['opens_at', 'closes_at', 'withdraw_until']);
            $this->audit->record('university.window.update', 'Term', $termId,
                after: ['opensAt' => Instant::toJson($opensAt), 'closesAt' => Instant::toJson($closesAt), 'withdrawUntil' => Instant::toJson($withdrawUntil)]);
        });

        return $this->window($termId) ?? throw new NotFoundProblem('RegistrationWindow', $termId);
    }

    /**
     * @param  Window  $w
     * @return array{termId: string, opensAt: string, closesAt: string, withdrawUntil: string}
     */
    public static function windowJson(array $w): array
    {
        return ['termId' => $w['termId'], 'opensAt' => Instant::toJson($w['opensAt']), 'closesAt' => Instant::toJson($w['closesAt']), 'withdrawUntil' => Instant::toJson($w['withdrawUntil'])];
    }

    /**
     * @param  Course  $c
     * @return array<string, mixed>
     */
    public static function courseJson(array $c): array
    {
        return [...$c, 'creditHours' => Dec::json($c['creditHours'])];
    }

    /**
     * @param  Section  $s
     * @return array<string, mixed>
     */
    public static function sectionJson(array $s): array
    {
        return [...$s, 'creditHours' => Dec::json($s['creditHours'])];
    }

    /** @return array<string, string|null> */
    public static function text(mixed $stored): array
    {
        $t = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($t) ? array_map(static fn (mixed $v): ?string => is_string($v) ? $v : null, $t) : ['ar' => ''];
    }

    private function checkPrerequisite(string $code, Prerequisite $p): void
    {
        $all = [];
        foreach (TenantDB::table('university_course')->get(['code', 'prerequisite'])->all() as $r) {
            $all[(string) $r->code] = $r->prerequisite === null ? null : json_decode((string) $r->prerequisite, true);
        }
        foreach ($p->courses() as $c) {
            if (! array_key_exists($c, $all) && $c !== $code) {
                throw new DomainProblem('unknown-course', "There is no course {$c}");
            }
        }
        $rules = $this->rules();
        $seen = [];
        $queue = $p->courses();
        while ($queue !== []) {
            $c = array_shift($queue);
            if ($c === $code) {
                throw new DomainProblem('prerequisite-cycle', "The prerequisites of {$code} lead back to it");
            }
            if (! isset($seen[$c])) {
                $seen[$c] = true;
                if (($all[$c] ?? null) !== null) {
                    array_push($queue, ...Prerequisite::parse($all[$c], $rules)->courses());
                }
            }
        }
    }

    /**
     * @param  Meeting  $a
     * @param  Meeting  $b
     */
    private static function overlap(array $a, array $b): bool
    {
        return $a['dayOfWeek'] === $b['dayOfWeek'] && $a['startsAt'] < $b['endsAt'] && $b['startsAt'] < $a['endsAt'];
    }

    /** @return Course */
    private static function course(stdClass $r): array
    {
        $pre = $r->prerequisite === null ? null : json_decode((string) $r->prerequisite, true);

        return [
            'id' => (string) $r->id, 'departmentNodeId' => (string) $r->department_node_id, 'code' => (string) $r->code, 'title' => self::text($r->title),
            'creditHours' => Dec::of((string) $r->credit_hours), 'prerequisite' => is_array($pre) ? $pre : null,
        ];
    }
}
