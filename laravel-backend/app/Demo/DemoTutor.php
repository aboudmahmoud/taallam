<?php

declare(strict_types=1);

namespace App\Demo;

use Carbon\CarbonImmutable;

/** A private tutor who works alone: the owner is the only teacher, with groups by grade, a weekly quiz and monthly fees. */
final class DemoTutor extends DemoPlace
{
    use DemoFees;

    public const string PHONE = '+201000000400';

    /** @var array<string, array{0: string, 1: string, 2: string, 3: list<int>, 4: int}> code => grade, name, name, week days, students */
    private const array GROUPS = [
        'G10-SAT' => ['G10', 'أولى ثانوي — السبت والثلاثاء', 'Grade 10 — Sat & Tue', [6, 2], 22],
        'G11-SUN' => ['G11', 'ثانية ثانوي — الأحد والأربعاء', 'Grade 11 — Sun & Wed', [7, 3], 20],
        'G11-MON' => ['G11', 'ثانية ثانوي — الاثنين والخميس', 'Grade 11 — Mon & Thu', [1, 4], 18],
        'G12-SAT' => ['G12', 'ثالثة ثانوي — السبت والثلاثاء', 'Grade 12 — Sat & Tue', [6, 2], 25],
        'G12-SUN' => ['G12', 'ثالثة ثانوي — الأحد والأربعاء', 'Grade 12 — Sun & Wed', [7, 3], 24],
    ];

    /** Only Friday is off. */
    protected function open(CarbonImmutable $day): bool
    {
        return $day->dayOfWeekIso !== 5;
    }

    public function fill(): void
    {
        $this->clock($this->yearStart->max($this->today->subDays(200)), '10:00');
        $me = $this->staff('أ. محمود حلمي', 'Mr Mahmoud Helmy', self::PHONE, 'مدرس رياضيات', 'teacher', ['MATH']);
        $wanted = $this->small ? array_slice(self::GROUPS, 0, 1, true) : self::GROUPS;
        foreach ($wanted as $code => [$grade, $ar, $en]) {
            $this->send('/classes', ['gradeNodeId' => $this->nodes[$grade], 'academicYearId' => $this->year, 'code' => $code, 'name' => self::name($ar, $en), 'capacity' => 30, 'homeroomTeacherId' => $me]);
        }
        $this->reload();
        $this->part('groups and students', function () use ($wanted, $me): void {
            foreach ($wanted as $code => [$grade, , , , $size]) {
                $g = new DemoGroup($code, $this->classes[$code]);
                $this->enrollMany($g, $this->small ? 6 : $size, 6 + (int) substr($grade, 1) - 1);
                $this->teach($g, ['MATH' => ['staff' => $me, 'quality' => 3.0]]);
            }
            $first = $this->groups['G10-SAT']->pupils;
            $this->studentPhone($first[0]->id, '+201000000421');
            $this->studentPhone($first[1]->id, '+201000000422');
        });
        $this->part('monthly fees', function (): void {
            $months = [];
            for ($m = $this->start->startOfMonth(); count($months) < 4; $m = $m->addMonth()) {
                $months[] = [$m->addDays(4)->max($this->start), 25];
            }
            foreach (['G10' => 120_000, 'G11' => 140_000, 'G12' => 160_000] as $grade => $fee) {
                $groups = array_values(array_filter($this->groups, static fn (DemoGroup $g): bool => str_starts_with($g->code, $grade)));
                if ($groups !== []) {
                    $this->charge($grade, $groups, 'اشتراك الترم', 'Term subscription', ['SESSION' => $fee, 'BOOKLET' => 20_000], 'أربع دفعات شهرية', 'Four monthly payments', $months);
                }
            }
        });
        $shift = null;
        $this->live(function (CarbonImmutable $day) use (&$shift): void {
            $this->clock($day, '16:00');
            $shift ??= $this->send('/cashier-shifts', ['branchId' => $this->branch, 'openingFloat' => self::money(0)])->id();
            foreach ($this->groups as $g) {
                [, , , $days] = self::GROUPS[$g->code];
                if (! in_array($day->dayOfWeekIso, $days, true)) {
                    continue;
                }
                $this->register($g, $day);
                // The second lesson of the week begins with a quiz.
                if ($day->dayOfWeekIso === $days[1]) {
                    $n = intdiv((int) $this->start->diffInDays($day), 7) + 1;
                    $this->test($g, 'MATH', $n % 4 === 0 ? 'MONTHLY' : 'QUIZ', $n % 4 === 0 ? "امتحان شامل {$n}" : "اختبار الأسبوع {$n}", $n % 4 === 0 ? "Full test {$n}" : "Week {$n} quiz", $day, $n % 4 === 0 ? 50 : 20);
                }
            }
            $this->collect($this->owner(), $day, $shift);
        });
        $this->part('messages and homework', function () use ($me): void {
            $g = $this->groups['G10-SAT'];
            $this->api->post($this->asStaff($me), '/homework', [
                'teachingAssignmentId' => $g->teaching['MATH']['assignment'], 'title' => self::name('ورقة عمل: المعادلات التربيعية', 'Worksheet: quadratic equations'),
                'body' => self::doc("حل المسائل من ١ إلى ٨.\nمثال: \$x^2 - 5x + 6 = 0\$"), 'dueAt' => self::iso($this->now->addDays(3)), 'maxMarks' => 10,
                'latePolicy' => 'ACCEPT_WITH_PENALTY', 'latePenaltyPctPerDay' => 10,
            ]);
            $this->send('/announcements', ['title' => self::name('مراجعة نصف العام', 'Midyear revision'), 'body' => self::name('مراجعة شاملة يوم الجمعة الساعة الرابعة عصرًا.', 'Full revision on Friday at 4 pm.'),
                'audience' => ['roles' => ['parent', 'student']], 'channels' => ['IN_APP'], 'critical' => false]);
        });
    }
}
