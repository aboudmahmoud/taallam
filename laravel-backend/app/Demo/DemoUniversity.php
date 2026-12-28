<?php

declare(strict_types=1);

namespace App\Demo;

use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** A university: two first-year groups with weekly quizzes and the register, and courses by credit hours with registration. */
final class DemoUniversity extends DemoPlace
{
    use DemoFees;

    /** @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: float}> subject => teacher, name, phone, title, how good */
    private const array TEACHERS = [
        'PROG' => ['د. هالة منير', 'Dr Hala Mounir', '+201000000301', 'أستاذ مساعد', 4.0],
        'CALC' => ['د. عصام الدين فهمي', 'Dr Essam Fahmy', '+201000000302', 'أستاذ', -6.0],
        'STAT' => ['د. نجلاء رفعت', 'Dr Naglaa Refaat', '+201000000303', 'مدرس', 1.0],
        'ACCT' => ['د. شريف البنا', 'Dr Sherif El Banna', '+201000000304', 'أستاذ مساعد', 3.0],
        'ECON' => ['د. رانيا حافظ', 'Dr Rania Hafez', '+201000000305', 'مدرس', -2.0],
    ];

    private const array SUBJECTS = [
        'PROG' => ['مقدمة في البرمجة', 'Introduction to programming'], 'CALC' => ['تفاضل وتكامل', 'Calculus'], 'STAT' => ['إحصاء واحتمالات', 'Statistics'],
        'ACCT' => ['مبادئ المحاسبة', 'Principles of accounting'], 'ECON' => ['مبادئ الاقتصاد', 'Principles of economics'],
    ];

    /** @var array<string, array{0: string, 1: string, 2: string, 3: list<string>, 4: int}> code => department, names, subjects, students */
    private const array GROUPS = [
        'CS-1' => ['CS', 'علوم الحاسب — الفرقة الأولى', 'Computer Science — year 1', ['PROG', 'CALC', 'STAT'], 45],
        'ACC-1' => ['ACC', 'المحاسبة — الفرقة الأولى', 'Accounting — year 1', ['ACCT', 'ECON', 'STAT'], 50],
        'MGT-1' => ['MGT', 'إدارة الأعمال — الفرقة الأولى', 'Management — year 1', ['ACCT', 'ECON', 'STAT'], 40],
    ];

    /** @var array<string, string> */
    private array $teachers = [];

    public function fill(): void
    {
        $this->clock($this->yearStart, '10:00');
        foreach (self::SUBJECTS as $code => [$ar, $en]) {
            $this->send('/subjects', ['code' => $code, 'name' => self::name($ar, $en), 'category' => 'CORE', 'creditHours' => 3]);
        }
        $this->reload();
        $wanted = $this->small ? array_slice(self::GROUPS, 0, 1, true) : self::GROUPS;
        foreach ($wanted as $code => [$node, $ar, $en, $subjects]) {
            $this->put("/structure/nodes/{$this->nodes[$node]}/subjects", array_map(fn (string $s): array => ['subjectId' => $this->subjects[$s], 'weeklyPeriods' => 2], $subjects));
            $this->send('/classes', ['gradeNodeId' => $this->nodes[$node], 'academicYearId' => $this->year, 'code' => $code, 'name' => self::name($ar, $en), 'capacity' => 60]);
        }
        $this->reload();
        foreach (self::TEACHERS as $subject => [$ar, $en, $phone, $title]) {
            $this->teachers[$subject] = $this->staff($ar, $en, $phone, $title, 'teacher', [$subject]);
        }
        $desk = $this->staff('سمير لطفي', 'Samir Lotfy', '+201000000306', 'شؤون مالية', 'accountant');
        $this->part('groups and students', function () use ($wanted): void {
            foreach ($wanted as $code => [, , , $subjects, $size]) {
                $g = new DemoGroup($code, $this->classes[$code]);
                if ($code === 'CS-1') {
                    $this->known($g);
                }
                $this->enrollMany($g, $this->small ? 6 : $size, 18);
                $this->teach($g, array_combine($subjects, array_map(fn (string $s): array => ['staff' => $this->teachers[$s], 'quality' => self::TEACHERS[$s][4]], $subjects)));
            }
        });
        $this->part('fees', function () use ($wanted): void {
            $items = array_keys($this->get('/fee-items')->idsBy('code'));
            foreach ($wanted as $code => [$node]) {
                $this->charge($node, [$this->groups[$code]], 'مصروفات الفصل', 'Term fees', [$items[0] => 1_800_000], 'ثلاثة أقساط', 'Three installments',
                    [[$this->start->addDays(5), 40], [$this->start->addDays(50), 30], [$this->start->addDays(100), 30]]);
            }
        });
        $this->live(function (CarbonImmutable $day) use ($desk): void {
            $this->clock($day, '09:00');
            foreach ($this->teachers as $t) {
                if (mt_rand(1, 20) > 1) {
                    $this->send('/staff-attendance', ['staffId' => $t, 'direction' => 'IN']);
                }
            }
            foreach ($this->groups as $g) {
                $this->register($g, $day);
                $week = intdiv((int) $this->start->diffInDays($day), 7) + 1;
                foreach (array_keys($g->teaching) as $n => $subject) {
                    if ([7, 2, 4][$n] === $day->dayOfWeekIso) {
                        $mid = $week === 7;
                        $this->test($g, $subject, $mid ? 'MIDTERM' : 'QUIZ', $mid ? 'امتحان منتصف الفصل' : "اختبار الأسبوع {$week}", $mid ? 'Midterm exam' : "Week {$week} quiz", $day, $mid ? 40 : 10);
                    }
                }
            }
            $this->collect($this->asStaff($desk), $day);
        });
        $this->part('courses and registration', function (): void {
            $this->registration();
        });
        $this->part('library and events', function (): void {
            $nourhan = $this->groups['CS-1']->pupils[1]->id;
            foreach ([['Introduction to Algorithms', 'Cormen'], ['Clean Code', 'Martin'], ['Calculus', 'Stewart'], ['Principles of Economics', 'Mankiw']] as $i => [$title, $author]) {
                $this->send('/addons/library/items', ['title' => $title, 'authors' => [$author], 'language' => 'en', 'copies' => [['barcode' => 'U-'.($i * 2 + 1)], ['barcode' => 'U-'.($i * 2 + 2)]]]);
            }
            $this->send('/addons/library/loans', ['itemCopyBarcode' => 'U-1', 'borrowerId' => $nourhan, 'dueOn' => $this->today->addDays(14)->toDateString()]);
            $fair = $this->at($this->today->addDays(12), '11:00');
            $this->send('/addons/events', ['kind' => 'EVENT', 'title' => self::name('ملتقى التوظيف', 'Careers day'), 'startsAt' => Instant::toJson($fair), 'endsAt' => Instant::toJson($fair->addHours(5))]);
        });
    }

    private function known(DemoGroup $g): void
    {
        foreach ([['كريم سامي', 'Karim Samy', '+201000000307', 68.0, false], ['نورهان عصام', 'Nourhan Essam', '+201000000308', 91.0, true]] as [$ar, $en, $phone, $ability, $female]) {
            $id = $this->student($ar, $en, $this->today->subYears(19), $female, $g);
            $this->studentPhone($id, $phone);
            $g->pupils[] = $this->pupil($id, ability: $ability, presence: 0.95);
        }
    }

    private function registration(): void
    {
        $term = null;
        foreach ($this->get("/academic-years/{$this->year}/terms")->items() as $t) {
            if ($t->text('endsOn') >= $this->today->toDateString()) {
                $term ??= $t->id();
            }
        }
        $course = fn (string $node, string $code, string $ar, string $en, ?string $after = null): string => $this->send('/university/courses', [
            'departmentNodeId' => $this->nodes[$node], 'code' => $code, 'title' => self::name($ar, $en), 'creditHours' => 3, 'prerequisite' => $after === null ? null : ['course' => $after],
        ])->id();
        $section = fn (string $course, string $teacher, int $day, string $from, string $to, int $capacity): string => $this->send('/university/sections', [
            'courseId' => $course, 'termId' => $term, 'code' => '01', 'instructorId' => $this->teachers[$teacher], 'capacity' => $capacity, 'meetings' => [['dayOfWeek' => $day, 'startsAt' => $from, 'endsAt' => $to]],
        ])->id();
        $programming = $section($course('CS', 'CS101', 'مقدمة في البرمجة', 'Introduction to programming'), 'PROG', 1, '09:00', '10:30', 60);
        $section($course('CS', 'CS201', 'هياكل البيانات', 'Data structures', 'CS101'), 'PROG', 2, '09:00', '10:30', 40);
        $calculus = $section($course('MATH', 'MA101', 'تفاضل وتكامل ١', 'Calculus 1'), 'CALC', 3, '11:00', '12:30', 60);
        $statistics = $section($course('MATH', 'ST101', 'إحصاء ١', 'Statistics 1'), 'STAT', 7, '11:00', '12:30', 60);
        $ethics = $section($course('CS', 'HU110', 'أخلاقيات المهنة', 'Professional ethics'), 'ECON', 4, '13:00', '14:30', 1);
        $this->put("/university/registration-windows/{$term}", [
            'opensAt' => Instant::toJson($this->now->subMinute()), 'closesAt' => Instant::toJson($this->now->addDays(30)), 'withdrawUntil' => Instant::toJson($this->now->addDays(60)),
        ]);
        $register = fn (string $student, string $section): string => $this->api->post($this->asStudent($student), '/university/registrations', ['sectionId' => $section])->id();
        [$karim, $nourhan] = [$this->groups['CS-1']->pupils[0]->id, $this->groups['CS-1']->pupils[1]->id];
        $register($nourhan, $programming);
        $register($nourhan, $ethics); // the only seat
        $register($karim, $calculus);
        $register($karim, $ethics); // waiting
        $register($karim, $programming);
        $this->api->post($this->asStudent($nourhan), '/university/registrations/'.$register($nourhan, $calculus).'/drop');
        $grades = [['studentId' => $nourhan, 'letter' => 'A']];
        foreach (array_slice($this->groups['CS-1']->pupils, 2) as $p) {
            $register($p->id, $programming);
            $register($p->id, $statistics);
            $grades[] = ['studentId' => $p->id, 'letter' => match (true) {
                $p->ability >= 88 => 'A', $p->ability >= 78 => 'B', $p->ability >= 66 => 'C', $p->ability >= 52 => 'D', default => 'F',
            }];
        }
        $this->api->post($this->asStaff($this->teachers['PROG']), "/university/sections/{$programming}/grades", $grades);
    }
}
