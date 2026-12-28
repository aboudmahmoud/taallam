<?php

declare(strict_types=1);

namespace App\Demo;

use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** A tutoring centre: six teachers, a group of every subject in three grades, and single lessons anyone can book. */
final class DemoCenter extends DemoPlace
{
    use DemoFees;

    /** @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: float}> subject => teacher, name, phone, title, how good */
    private const array TEACHERS = [
        'MATH' => ['حسن عبد الله', 'Hassan Abdallah', '+201000000201', 'معلم رياضيات', 5.0],
        'EN' => ['ريم فتحي', 'Reem Fathy', '+201000000202', 'معلمة لغة إنجليزية', 2.0],
        'AR' => ['سعاد مراد', 'Soad Mourad', '+201000000204', 'معلمة لغة عربية', 0.0],
        'PHY' => ['عمرو نجيب', 'Amr Naguib', '+201000000205', 'معلم فيزياء', -7.0],
        'CHEM' => ['نهى شوقي', 'Noha Shawky', '+201000000206', 'معلمة كيمياء', 3.0],
        'BIO' => ['طارق رشدي', 'Tarek Roshdy', '+201000000208', 'معلم أحياء', -3.0],
    ];

    /** @var array<string, array{0: string, 1: string, 2: list<string>, 3: int, 4: list<int>}> code => names, subjects, students, week days */
    private const array GROUPS = [
        'G9-1' => ['ثالثة إعدادي — مجموعة ١', 'Grade 9 — group 1', ['MATH', 'EN', 'AR'], 26, [6, 1, 3]],
        'G10-1' => ['أولى ثانوي — مجموعة ١', 'Grade 10 — group 1', ['MATH', 'PHY', 'CHEM', 'EN'], 24, [7, 2, 4]],
        'G11-1' => ['ثانية ثانوي علمي', 'Grade 11 — science', ['MATH', 'PHY', 'CHEM', 'BIO'], 22, [6, 1, 3]],
        'G12-1' => ['ثالثة ثانوي علمي — مجموعة ١', 'Grade 12 — science 1', ['MATH', 'PHY', 'CHEM', 'BIO', 'AR'], 28, [7, 2, 4]],
        'G12-2' => ['ثالثة ثانوي علمي — مجموعة ٢', 'Grade 12 — science 2', ['MATH', 'PHY', 'CHEM', 'BIO', 'AR'], 25, [6, 1, 3]],
    ];

    /** @var array<string, string> subject => staff id */
    private array $teachers = [];

    private string $desk = '';

    protected function open(CarbonImmutable $day): bool
    {
        return $day->dayOfWeekIso !== 5;
    }

    public function fill(): void
    {
        $this->clock($this->yearStart, '10:00');
        foreach (self::TEACHERS as $subject => [$ar, $en, $phone, $title]) {
            $this->teachers[$subject] = $this->staff($ar, $en, $phone, $title, 'teacher', [$subject]);
        }
        $this->desk = $this->staff('منال جابر', 'Manal Gaber', '+201000000209', 'سكرتارية وحسابات', 'accountant');
        $wanted = $this->small ? array_slice(self::GROUPS, 0, 1, true) : self::GROUPS;
        foreach ($wanted as $code => [$ar, $en]) {
            $this->send('/classes', ['gradeNodeId' => $this->nodes[explode('-', $code)[0]], 'academicYearId' => $this->year, 'code' => $code, 'name' => self::name($ar, $en), 'capacity' => 30]);
        }
        $this->reload();
        $this->part('groups and students', function () use ($wanted): void {
            foreach ($wanted as $code => [, , $subjects, $size]) {
                $g = new DemoGroup($code, $this->classes[$code]);
                if ($code === 'G9-1') {
                    $this->known($g);
                }
                $this->enrollMany($g, $this->small ? 6 : $size, 5 + (int) substr(explode('-', $code)[0], 1));
                $this->teach($g, array_combine($subjects, array_map(fn (string $s): array => ['staff' => $this->teachers[$s], 'quality' => self::TEACHERS[$s][4]], $subjects)));
            }
        });
        $this->part('fees', function (): void {
            foreach (['G9' => 180_000, 'G10' => 240_000, 'G11' => 260_000, 'G12' => 320_000] as $grade => $fee) {
                $groups = array_values(array_filter($this->groups, static fn (DemoGroup $g): bool => str_starts_with($g->code, "{$grade}-")));
                if ($groups !== []) {
                    $months = array_map(fn (int $i): array => [$this->start->addMonthsNoOverflow($i)->addDays(2), 25], range(0, 3));
                    $this->charge($grade, $groups, "اشتراك {$grade}", "{$grade} subscription", ['SESSION' => $fee, 'BOOKLET' => 25_000], 'أربع دفعات شهرية', 'Four monthly payments', $months);
                }
            }
        });
        $this->live(function (CarbonImmutable $day): void {
            $this->clock($day, '15:30');
            foreach ($this->teachers as $t) {
                if (mt_rand(1, 25) > 1) {
                    $this->send('/staff-attendance', ['staffId' => $t, 'direction' => 'IN']);
                }
            }
            $this->clock($day, '17:00');
            $week = intdiv((int) $this->start->diffInDays($day), 7) + 1;
            foreach ($this->groups as $g) {
                [, , , , $days] = self::GROUPS[$g->code];
                if (! in_array($day->dayOfWeekIso, $days, true)) {
                    continue;
                }
                $this->register($g, $day);
                foreach (array_keys($g->teaching) as $n => $subject) {
                    if ($days[$n % 3] === $day->dayOfWeekIso) {
                        $full = $week % 4 === 0;
                        $this->test($g, $subject, $full ? 'MONTHLY' : 'QUIZ', $full ? "امتحان الشهر — أسبوع {$week}" : "اختبار الأسبوع {$week}", $full ? "Monthly test — week {$week}" : "Week {$week} quiz", $day, $full ? 50 : 20);
                    }
                }
            }
            $this->collect($this->asStaff($this->desk), $day);
        });
        $this->part('lessons to book', function (): void {
            $this->bookable();
        });
    }

    /** People known from the school and the README. */
    private function known(DemoGroup $g): void
    {
        $layla = $this->student('ليلى طارق', 'Layla Tarek', $this->today->subYears(12), true, $g);
        $seif = $this->student('سيف أشرف', 'Seif Ashraf', $this->today->subYears(15), false, $g);
        $judy = $this->student('جودي ماجد', 'Judy Maged', $this->today->subYears(15)->subDays(50), true, $g);
        $this->studentPhone($layla, '+201000000021');
        $this->studentPhone($seif, '+201000000203');
        $this->guardian($judy, 'ماجد رمزي', 'Maged Ramzy', '+201000000207', 'FATHER');
        array_push($g->pupils, $this->pupil($layla, ability: 92.0, presence: 0.98), $this->pupil($seif, ability: 74.0, presence: 0.93), $this->pupil($judy, '+201000000207', 58.0, 0.82));
    }

    private function bookable(): void
    {
        $offer = fn (string $subject, string $ar, string $en, int $price, int $capacity): string => $this->send('/tutoring/offerings', [
            'branchId' => $this->branch, 'subjectId' => $this->subjects[$subject], 'gradeNodeId' => $this->nodes['G9'], 'teacherId' => $this->teachers[$subject], 'title' => self::name($ar, $en),
            'pricing' => 'PER_SESSION', 'price' => self::money($price), 'capacity' => $capacity, 'teacherSharePct' => 60, 'openToExternal' => true,
            'cancellationPolicy' => ['fullRefundHoursBefore' => 24, 'partialRefundHoursBefore' => 6, 'partialRefundPct' => 50],
        ])->id();
        $sessions = function (string $offering, int $day, string $time, int $weeks): array {
            $first = $this->at($this->today->addDays($day), $time);

            return array_map(static fn (DemoJson $s): string => $s->id(), $this->send("/tutoring/offerings/{$offering}/sessions", array_map(static fn (int $w): array => [
                'startsAt' => Instant::toJson($first->addWeeks($w)), 'endsAt' => Instant::toJson($first->addWeeks($w)->addMinutes(90)),
            ], range(0, $weeks - 1)))->items());
        };
        $maths = $sessions($offer('MATH', 'مراجعة رياضيات', 'Maths revision', 10_000, 20), 1, '17:00', 4);
        $english = $sessions($offer('EN', 'محادثة إنجليزية', 'English conversation', 15_000, 1), 2, '18:00', 3);
        $sessions($offer('PHY', 'حل مسائل فيزياء', 'Physics problems', 12_000, 15), 3, '19:00', 4);
        [$layla, $seif, $judy] = array_map(static fn (DemoPupil $p): string => $p->id, array_slice($this->groups['G9-1']->pupils, 0, 3));
        $book = fn (string $student, string $session): string => $this->send('/tutoring/bookings', ['sessionId' => $session, 'payAt' => 'CENTER', 'learnerId' => $student])->id();
        foreach (array_slice($this->groups['G9-1']->pupils, 1, 9) as $p) {
            $book($p->id, $maths[0]);
        }
        $book($layla, $maths[1]);
        $this->send('/tutoring/bookings/'.$book($judy, $maths[1]).'/cancel');
        $book($seif, $english[0]); // the only seat
        $book($judy, $english[0]); // waits for it
        $this->send("/tutoring/sessions/{$english[2]}/cancel", ['reason' => 'سفر المعلمة']);
    }
}
