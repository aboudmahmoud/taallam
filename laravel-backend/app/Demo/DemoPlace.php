<?php

declare(strict_types=1);

namespace App\Demo;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use Throwable;

/**
 * One demonstration institution. It is filled part by part: a part that fails is written down in {@see $problems} and the
 * rest goes on, so one broken corner never leaves the whole institution empty.
 */
abstract class DemoPlace
{
    /** @var list<string> */
    public array $problems = [];

    /** Midnight UTC of the institution's day, like every date of the API. */
    protected readonly CarbonImmutable $today;

    protected readonly string $branch;

    protected readonly string $year;

    protected readonly CarbonImmutable $yearStart;

    /** The first day of lessons. */
    protected readonly CarbonImmutable $start;

    /** @var array<string, string> */
    protected array $nodes = [];

    /** @var array<string, string> */
    protected array $classes = [];

    /** @var array<string, string> */
    protected array $subjects = [];

    /** @var array<string, string> */
    private array $roles = [];

    /** @var array<string, DemoGroup> */
    protected array $groups = [];

    /** @var array<string, string> phone => user id */
    private array $users = [];

    protected readonly DemoNames $names;

    private int $phone;

    /** @param Closure(string): void $say */
    public function __construct(
        protected readonly DemoApi $api,
        protected readonly string $code,
        private readonly string $ownerUser,
        protected readonly CarbonImmutable $now,
        protected readonly bool $small,
        private readonly Closure $say,
        int $phones,
    ) {
        mt_srand($phones);
        $this->today = CarbonImmutable::parse($this->now->setTimezone('Africa/Cairo')->toDateString(), 'UTC');
        $this->names = new DemoNames;
        $this->phone = $phones;
        $this->branch = $this->api->get($this->owner(), '/branches')->items()[0]->id();
        $years = array_values(array_filter($this->api->get($this->owner(), "/academic-years?branchId={$this->branch}")->items(), static fn (DemoJson $y): bool => $y->text('status') === 'ACTIVE'));
        $this->year = $years[0]->id();
        $this->yearStart = CarbonImmutable::parse($years[0]->text('startsOn'), 'UTC');
        // Two weeks to get ready, then lessons; a year that has only just begun starts at once.
        $ready = $this->yearStart->addDays(12);
        $this->start = $ready < $this->today->subDays(14) ? $ready : $this->yearStart->min($this->today);
        $this->reload();
        $this->roles = $this->api->get($this->owner(), '/roles')->idsBy('key');
    }

    abstract public function fill(): void;

    protected function owner(): string
    {
        return $this->api->token($this->code, $this->ownerUser);
    }

    /** Reads the structure again, after classes or subjects were added. */
    protected function reload(): void
    {
        $this->nodes = [];
        $this->flat($this->api->get($this->owner(), "/structure/nodes?branchId={$this->branch}")->items());
        $this->classes = $this->api->get($this->owner(), "/classes?academicYearId={$this->year}")->idsBy('code');
        $this->subjects = $this->api->get($this->owner(), '/subjects')->idsBy('code');
    }

    /** @param Closure(): void $work */
    protected function part(string $name, Closure $work): void
    {
        ($this->say)("  {$name}");
        try {
            $work();
            $this->api->deliver();
        } catch (Throwable $e) {
            $this->problems[] = "{$name}: {$e->getMessage()}";
            ($this->say)("  ! {$name}: {$e->getMessage()}");
        }
    }

    protected function say(string $line): void
    {
        ($this->say)($line);
    }

    // ── people ──

    protected function role(string $key): string
    {
        return $this->roles[$key];
    }

    /** @param list<string> $permissions */
    protected function newRole(string $key, string $ar, string $en, array $permissions): void
    {
        $this->roles[$key] = $this->send('/roles', ['key' => $key, 'name' => self::name($ar, $en), 'permissions' => $permissions])->id();
    }

    /** @param list<string> $subjects */
    protected function staff(string $ar, string $en, string $phone, string $title, string $role, array $subjects = []): string
    {
        $id = $this->send('/staff', [
            'branchId' => $this->branch, 'fullName' => self::name($ar, $en), 'phone' => $phone, 'jobTitle' => $title,
            'teachables' => array_map(fn (string $s): array => ['subjectId' => $this->subjects[$s]], $subjects),
        ])->id();
        $own = $role === 'teacher';
        $user = $this->staffUser($id);
        $this->send("/users/{$user}/role-assignments", ['roleId' => $this->role($role), 'scopeType' => $own ? 'ASSIGNMENTS' : 'BRANCH', 'scopeId' => $own ? $id : $this->branch]);

        return $id;
    }

    /** @var array<string, string> */
    private array $staffUsers = [];

    protected function staffUser(string $staff): string
    {
        return $this->staffUsers[$staff] ??= $this->api->get($this->owner(), "/staff/{$staff}")->text('userId');
    }

    protected function asStaff(string $staff): string
    {
        return $this->api->token($this->code, $this->staffUser($staff));
    }

    protected function student(string $ar, string $en, CarbonImmutable $birth, bool $female, ?DemoGroup $group, ?CarbonImmutable $on = null): string
    {
        $id = $this->send('/students', ['branchId' => $this->branch, 'fullName' => self::name($ar, $en), 'birthDate' => $birth->toDateString(), 'gender' => $female ? 'FEMALE' : 'MALE'])->id();
        if ($group !== null) {
            $this->send("/students/{$id}/enrollments", ['academicYearId' => $this->year, 'classSectionId' => $group->id, 'enrolledOn' => ($on ?? $this->yearStart)->toDateString()]);
        }

        return $id;
    }

    protected function guardian(string $student, string $ar, string $en, string $phone, string $relation): void
    {
        $this->send("/students/{$student}/guardians", ['guardian' => ['fullName' => self::name($ar, $en), 'phone' => $phone], 'relation' => $relation, 'isPrimary' => true]);
    }

    /** @var array<string, string> */
    private array $studentUsers = [];

    protected function studentUser(string $student): string
    {
        return $this->studentUsers[$student] ??= $this->api->get($this->owner(), "/students/{$student}")->text('userId');
    }

    protected function asStudent(string $student): string
    {
        return $this->api->token($this->code, $this->studentUser($student));
    }

    /** With a phone of their own they sign in from the student app. */
    protected function studentPhone(string $student, string $phone): void
    {
        $this->api->call('PATCH', '/users/'.$this->studentUser($student), $this->owner(), ['phone' => $phone]);
    }

    protected function asPhone(string $phone): string
    {
        if (! isset($this->users[$phone])) {
            foreach ($this->api->get($this->owner(), '/users?q='.ltrim($phone, '+'))->items() as $u) {
                if ($u->raw('phone') === $phone) {
                    $this->users[$phone] = $u->id();
                }
            }
        }

        return $this->api->token($this->code, $this->users[$phone]);
    }

    /**
     * Fills the group up to `$count` students with made-up people; one in six is a brother or sister of an earlier one, and
     * has the same parent.
     */
    protected function enrollMany(DemoGroup $group, int $count, int $age): void
    {
        while (count($group->pupils) < $count) {
            $sibling = $this->families !== [] && mt_rand(1, 6) === 1 ? $this->families[mt_rand(0, count($this->families) - 1)] : null;
            $child = $this->names->child($sibling['parent'] ?? null);
            $phone = $sibling['phone'] ?? $this->nextPhone();
            $id = $this->student($child['name']['ar'], $child['name']['en'], $this->today->subYears($age)->subDays(mt_rand(1, 330)), $child['female'], $group);
            $this->guardian($id, $child['parentName']['ar'], $child['parentName']['en'], $phone, 'FATHER');
            if ($sibling === null) {
                $this->families[] = ['parent' => $child['parent'], 'phone' => $phone];
            }
            $group->pupils[] = $this->pupil($id, $phone);
        }
    }

    /** @var list<array{parent: array{0: array{0: string, 1: string}, 1: array{0: string, 1: string}}, phone: string}> */
    private array $families = [];

    protected function nextPhone(): string
    {
        return '+20'.(++$this->phone);
    }

    /** A student like those of any class: most do well, some struggle, and a few are often away. */
    protected function pupil(string $id, ?string $guardian = null, ?float $ability = null, ?float $presence = null, float $trend = 0.0): DemoPupil
    {
        $subjects = [];
        foreach (array_keys($this->subjects) as $s) {
            $subjects[$s] = self::bell(0, 7);
        }

        return new DemoPupil(
            $id, $ability ?? max(35.0, min(97.0, self::bell(76, 12))), $trend !== 0.0 ? $trend : self::bell(1, 5),
            $presence ?? (mt_rand(1, 12) === 1 ? 0.78 : mt_rand(930, 995) / 1000), $subjects, $guardian,
        );
    }

    // ── a term of lessons ──

    /** @param array<string, array{staff: string, quality: float}> $teachers subject code => who teaches it in this group */
    protected function teach(DemoGroup $group, array $teachers): void
    {
        foreach ($teachers as $subject => $t) {
            $id = $this->send('/teaching-assignments', [
                'academicYearId' => $this->year, 'teacherId' => $t['staff'], 'subjectId' => $this->subjects[$subject], 'classSectionId' => $group->id,
                'validFrom' => $this->yearStart->toDateString(),
            ])->id();
            $group->teaching[$subject] = ['assignment' => $id, 'teacher' => $t['staff'], 'quality' => $t['quality']];
        }
        $this->groups[$group->code] = $group;
    }

    /** @return list<CarbonImmutable> the days the institution was open, oldest first, today included */
    protected function openDays(): array
    {
        $days = [];
        for ($d = $this->small ? $this->start->max($this->today->subDays(20)) : $this->start; $d <= $this->today; $d = $d->addDay()) {
            if ($this->open($d)) {
                $days[] = $d;
            }
        }

        return $days;
    }

    /** Friday and Saturday are the weekend. */
    protected function open(CarbonImmutable $day): bool
    {
        return ! in_array($day->dayOfWeekIso, [5, 6], true);
    }

    protected function nextOpenDay(CarbonImmutable $from): CarbonImmutable
    {
        while (! $this->open($from)) {
            $from = $from->addDay();
        }

        return $from;
    }

    /** An hour of a day at the institution. */
    protected function at(CarbonImmutable $day, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("{$day->toDateString()} {$time}", 'Africa/Cairo')->utc();
    }

    /** Moves the clock to an hour of the day, never past the real time. */
    protected function clock(CarbonImmutable $day, string $time): void
    {
        $this->api->at($this->at($day, $time)->min($this->now));
    }

    protected function present(): void
    {
        $this->api->at($this->now);
    }

    /**
     * Lives the days one after another: `$each` does what the day has besides, then the events are delivered.
     *
     * @param  Closure(CarbonImmutable, int): void  $each
     */
    protected function live(Closure $each): void
    {
        $month = '';
        foreach ($this->openDays() as $n => $day) {
            if ($month !== $day->format('Y-m')) {
                $this->say('  '.($month = $day->format('Y-m')));
            }
            try {
                $each($day, $n);
                $this->api->deliver();
            } catch (Throwable $e) {
                $this->problems[] = "{$day->toDateString()}: {$e->getMessage()}";
                $this->say("  ! {$day->toDateString()}: {$e->getMessage()}");
            }
        }
        $this->present();
    }

    /** The register of a group for a day. */
    protected function register(DemoGroup $group, CarbonImmutable $day, ?Closure $status = null): void
    {
        $records = [];
        foreach ($group->pupils as $p) {
            $s = $status === null ? null : $status($p, $day);
            if (! is_string($s)) {
                $away = mt_rand(0, 999) / 1000 >= $p->presence;
                $s = $away ? (mt_rand(1, 4) === 1 ? 'EXCUSED' : 'ABSENT') : (mt_rand(1, 28) === 1 ? 'LATE' : 'PRESENT');
            }
            $records[] = ['studentId' => $p->id, 'status' => $s, ...($s === 'LATE' ? ['minutesLate' => mt_rand(5, 25)] : [])];
        }
        $this->send('/attendance/sessions', ['classSectionId' => $group->id, 'onDate' => $day->toDateString(), 'mode' => 'DAILY', 'records' => $records]);
    }

    /** What a student gets on a day: their usual mark, the subject, the term's progress, the teacher and the luck of the day. */
    protected function mark(DemoPupil $p, string $subject, float $quality, CarbonImmutable $day, int $max): float|string
    {
        if (mt_rand(1, 60) === 1) {
            return mt_rand(1, 2) === 1 ? 'ABS' : 'EXC';
        }
        $progress = min(1.0, $this->start->diffInDays($day) / 120);
        $pct = $p->ability + ($p->subjects[$subject] ?? 0.0) + $p->trend * $progress + $quality + self::bell(0, 6);

        return round(max(8.0, min(100.0, $pct)) / 100 * $max * 2) / 2;
    }

    /**
     * A test of the group: written and marked by its teacher, checked and published by the management.
     *
     * @param  array<string, float|string>  $given  marks already decided, by student
     */
    protected function test(DemoGroup $group, string $subject, string $category, string $ar, string $en, CarbonImmutable $day, int $max, array $given = []): string
    {
        $t = $group->teaching[$subject];
        $teacher = $this->asStaff($t['teacher']);
        $id = $this->api->post($teacher, '/assessments', [
            'teachingAssignmentId' => $t['assignment'], 'categoryKey' => $category, 'gradingPeriodId' => $this->period($day), 'title' => self::name($ar, $en),
            'heldOn' => $day->toDateString(), 'maxMarks' => $max,
        ])->id();
        $marks = [];
        foreach ($group->pupils as $p) {
            $m = $given[$p->id] ?? $this->mark($p, $subject, $t['quality'], $day, $max);
            $marks[] = ['studentId' => $p->id, ...(is_string($m) ? ['special' => $m] : ['value' => $m])];
        }
        $this->enter($teacher, $id, $marks);
        $this->publish($teacher, $id);

        return $id;
    }

    /** @param list<array<string, mixed>> $marks */
    protected function enter(string $teacher, string $assessment, array $marks): void
    {
        $etag = $this->api->get($teacher, "/assessments/{$assessment}/marks")->text('etag');
        $this->api->call('PUT', "/assessments/{$assessment}/marks", $teacher, $marks, ['If-Match' => $etag]);
    }

    protected function publish(string $teacher, string $assessment): void
    {
        $this->api->post($teacher, "/assessments/{$assessment}/workflow", ['action' => 'SUBMIT']);
        $this->send("/assessments/{$assessment}/workflow", ['action' => 'APPROVE']);
        $this->send("/assessments/{$assessment}/workflow", ['action' => 'PUBLISH']);
    }

    /** @var list<DemoJson>|null */
    private ?array $periods = null;

    /** The month of marks the day is in. */
    protected function period(CarbonImmutable $day): string
    {
        $this->periods ??= array_values(array_filter($this->api->get($this->owner(), "/academic-years/{$this->year}/grading-periods")->items(), static fn (DemoJson $p): bool => $p->text('kind') === 'MONTH'));
        $date = $day->toDateString();
        foreach ($this->periods as $p) {
            if ($p->text('startsOn') <= $date && $p->text('endsOn') >= $date) {
                return $p->id();
            }
        }

        return $this->periods[0]->id();
    }

    // ── the API ──

    /**
     * A POST by the owner.
     *
     * @param  array<array-key, mixed>  $body
     * @param  array<string, string>  $headers
     */
    protected function send(string $path, array $body = [], array $headers = []): DemoJson
    {
        return $this->api->post($this->owner(), $path, $body, $headers);
    }

    protected function get(string $path): DemoJson
    {
        return $this->api->get($this->owner(), $path);
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, string>  $headers
     */
    protected function put(string $path, array $body, array $headers = [], ?string $as = null): DemoJson
    {
        return $this->api->call('PUT', $path, $as ?? $this->owner(), $body, $headers);
    }

    /** @return array<string, string> */
    protected static function version(DemoJson $of): array
    {
        return ['If-Match' => '"'.$of->int('version').'"'];
    }

    /** Conversations are filled in at any hour of the day: the hours the institution chose are lifted meanwhile and put back. */
    protected function anyHourChat(Closure $work): void
    {
        /** @var array<string, mixed> $policy */
        $policy = $this->get('/chat/policy')->raw();
        $save = fn (array $body): DemoJson => $this->put('/chat/policy', $body, self::version($this->get('/chat/policy')));
        $open = $policy;
        unset($open['quietHours']);
        $rules = is_array($policy['rules'] ?? null) ? $policy['rules'] : [];
        $open['rules'] = array_map(static fn (mixed $r): array => array_diff_key((array) $r, ['fromTime' => 0, 'toTime' => 0]), $rules);
        $save($open);
        try {
            $work();
        } finally {
            $save($policy);
        }
    }

    protected function message(string $token, string $conversation, string $words): string
    {
        return $this->api->post($token, "/conversations/{$conversation}/messages", ['clientMsgId' => (string) Str::uuid(), 'body' => $words])->id();
    }

    protected function direct(string $token, string $otherUser): string
    {
        return $this->api->post($token, '/conversations', ['kind' => 'DIRECT', 'memberIds' => [$otherUser]])->id();
    }

    // ── values ──

    /** @return array{ar: string, en: string} */
    protected static function name(string $ar, string $en): array
    {
        return ['ar' => $ar, 'en' => $en];
    }

    /** @return array{amountMinor: int, currency: string} */
    protected static function money(int $minor): array
    {
        return ['amountMinor' => $minor, 'currency' => 'EGP'];
    }

    protected static function iso(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Text as the editor stores it: one paragraph a line, and `$…$` is an equation.
     *
     * @return array<string, mixed>
     */
    protected static function doc(string $text): array
    {
        return ['type' => 'doc', 'content' => array_map(static function (string $line): array {
            $content = [];
            foreach (explode('$', $line) as $i => $part) {
                if ($part !== '') {
                    $content[] = $i % 2 === 1 ? ['type' => 'mathInline', 'attrs' => ['latex' => $part]] : ['type' => 'text', 'text' => $part];
                }
            }

            return ['type' => 'paragraph', 'content' => $content];
        }, explode("\n", $text))];
    }

    /** A number around `$mean`, most often close to it. */
    protected static function bell(float $mean, float $spread): float
    {
        $sum = 0.0;
        for ($i = 0; $i < 6; $i++) {
            $sum += mt_rand(-1000, 1000) / 1000;
        }

        return $mean + $sum / 1.41 * $spread;
    }

    /** @param list<DemoJson> $nodes */
    private function flat(array $nodes): void
    {
        foreach ($nodes as $n) {
            $this->nodes[$n->text('code')] = $n->id();
            $this->flat($n->items('children'));
        }
    }
}
