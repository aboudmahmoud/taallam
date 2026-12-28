<?php

declare(strict_types=1);

namespace App\Demo;

use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/**
 * The demonstration school: 24 classes of twelve grades with a full term of registers, weekly tests, homework and fees.
 * Class G7-A has the people of the README and everything the school does besides ({@see DemoSchoolLife}).
 */
final class DemoSchool extends DemoPlace
{
    use DemoFees;
    use DemoSchoolLife;

    private const array TAUGHT = [
        'AR' => ['معلم لغة عربية', 'Arabic'], 'EN' => ['معلم لغة إنجليزية', 'English'], 'MATH' => ['معلم رياضيات', 'Maths'],
        'SCI' => ['معلم علوم', 'Science'], 'SOC' => ['معلم دراسات اجتماعية', 'Social studies'], 'ICT' => ['معلم حاسب آلي', 'ICT'],
    ];

    /** Lessons a teacher of these grades shares among six classes. */
    private const array BANDS = [['G1', 'G2', 'G3'], ['G4', 'G5', 'G6'], ['G7', 'G8', 'G9'], ['G10', 'G11', 'G12']];

    /** Classes whose homework is handed in online. */
    private const array ONLINE = ['G7-A', 'G7-B', 'G8-A', 'G9-A'];

    private string $ahmed;

    private string $mona;

    private string $karim;

    private string $driver;

    private string $accountant;

    private string $registrar;

    private string $manager;

    private string $layla;

    private string $omar;

    private string $youssef;

    private string $mariam;

    private string $adam;

    private string $farida;

    /** @var array<string, array{0: string, 1: float}> "subject band" => staff id, how good */
    private array $teachers = [];

    public function fill(): void
    {
        $this->clock($this->yearStart, '10:00');
        $this->people(); // everything else needs them
        $this->part('timetable', $this->timetable(...));
        $this->part('fees', $this->fees(...));
        $this->part('syllabus, plan and content', $this->curriculum(...));
        $this->term();
        foreach ($this->besides() as $name => $work) {
            $this->part($name, $work);
        }
    }

    private function people(): void
    {
        $this->say('  people');
        $this->ahmed = $this->staff('أحمد فؤاد', 'Ahmed Fouad', '+201000000001', 'معلم رياضيات', 'teacher', ['MATH']);
        $this->mona = $this->staff('منى صلاح', 'Mona Salah', '+201000000002', 'معلمة لغة عربية', 'teacher', ['AR']);
        // A teacher whose own son is at the school: one phone, two roles.
        $this->karim = $this->staff('كريم عادل', 'Karim Adel', '+201000000008', 'معلم علوم', 'teacher', ['SCI', 'MATH']);
        $this->accountant = $this->staff('هدى كمال', 'Hoda Kamal', '+201000000003', 'محاسبة', 'accountant');
        $this->registrar = $this->staff('سامح نبيل', 'Sameh Nabil', '+201000000004', 'شؤون الطلاب', 'registrar');
        $this->manager = $this->staff('نادية حسن', 'Nadia Hassan', '+201000000005', 'مديرة الفرع', 'branch-manager');
        $this->newRole('bus-driver', 'سائق', 'Bus driver', ['addons:transport:view', 'addons:transport:drive']);
        $this->driver = $this->staff('سعيد مرسي', 'Saeed Morsi', '+201000000006', 'سائق', 'bus-driver');
        $n = 50;
        foreach (self::TAUGHT as $subject => [$title]) {
            foreach (array_keys(self::BANDS) as $band) {
                $known = $band === 2 ? ['MATH' => $this->ahmed, 'AR' => $this->mona, 'SCI' => $this->karim][$subject] ?? null : null;
                if ($known === null && $this->small && $band !== 2) {
                    continue;
                }
                $id = $known;
                if ($id === null) {
                    $person = $this->names->child();
                    $title = $person['female'] ? 'معلمة'.mb_substr($title, 4) : $title;
                    $id = $this->staff($person['name']['ar'], $person['name']['en'], '+2010000000'.$n++, $title, 'teacher', [$subject]);
                }
                $this->teachers["{$subject} {$band}"] = [$id, $id === $this->ahmed ? 5.0 : self::bell(0, 5)];
            }
        }

        $born = $this->today->subYears(12);
        foreach (self::BANDS as $band => $grades) {
            foreach ($grades as $grade) {
                foreach (['A', 'B'] as $letter) {
                    $code = "{$grade}-{$letter}";
                    if ($this->small && ! in_array($code, ['G7-A', 'G7-B'], true)) {
                        continue;
                    }
                    $g = new DemoGroup($code, $this->classes[$code]);
                    if ($code === 'G7-A') {
                        $this->known($g, $born);
                    } elseif ($code === 'G4-A') {
                        $this->omar = $this->student('عمر طارق', 'Omar Tarek', $born->addYears(3), false, $g);
                        $g->pupils[] = $this->pupil($this->omar, '+201000000007', 81.0, 0.96);
                    }
                    $this->enrollMany($g, $this->small ? 8 : 22 + mt_rand(0, 5), 5 + (int) substr($grade, 1));
                    $this->teach($g, array_map(static fn (array $t): array => ['staff' => $t[0], 'quality' => $t[1]], array_combine(
                        array_keys(self::TAUGHT), array_map(fn (string $s): array => $this->teachers["{$s} {$band}"], array_keys(self::TAUGHT)),
                    )));
                    $this->api->deliver();
                }
            }
        }
        if ($this->small) {
            $this->omar = $this->student('عمر طارق', 'Omar Tarek', $born->addYears(3), false, new DemoGroup('G4-A', $this->classes['G4-A']));
        }
        foreach ([$this->layla, $this->omar] as $child) {
            $this->guardian($child, 'طارق محمود', 'Tarek Mahmoud', '+201000000007', 'FATHER');
        }
        $this->guardian($this->youssef, 'هاني شوقي', 'Hany Shawky', '+201000000009', 'FATHER');
        $this->guardian($this->mariam, 'سلوى فهمي', 'Salwa Fahmy', '+201000000010', 'MOTHER');
        $this->guardian($this->farida, 'خالد عزت', 'Khaled Ezzat', '+201000000011', 'OTHER');
        $this->guardian($this->adam, 'كريم عادل', 'Karim Adel', '+201000000008', 'FATHER');
        $this->studentPhone($this->layla, '+201000000021');
        $this->studentPhone($this->youssef, '+201000000022');
        $this->studentPhone($this->mariam, '+201000000023');
        $this->api->deliver();
    }

    /** The five of class G7-A everyone meets first: strong, average, good, struggling and often away, and good. */
    private function known(DemoGroup $g, CarbonImmutable $born): void
    {
        $this->layla = $this->student('ليلى طارق', 'Layla Tarek', $born, true, $g);
        $this->youssef = $this->student('يوسف هاني', 'Youssef Hany', $born->subDays(20), false, $g);
        $this->mariam = $this->student('مريم عادل', 'Mariam Adel', $born->subDays(40), true, $g);
        $this->adam = $this->student('آدم كريم', 'Adam Karim', $born->subDays(60), false, $g);
        $this->farida = $this->student('فريدة خالد', 'Farida Khaled', $born->subDays(80), true, $g);
        array_push($g->pupils, $this->pupil($this->layla, '+201000000007', 94.0, 0.985, 3.0), $this->pupil($this->youssef, '+201000000009', 70.0, 0.93, 6.0),
            $this->pupil($this->mariam, '+201000000010', 84.0, 0.97, -4.0), $this->pupil($this->adam, '+201000000008', 48.0, 0.74, -6.0), $this->pupil($this->farida, '+201000000011', 80.0, 0.995, 2.0));
    }

    private string $mathOnSunday = '';

    /** Six lessons a day; at any hour each teacher is in one class. */
    private function timetable(): void
    {
        $room = $this->send('/rooms', ['branchId' => $this->branch, 'code' => 'R7', 'name' => self::name('فصل ٧', 'Room 7'), 'kind' => 'CLASSROOM', 'capacity' => 35])->id();
        $this->send('/rooms', ['branchId' => $this->branch, 'code' => 'LAB', 'name' => self::name('معمل العلوم', 'Science lab'), 'kind' => 'LAB', 'capacity' => 25]);
        $hours = [['08:00', '08:45'], ['08:50', '09:35'], ['09:40', '10:25'], ['10:50', '11:35'], ['11:40', '12:25'], ['12:30', '13:15']];
        $slots = [];
        foreach ([7, 1, 2, 3, 4] as $d) {
            foreach ($hours as $i => [$from, $to]) {
                $slots[] = ['dayOfWeek' => $d, 'periodNo' => $i + 1, 'startsAt' => $from, 'endsAt' => $to];
            }
        }
        $template = $this->send('/period-templates', ['branchId' => $this->branch, 'name' => self::name('اليوم الدراسي', 'School day'), 'slots' => $slots]);
        $table = $this->send('/timetables', ['branchId' => $this->branch, 'academicYearId' => $this->year, 'periodTemplateId' => $template->id(), 'effectiveFrom' => $this->yearStart->toDateString()])->id();
        $subjects = array_keys(self::TAUGHT);
        foreach ($template->items('slots') as $k => $slot) {
            foreach (array_values($this->groups) as $c => $g) {
                $subject = $subjects[($k + $c + intdiv($k, 6)) % 6];
                $entry = $this->send("/timetables/{$table}/entries", [
                    'periodSlotId' => $slot->id(), 'classSectionId' => $g->id, 'subjectId' => $this->subjects[$subject], 'teacherId' => $g->teaching[$subject]['teacher'],
                    ...($g->code === 'G7-A' ? ['roomId' => $room] : []),
                ])->id();
                if ($g->code === 'G7-A' && $slot->int('dayOfWeek') === 7 && $subject === 'MATH' && $this->mathOnSunday === '') {
                    $this->mathOnSunday = $entry;
                }
            }
        }
        $this->send("/timetables/{$table}/publish");
    }

    private function fees(): void
    {
        $due = [[$this->start->addDays(3), 30], [$this->start->addDays(48), 25], [$this->start->addDays(125), 25], [$this->start->addDays(185), 20]];
        foreach (self::BANDS as $band => $grades) {
            foreach ($grades as $grade) {
                $groups = array_values(array_filter($this->groups, static fn (DemoGroup $g): bool => str_starts_with($g->code, "{$grade}-")));
                if ($groups !== []) {
                    $this->charge($grade, $groups, "مصروفات {$grade}", "{$grade} fees", ['TUITION' => 2_000_000 + $band * 500_000, 'BOOKS' => 150_000 + $band * 25_000], 'أربعة أقساط', 'Four installments', $due);
                }
            }
        }
        $repairs = $this->send('/expense-categories', ['name' => self::name('صيانة', 'Maintenance')])->id();
        $supplies = $this->send('/expense-categories', ['name' => self::name('أدوات مكتبية', 'Stationery')])->id();
        $power = $this->send('/expense-categories', ['name' => self::name('كهرباء ومياه', 'Utilities')])->id();
        $this->expenses = [[$repairs, 'صيانة الفصول', 90_000], [$supplies, 'أوراق وأقلام', 35_000], [$power, 'فاتورة الكهرباء', 260_000]];
    }

    /** @var list<array{0: string, 1: string, 2: int}> category, what for, piastres a month */
    private array $expenses = [];

    /** The term, day by day. */
    private function term(): void
    {
        $this->live(function (CarbonImmutable $day, int $n): void {
            $this->clock($day, '07:45');
            $away = fn (string $staff): bool => mt_rand(1, $staff === $this->karim ? 12 : 30) === 1;
            foreach ($this->staffOfSchool() as $t) {
                if (! $away($t)) {
                    $this->clock($day, mt_rand(1, 14) === 1 ? '08:25' : '07:45');
                    $this->send('/staff-attendance', ['staffId' => $t, 'direction' => 'IN']);
                }
            }
            $this->clock($day, '08:30');
            foreach ($this->groups as $g) {
                $this->register($g, $day);
            }
            $week = intdiv((int) $this->start->diffInDays($day), 7) + 1;
            $this->clock($day, '13:00');
            foreach (array_values($this->groups) as $c => $g) {
                foreach (array_keys($g->teaching) as $s => $subject) {
                    // Every subject has a test a week, each on its own day.
                    if ([7, 1, 2, 3, 4][($s + $c) % 5] === $day->dayOfWeekIso) {
                        [$kind, $ar, $en, $max] = $week % 4 === 0 ? ['MONTHLY', "اختبار الشهر — أسبوع {$week}", "Monthly test — week {$week}", 20] : ['CLASSWORK', "اختبار الأسبوع {$week}", "Week {$week} test", 10];
                        $this->test($g, $subject, $kind, $ar, $en, $day, $max);
                    }
                }
            }
            if (in_array($day->dayOfWeekIso, [7, 2], true)) {
                foreach (self::ONLINE as $c => $code) {
                    if (isset($this->groups[$code])) {
                        $this->homeworkOf($this->groups[$code], array_keys(self::TAUGHT)[($n + $c) % 6], $day);
                    }
                }
            }
            $this->clock($day, '13:30');
            $this->collect($this->asStaff($this->accountant), $day);
            if ($day->day <= 7 && $day->dayOfWeekIso === 1) {
                foreach ($this->expenses as [$category, $what, $amount]) {
                    $id = $this->api->post($this->asStaff($this->accountant), '/expenses', [
                        'branchId' => $this->branch, 'categoryId' => $category, 'amount' => self::money($amount + mt_rand(-20, 20) * 500), 'spentOn' => $day->toDateString(), 'description' => $what,
                    ])->id();
                    $this->send("/expenses/{$id}/review", ['decision' => 'APPROVE']);
                }
            }
        });
    }

    /** @return list<string> */
    private function staffOfSchool(): array
    {
        return array_values(array_unique([...array_column($this->teachers, 0), $this->accountant, $this->registrar, $this->manager]));
    }

    /** A homework given today, due in three days, handed in by most and marked by the teacher: those of the last days are still open. */
    private function homeworkOf(DemoGroup $g, string $subject, CarbonImmutable $day): void
    {
        $t = $g->teaching[$subject];
        $due = $this->at($day->addDays(3), '20:00');
        $teacher = $this->asStaff($t['teacher']);
        $id = $this->api->post($teacher, '/homework', [
            'teachingAssignmentId' => $t['assignment'], 'title' => self::name('واجب '.$day->format('d/m'), 'Homework '.$day->format('d/m')), 'dueAt' => Instant::toJson($due), 'maxMarks' => 10,
            'latePolicy' => 'ACCEPT_WITH_PENALTY', 'latePenaltyPctPerDay' => 10,
        ])->id();
        foreach ($g->pupils as $p) {
            if (mt_rand(0, 99) >= $p->ability * 0.6 + 38) {
                continue;
            }
            $this->clock($day, '18:00');
            $handed = $this->api->post($this->asStudent($p->id), "/homework/{$id}/submissions", ['text' => 'حل الواجب'])->id();
            if ($day < $this->today->subDays(4)) {
                $m = $this->mark($p, $subject, $t['quality'], $day, 10);
                $this->clock($day, '19:00');
                $this->api->post($teacher, "/submissions/{$handed}/grade", ['marks' => is_string($m) ? 6 : $m]);
            }
        }
    }
}
