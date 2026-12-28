<?php

declare(strict_types=1);

namespace App\Demo;

use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** A nursery: three rooms, the register and a report for every child of every day, milestones, pick-up and incidents. */
final class DemoNursery extends DemoPlace
{
    use DemoFees;

    /** @var array<string, array{0: string, 1: string, 2: string, 3: int, 4: int}> class => teacher, name, phone, children, age in months */
    private const array ROOMS = [
        'TODDLER-1' => ['منى رأفت', 'Mona Raafat', '+201000000101', 13, 22],
        'BABY-1' => ['هناء سالم', 'Hanaa Salem', '+201000000102', 9, 10],
        'PRESCHOOL-1' => ['ولاء حمدي', 'Walaa Hamdy', '+201000000103', 15, 38],
    ];

    /** @var array<string, string> class => staff id */
    private array $teachers = [];

    public function fill(): void
    {
        $this->clock($this->yearStart, '09:00');
        foreach (self::ROOMS as $code => [$ar, $en, $phone, $size, $months]) {
            $t = $this->teachers[$code] = $this->staff($ar, $en, $phone, 'معلمة', 'teacher');
            $class = $this->get("/classes/{$this->classes[$code]}");
            $this->put("/classes/{$this->classes[$code]}", [
                'gradeNodeId' => $this->nodes[explode('-', $code)[0]], 'academicYearId' => $this->year, 'code' => $code, 'name' => $class->raw('name'), 'capacity' => 15, 'homeroomTeacherId' => $t,
            ], self::version($class));
            $g = $this->groups[$code] = new DemoGroup($code, $this->classes[$code]);
            if ($code === 'TODDLER-1') {
                $this->known($g);
            }
            $this->children($g, $this->small ? 4 : $size, $months);
        }
        $this->part('fees', function (): void {
            $items = array_keys($this->get('/fee-items')->idsBy('code'));
            $months = array_map(fn (int $i): array => [$this->start->addMonthsNoOverflow($i), 25], range(0, 3));
            foreach (array_keys(self::ROOMS) as $code) {
                $node = explode('-', $code)[0];
                $this->charge($node, [$this->groups[$code]], 'اشتراك الحضانة', 'Nursery fees', [$items[0] => 900_000], 'أربع دفعات شهرية', 'Four monthly payments', $months);
            }
        });
        $reports = $this->small ? $this->today->subDays(3) : $this->today->subDays(30);
        $this->live(function (CarbonImmutable $day) use ($reports): void {
            $this->clock($day, '09:00');
            foreach ($this->teachers as $t) {
                $this->send('/staff-attendance', ['staffId' => $t, 'direction' => 'IN']);
            }
            foreach ($this->groups as $g) {
                $this->register($g, $day);
            }
            $this->collect($this->owner(), $day);
            if ($day >= $reports) {
                $this->clock($day, '14:30');
                foreach ($this->groups as $code => $g) {
                    $this->reports($g, $this->asStaff($this->teachers[$code]), $day);
                }
            }
        });
        $this->part('milestones', function (): void {
            foreach ($this->groups as $code => $g) {
                $teacher = $this->asStaff($this->teachers[$code]);
                foreach ($g->pupils as $p) {
                    $n = 0;
                    foreach ($this->api->get($teacher, "/nursery/milestones?studentId={$p->id}")->items() as $area) {
                        foreach ($area->items('milestones') as $m) {
                            if ($m->raw('due') === true && $n < 6) {
                                $rating = mt_rand(0, 99) < $p->ability ? 'ACHIEVED' : 'EMERGING';
                                $this->api->post($teacher, '/nursery/milestones', ['studentId' => $p->id, 'milestoneId' => $m->text('milestoneId'), 'rating' => $rating]);
                                $n++;
                            }
                        }
                    }
                }
            }
        });
        $this->part('pick-up and incidents', function (): void {
            [$selim, $talia] = [$this->groups['TODDLER-1']->pupils[0]->id, $this->groups['TODDLER-1']->pupils[1]->id];
            $this->send('/nursery/pickup-authorizations', ['studentId' => $selim, 'fullName' => 'سعاد سامي', 'relation' => 'خالة', 'phone' => '+201000000108']);
            $this->send('/nursery/pickup-authorizations', ['studentId' => $talia, 'fullName' => 'محمود عبد الرحمن', 'relation' => 'جد', 'phone' => '+201000000109', 'validTo' => $this->today->addDays(14)->toDateString()]);
            $this->api->post($this->asStaff($this->teachers['TODDLER-1']), '/nursery/incidents', [
                'studentId' => $selim, 'kind' => 'INJURY', 'description' => 'خدش بسيط في الركبة أثناء اللعب', 'actionTaken' => 'نُظّف ووُضع لاصق', 'at' => Instant::toJson($this->now), 'notifyParentNow' => true,
            ]);
        });
        $this->part('events', function (): void {
            $party = $this->at($this->nextOpenDay($this->today->addDays(9)), '10:00');
            $this->send('/addons/events', ['kind' => 'EVENT', 'title' => self::name('حفلة منتصف العام', 'Midyear party'), 'startsAt' => Instant::toJson($party), 'endsAt' => Instant::toJson($party->addHours(2))]);
        });
        $this->part('chat', function (): void {
            $this->anyHourChat(function (): void {
                $mother = $this->asPhone('+201000000107');
                $mona = $this->teachers['TODDLER-1'];
                $talk = $this->direct($mother, $this->staffUser($mona));
                $this->message($mother, $talk, 'هل نام سليم جيدًا اليوم؟');
                $this->message($this->asStaff($mona), $talk, 'نعم، نام ساعة وربعًا وأكل فطوره كله.');
            });
        });
    }

    private function known(DemoGroup $g): void
    {
        $born = $this->today->subMonths(22);
        $selim = $this->student('سليم كريم', 'Selim Karim', $born, false, $g);
        $talia = $this->student('تاليا طارق', 'Talia Tarek', $born->addDays(15), true, $g);
        $this->guardian($selim, 'دينا سامي', 'Dina Samy', '+201000000107', 'MOTHER');
        // The youngest of the father whose elder two are at the school.
        $this->guardian($talia, 'طارق محمود', 'Tarek Mahmoud', '+201000000007', 'FATHER');
        array_push($g->pupils, $this->pupil($selim, '+201000000107', 85.0, 0.97), $this->pupil($talia, '+201000000007', 78.0, 0.9));
    }

    private function children(DemoGroup $g, int $count, int $months): void
    {
        while (count($g->pupils) < $count) {
            $c = $this->names->child();
            $id = $this->student($c['name']['ar'], $c['name']['en'], $this->today->subMonths($months)->subDays(mt_rand(0, 60)), $c['female'], $g);
            $phone = $this->nextPhone();
            $this->guardian($id, $c['parentName']['ar'], $c['parentName']['en'], $phone, 'FATHER');
            $g->pupils[] = $this->pupil($id, $phone);
        }
    }

    /** The day of each child; today the last one is still a draft. */
    private function reports(DemoGroup $g, string $teacher, CarbonImmutable $day): void
    {
        $last = count($g->pupils) - 1;
        $entry = static fn (string $kind, string $at, array $data): array => ['kind' => $kind, 'at' => $at, 'data' => $data];
        $write = function (DemoPupil $p) use ($teacher, $day, $entry): void {
            $nap = mt_rand(45, 90);
            $entries = [
                $entry('MEAL', '10:30', ['meal' => 'فطور', 'amount' => ['أكلها كلها', 'أكلها كلها', 'أكل نصفها', 'لم يأكل'][mt_rand(0, 3)]]),
                $entry('NAP', '12:00', ['from' => '12:00', 'to' => sprintf('%02d:%02d', 12 + intdiv($nap, 60), $nap % 60)]),
                $entry('ACTIVITY', '11:15', ['note' => ['رسم بالألوان', 'قصة قبل النوم', 'لعب بالمكعبات', 'أغنية الحروف', 'زراعة بذرة'][mt_rand(0, 4)]]),
            ];
            if (mt_rand(1, 20) === 1) {
                $entries[] = $entry('HEALTH', '11:40', ['note' => 'حرارة ٣٧٫٥']);
            }
            $this->api->post($teacher, '/nursery/daily-reports', ['studentId' => $p->id, 'day' => $day->toDateString(), 'mood' => ['HAPPY', 'HAPPY', 'CALM', 'TIRED', 'UPSET'][mt_rand(0, 4)], 'entries' => $entries]);
        };
        $draft = $day->equalTo($this->today);
        foreach ($g->pupils as $i => $p) {
            if (! $draft || $i !== $last) {
                $write($p);
            }
        }
        $this->api->post($teacher, '/nursery/daily-reports/send', ['day' => $day->toDateString()]);
        if ($draft) {
            $write($g->pupils[$last]);
        }
    }
}
