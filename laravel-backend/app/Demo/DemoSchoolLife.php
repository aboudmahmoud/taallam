<?php

declare(strict_types=1);

namespace App\Demo;

use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;

/**
 * What the demonstration school does besides lessons and tests, told by the people of class G7-A: exams in every state,
 * appeals, chat, tickets, admissions, the bus, the shop, the library, trips, leave and follow-up. The school calls its own API.
 */
trait DemoSchoolLife
{
    /** @var list<string> */
    private array $lessons = [];

    /** @var list<string> */
    private array $bank = [];

    /** @return array<string, Closure(): void> */
    private function besides(): array
    {
        return [
            'family and health details' => $this->details(...), 'calendar' => $this->calendar(...), 'homework in every state' => $this->homework(...),
            'exams' => $this->exams(...), 'appeals' => $this->appeals(...), 'money besides fees' => $this->money2(...), 'salaries' => $this->payroll(...),
            'chat' => fn () => $this->anyHourChat($this->chat(...)), 'tickets' => $this->tickets(...), 'announcements' => $this->announcements(...),
            'admissions' => $this->admissions(...), 'bus' => $this->bus(...), 'shop and canteen' => $this->shop(...), 'library' => $this->library(...),
            'events, forms and certificates' => $this->events(...), 'leave' => $this->leave(...), 'follow-up and evaluation' => $this->followUp(...),
            'private lessons' => $this->tutoring(...), 'students who moved' => $this->moves(...), 'question pools' => $this->pools(...),
            'substitution and live class' => $this->substitution(...), 'saved reports' => $this->reports(...), 'document templates' => $this->templates(...),
        ];
    }

    private function classA(): DemoGroup
    {
        return $this->groups['G7-A'];
    }

    private function details(): void
    {
        $this->put("/students/{$this->mariam}/medical", [
            'bloodType' => 'O+', 'allergies' => 'حساسية من الفول السوداني', 'alertSummary' => 'حساسية طعام',
            'emergencyContacts' => [['name' => 'سلوى فهمي', 'phone' => '+201000000010', 'relation' => 'MOTHER']],
        ]);
        $this->put("/students/{$this->adam}/medical", ['bloodType' => 'A+', 'alertSummary' => 'ربو: البخّاخ مع الطالب']);
    }

    private function calendar(): void
    {
        $event = fn (string $kind, string $ar, string $en, CarbonImmutable $from, ?CarbonImmutable $to = null): DemoJson => $this->send('/calendar/events', [
            'kind' => $kind, 'title' => self::name($ar, $en), 'startsOn' => $from->toDateString(), 'endsOn' => ($to ?? $from)->toDateString(),
        ]);
        $event('HOLIDAY', 'إجازة رسمية', 'Public holiday', $this->nextOpenDay($this->today->addDays(12)));
        $event('EVENT', 'معرض العلوم', 'Science fair', $this->nextOpenDay($this->today->addDays(4)));
        $event('MEETING', 'اجتماع أولياء الأمور', "Parents' meeting", $this->nextOpenDay($this->today->addDays(6)));
        $exams = $this->nextOpenDay($this->today->addDays(28));
        $event('EXAM_PERIOD', 'امتحانات نصف العام', 'Midyear exams', $exams, $exams->addDays(6));
    }

    private function curriculum(): void
    {
        $lesson = static fn (string $code, string $ar, string $en, string $goal): array => [
            'code' => $code, 'title' => self::name($ar, $en), 'plannedPeriods' => 2, 'objectives' => [['code' => "{$code}-O1", 'text' => self::name($goal, $goal), 'bloomLevel' => 'APPLY']],
        ];
        $syllabus = $this->send('/syllabi', [
            'subjectId' => $this->subjects['MATH'], 'gradeNodeId' => $this->nodes['G7'], 'academicYearId' => $this->year,
            'units' => [
                ['code' => 'U1', 'title' => self::name('الأعداد النسبية', 'Rational numbers'), 'lessons' => [
                    $lesson('L1', 'جمع الأعداد النسبية', 'Adding rational numbers', 'يجمع عددين نسبيين'), $lesson('L2', 'ضرب الأعداد النسبية', 'Multiplying rational numbers', 'يضرب عددين نسبيين'),
                ]],
                ['code' => 'U2', 'title' => self::name('الجبر', 'Algebra'), 'lessons' => [
                    $lesson('L3', 'الحدود الجبرية', 'Algebraic terms', 'يميز الحد الجبري ومعامله'), $lesson('L4', 'حل المعادلات', 'Solving equations', 'يحل معادلة من الدرجة الأولى'),
                ]],
            ],
        ]);
        foreach ($syllabus->items('units') as $u) {
            foreach ($u->items('lessons') as $l) {
                $this->lessons[] = $l->id();
            }
        }
        $term = null;
        foreach ($this->get("/academic-years/{$this->year}/terms")->items() as $t) {
            if ($t->text('endsOn') >= $this->today->toDateString()) {
                $term ??= $t->id();
            }
        }
        $week = fn (int $n): CarbonImmutable => ($d = $this->start->addWeeks($n))->subDays($d->dayOfWeekIso % 7)->max($this->start);
        $plan = $this->send('/teaching-plans', [
            'syllabusId' => $syllabus->id(), 'classSectionId' => $this->classA()->id, 'termId' => $term,
            'items' => array_map(static fn (string $l, int $i): array => ['lessonId' => $l, 'weekStart' => $week([0, 3, 7, 18][$i])->toDateString()], $this->lessons, array_keys($this->lessons)),
        ])->id();
        $ahmed = fn (): string => $this->asStaff($this->ahmed);
        // One lesson on time, one late, one not taught though its week has passed, one still to come.
        foreach ([0, 5] as $i => $n) {
            $day = $this->nextOpenDay($week($n)->addDay());
            if ($day < $this->today) {
                $this->clock($day, '09:00');
                $this->api->post($ahmed(), "/teaching-plans/{$plan}/deliveries", ['lessonId' => $this->lessons[$i], 'taughtOn' => $day->toDateString(), 'periodNo' => 1]);
            }
        }
        $content = function (string $teacher, string $subject, string $title, array $more, bool $publish = true): void {
            $id = $this->api->post($this->asStaff($teacher), '/content', ['title' => self::name($title, $title), 'subjectId' => $this->subjects[$subject], ...$more])->id();
            if ($publish) {
                $this->api->post($this->asStaff($teacher), "/content/{$id}/publish", ['classIds' => [$this->classA()->id]]);
            }
        };
        $content($this->ahmed, 'MATH', 'ملخص جمع الكسور', ['kind' => 'DOC', 'lessonId' => $this->lessons[0], 'body' => self::doc("لجمع كسرين مختلفي المقام نوحّد المقامين أولًا.\nمثال: \$\\frac{1}{2} + \\frac{1}{3} = \\frac{5}{6}\$")]);
        $content($this->ahmed, 'MATH', 'ملخص ضرب الأعداد النسبية', ['kind' => 'DOC', 'lessonId' => $this->lessons[1], 'body' => self::doc("إشارة ناتج ضرب عددين سالبين موجبة.\nمثال: \$(-4) \\times (-2) = 8\$")]);
        $content($this->mona, 'AR', 'قواعد كتابة الهمزة', ['kind' => 'DOC', 'body' => self::doc('تُكتب الهمزة المتوسطة على الحرف الذي يناسب أقوى الحركتين: الكسرة ثم الضمة ثم الفتحة.')]);
        $content($this->karim, 'SCI', 'تجربة الكثافة (مسودة)', ['kind' => 'DOC', 'body' => self::doc('الكثافة = الكتلة ÷ الحجم')], false);
        $question = $this->api->post($this->asStudent($this->layla), "/lessons/{$this->lessons[0]}/questions", ['body' => 'هل يمكن توحيد المقامات بضربهما دائمًا؟'])->id();
        $this->api->post($ahmed(), "/lesson-questions/{$question}/answers", ['body' => 'نعم، لكن المضاعف المشترك الأصغر يعطيك أرقامًا أصغر.']);
        $this->api->post($this->asStudent($this->youssef), "/lessons/{$this->lessons[1]}/questions", ['body' => 'ما ناتج ضرب عددين نسبيين سالبين؟']);
    }

    private function homework(): void
    {
        $give = fn (string $teacher, string $subject, string $title, CarbonImmutable $due, array $more = [], string $class = 'G7-A'): string => $this->api->post($this->asStaff($teacher), '/homework', [
            'teachingAssignmentId' => $this->groups[$class]->teaching[$subject]['assignment'], 'title' => self::name($title, $title), 'dueAt' => Instant::toJson($due), 'maxMarks' => 10,
            'latePolicy' => 'ACCEPT_WITH_PENALTY', 'latePenaltyPctPerDay' => 10, ...$more,
        ])->id();
        $hand = fn (string $student, string $homework, string $answer): string => $this->api->post($this->asStudent($student), "/homework/{$homework}/submissions", ['text' => $answer])->id();
        $grade = fn (string $submission, array $body): DemoJson => $this->api->post($this->asStaff($this->ahmed), "/submissions/{$submission}/grade", $body);

        // Past their time: one handed in late with the penalty, and one that takes nothing late.
        $this->api->at($this->now->subDays(3));
        $late = $give($this->ahmed, 'MATH', 'حفظ جدول المضاعفات', $this->now->subHours(30));
        $give($this->karim, 'SCI', 'أسئلة الدرس الأول', $this->now->subDays(1), ['latePolicy' => 'REJECT', 'latePenaltyPctPerDay' => null]);
        $this->present();
        $hand($this->youssef, $late, 'تم الحفظ، وهذا الجدول كاملًا');
        // Marked: full marks, some, sent back, and one who never handed in.
        $marked = $give($this->ahmed, 'MATH', 'تمارين جمع الكسور ص ١٢', $this->now->addHour(), ['body' => self::doc("حل المسائل من ١ إلى ٥.\nمثال: \$\\frac{3}{4} + \\frac{1}{8}\$"), 'allowResubmit' => true]);
        $grade($hand($this->layla, $marked, '٧/٨ ، ٥/٦ ، ١/٢ ، ٣/١٠ ، ١'), ['marks' => 10, 'feedback' => self::doc('ممتاز يا ليلى، خطواتك واضحة.')]);
        $grade($hand($this->mariam, $marked, '٧/٨ ، ٥/٦ ، ١/٣ ، ٣/١٠'), ['marks' => 7, 'feedback' => self::doc('راجعي المسألة الثالثة، والخامسة ناقصة.')]);
        $grade($hand($this->farida, $marked, 'الإجابات في الكراسة'), ['returnForRevision' => true, 'feedback' => self::doc('اكتبي الخطوات هنا من فضلك.')]);
        // Handed in, waiting for the teacher; open; and due tomorrow.
        $hand($this->youssef, $give($this->mona, 'AR', 'تعبير: يوم في حياتي', $this->now->addDays(2), ['body' => self::doc('اكتب فقرة من ثمانية أسطر.')]), 'استيقظت مبكرًا وذهبت إلى المدرسة مع أخي…');
        $give($this->karim, 'SCI', 'ارسم الخلية النباتية', $this->now->addDays(5));
        $give($this->ahmed, 'MATH', 'ورقة عمل: المعادلات', $this->now->addHours(20));
        if (isset($this->groups['G4-A'])) {
            $give($this->groups['G4-A']->teaching['MATH']['teacher'], 'MATH', 'مسائل الضرب', $this->now->addDays(3), ['body' => self::doc('احسب $12 \times 4$ و $7 \times 8$')], 'G4-A');
        }
    }

    // ── exams ──

    /** @return list<string> */
    private function questions(): array
    {
        $math = ['subjectId' => $this->subjects['MATH']];
        $choice = static fn (string $stem, string $right, string ...$wrong): array => [...$math, 'type' => 'SINGLE_CHOICE', 'difficulty' => 2, 'defaultMarks' => 2, 'stem' => self::doc($stem),
            'options' => [['body' => self::doc($right), 'correct' => true], ...array_map(static fn (string $w): array => ['body' => self::doc($w)], array_values($wrong))]];
        $bodies = [
            $choice('ناتج $\frac{1}{2} + \frac{1}{4}$ يساوي', '$\frac{3}{4}$', '$\frac{2}{6}$', '$\frac{1}{6}$', '$1$'),
            $choice('ناتج $-3 + 8$ يساوي', '٥', '١١', '-٥', '-١١'),
            $choice('معامل الحد الجبري $7x^2$ هو', '٧', '٢', 'x', '٩'),
            $choice('ناتج $(-4) \times (-2)$ يساوي', '٨', '-٨', '٦', '-٦'),
            [...$math, 'type' => 'TRUE_FALSE', 'difficulty' => 1, 'defaultMarks' => 1, 'stem' => self::doc('العدد صفر عدد نسبي'), 'answerSpec' => ['value' => true]],
            [...$math, 'type' => 'TRUE_FALSE', 'difficulty' => 1, 'defaultMarks' => 1, 'stem' => self::doc('$\frac{2}{3}$ أكبر من $\frac{3}{4}$'), 'answerSpec' => ['value' => false]],
            [...$math, 'type' => 'NUMERIC', 'difficulty' => 3, 'defaultMarks' => 3, 'stem' => self::doc('أوجد قيمة $x$ إذا كان $2x + 3 = 11$'), 'answerSpec' => ['value' => 4, 'tolerance' => 0]],
            [...$math, 'type' => 'MATCHING', 'difficulty' => 2, 'defaultMarks' => 3, 'stem' => self::doc('صل كل عملية بناتجها'),
                'answerSpec' => ['pairs' => [['left' => '2 × 3', 'right' => '6'], ['left' => '4 × 2', 'right' => '8'], ['left' => '5 × 1', 'right' => '5']]]],
            [...$math, 'type' => 'ORDERING', 'difficulty' => 2, 'defaultMarks' => 2, 'stem' => self::doc('رتب الأعداد تصاعديًا'), 'answerSpec' => ['items' => ['-3', '0', '2']]],
            [...$math, 'type' => 'ESSAY', 'difficulty' => 5, 'defaultMarks' => 4, 'stem' => self::doc('اشرح خطوات جمع $\frac{1}{2} + \frac{1}{3}$'),
                'rubric' => ['criteria' => [['title' => 'توحيد المقامات', 'marks' => 2], ['title' => 'الناتج الصحيح', 'marks' => 2]]]],
        ];
        $ids = array_map(fn (array $b): string => $this->api->post($this->asStaff($this->ahmed), '/questions', $b)->id(), $bodies);
        foreach ($ids as $id) {
            $this->send("/questions/{$id}/review", ['action' => 'APPROVE'], self::version($this->get("/questions/{$id}")));
        }
        // One more that waits for its reviewer.
        $this->api->post($this->asStaff($this->ahmed), '/questions', $choice('ناتج $\frac{2}{5} \times 10$ يساوي', '٤', '٢٠', '٥', '٢'));

        return $ids;
    }

    /** @param list<string> $questions */
    private function exam(string $ar, string $en, array $questions, CarbonImmutable $on, string $mode = 'BOTH', int $minutes = 45, bool $approve = true): string
    {
        $ahmed = $this->asStaff($this->ahmed);
        $exam = $this->api->post($ahmed, '/exams', [
            'title' => self::name($ar, $en), 'subjectId' => $this->subjects['MATH'], 'gradeNodeId' => $this->nodes['G7'], 'academicYearId' => $this->year, 'durationMin' => $minutes,
            'variantCount' => 2, 'mode' => $mode, 'heldOn' => $on->toDateString(), 'instructions' => self::doc('أجب عن جميع الأسئلة.'),
        ]);
        $id = $exam->id();
        $exam = $this->put("/exams/{$id}/structure", ['sections' => [[
            'title' => self::name('أجب عن الأسئلة الآتية', 'Answer all questions'), 'questions' => array_map(static fn (string $q): array => ['questionId' => $q], $questions),
        ]]], self::version($exam), $ahmed);
        if ($approve) {
            $exam = $this->api->post($ahmed, "/exams/{$id}/review", ['action' => 'SUBMIT'], self::version($exam));
            $this->send("/exams/{$id}/review", ['action' => 'APPROVE'], self::version($exam));
        }

        return $id;
    }

    /** @param array<string, mixed> $more */
    private function sitting(string $exam, CarbonImmutable $from, CarbonImmutable $to, array $more = []): string
    {
        return $this->api->post($this->asStaff($this->ahmed), "/exams/{$exam}/sittings", ['classIds' => [$this->classA()->id], 'windowStart' => Instant::toJson($from), 'windowEnd' => Instant::toJson($to), ...$more])->id();
    }

    /** Sits the exam as the student and answers the first `$right` questions correctly; the rest are left out. */
    private function sit(string $student, string $sitting, string $exam, int $right, bool $handIn = true): void
    {
        $token = $this->asStudent($student);
        $device = ['X-Device-Id' => 'demo-phone'];
        $now = Instant::toJson(CarbonImmutable::now());
        $paper = $this->api->post($token, "/sittings/{$sitting}/attempts", ['deviceId' => 'demo-phone', 'clientTime' => $now]);
        $attempt = $paper->text('attemptId');
        $key = [];
        foreach ($this->get("/exams/{$exam}/variants")->items() as $v) {
            if ($v->text('label') === $paper->text('variantLabel')) {
                $key = $v->items('answerKey');
            }
        }
        $answers = [];
        foreach (array_slice($key, 0, $right) as $i => $k) {
            $numbers = static fn (string $name): array => array_map(static fn (DemoJson $n): int => (int) (is_scalar($n->raw()) ? $n->raw() : 0), $k->items($name));
            $sequence = [];
            foreach ($numbers('sequence') as $left => $r) {
                $sequence[(string) $left] = $r;
            }
            $answers[] = ['examQuestionId' => $k->text('examQuestionId'), 'clientSeq' => $i + 1, 'clientSavedAt' => $now, 'response' => match ($k->text('type')) {
                'SINGLE_CHOICE', 'MULTIPLE_CHOICE' => ['keys' => array_map(strval(...), $numbers('correct'))],
                'TRUE_FALSE' => ['value' => (bool) $k->raw('answer.value')],
                'MATCHING' => ['pairs' => (object) $sequence],
                'ORDERING' => ['order' => $numbers('sequence')],
                'NUMERIC' => ['number' => $k->int('answer.value')],
                default => ['text' => 'نوحّد المقامات: ٣/٦ + ٢/٦ = ٥/٦'],
            }];
        }
        $this->api->post($token, "/attempts/{$attempt}/answers", $answers, $device);
        if ($handIn) {
            $this->api->post($token, "/attempts/{$attempt}/submit", [], $device);
        }
    }

    private function exams(): void
    {
        $this->bank = $this->questions();
        $ahmed = fn (): string => $this->asStaff($this->ahmed);
        $class = $this->classA();

        // Over: everyone but Farida sat it; marked, approved, published.
        $done = $this->exam('امتحان الرياضيات الإلكتروني', 'Online maths exam', $this->bank, $this->today);
        $gradebook = $this->api->post($ahmed(), '/assessments', [
            'teachingAssignmentId' => $class->teaching['MATH']['assignment'], 'categoryKey' => 'MONTHLY', 'gradingPeriodId' => $this->period($this->today),
            'title' => self::name('امتحان الرياضيات الإلكتروني', 'Online maths exam'), 'heldOn' => $this->today->toDateString(), 'maxMarks' => 20, 'examId' => $done,
        ])->id();
        $over = $this->sitting($done, $this->now->subMinute(), $this->now->addMinutes(10), ['assessmentId' => $gradebook, 'durationMinutes' => 45, 'showResultsAt' => Instant::toJson($this->now)]);
        $right = [$this->layla => 10, $this->youssef => 6, $this->mariam => 8, $this->adam => 3];
        foreach ($class->pupils as $p) {
            if ($p->id !== $this->farida) {
                $this->sit($p->id, $over, $done, $right[$p->id] ?? max(2, min(10, (int) round($p->ability / 10 + mt_rand(-1, 1)))));
            }
        }
        $this->api->deliver();
        foreach ($this->api->get($ahmed(), "/grading-queue?sittingId={$over}")->items() as $item) {
            $this->api->post($ahmed(), '/attempts/'.$item->text('attemptId').'/essay-grades', [
                'examQuestionId' => $item->text('examQuestionId'), 'marks' => 3, 'rubricScores' => (object) ['0' => 2, '1' => 1], 'feedback' => 'الناتج صحيح، واذكر خطوة توحيد المقامات.',
            ]);
        }
        $this->api->deliver();
        $missing = [];
        foreach ($this->api->get($ahmed(), "/assessments/{$gradebook}/marks")->items('rows') as $row) {
            if ($row->raw('value') === null) {
                $missing[] = ['studentId' => $row->text('student.id'), 'special' => 'ABS'];
            }
        }
        $this->enter($ahmed(), $gradebook, $missing);
        $this->publish($ahmed(), $gradebook);

        // Open for nearly two weeks: Adam has begun and not finished; the others can still enter.
        $open = $this->exam('اختبار تدريبي: الجبر', 'Practice quiz: algebra', array_slice($this->bank, 2, 6), $this->today, minutes: 30);
        $practice = $this->sitting($open, $this->now->subMinute(), $this->now->addDays(13), ['showResultsAt' => Instant::toJson($this->now)]);
        $this->put("/sittings/{$practice}/accommodations", [['studentId' => $this->mariam, 'extraMinutes' => 15]], [], $ahmed());
        $this->sit($this->adam, $practice, $open, 2, false);

        // To come, in three days; one on paper, and one its teacher is still writing.
        $next = $this->nextOpenDay($this->today->addDays(3));
        $this->sitting($this->exam('امتحان منتصف الفصل', 'Midterm exam', $this->bank, $next, minutes: 60), $this->at($next, '09:00'), $this->at($next, '11:00'));
        $this->exam('امتحان ورقي: الأعداد النسبية', 'Paper exam: rational numbers', $this->bank, $next->addDays(7), 'PAPER');
        $this->exam('مسودة امتحان نهاية الفصل', 'Final exam (draft)', array_slice($this->bank, 0, 4), $this->today->addDays(30), approve: false);
    }

    private function appeals(): void
    {
        $class = $this->classA();
        // This month besides: one waits for approval, one its teacher is still entering.
        foreach (['SCI' => [$this->karim, 'أعمال المعمل', 'Lab work'], 'AR' => [$this->mona, 'إملاء', 'Dictation']] as $subject => [$teacher, $ar, $en]) {
            $id = $this->api->post($this->asStaff($teacher), '/assessments', [
                'teachingAssignmentId' => $class->teaching[$subject]['assignment'], 'categoryKey' => 'CLASSWORK', 'gradingPeriodId' => $this->period($this->today), 'title' => self::name($ar, $en),
                'heldOn' => $this->today->toDateString(), 'maxMarks' => 10,
            ])->id();
            $pupils = $subject === 'SCI' ? $class->pupils : array_slice($class->pupils, 0, 3);
            $this->enter($this->asStaff($teacher), $id, array_map(static fn (DemoPupil $p): array => ['studentId' => $p->id, 'value' => (int) round($p->ability / 10)], $pupils));
            if ($subject === 'SCI') {
                $this->api->post($this->asStaff($teacher), "/assessments/{$id}/workflow", ['action' => 'SUBMIT']);
            }
        }
        $this->put('/grading/settings', ['appealWindowDays' => 30, 'appealFeeMinor' => 0, 'currency' => 'EGP']);
        $day = $this->today->subDays(6);
        $day = $this->open($day) ? $day : $this->nextOpenDay($day);
        $this->clock($day, '12:00');
        $maths = $this->test($class, 'MATH', 'MONTHLY', 'اختبار الكسور', 'Fractions test', $day, 20, [$this->layla => 19.0, $this->youssef => 13.0, $this->adam => 8.0]);
        $arabic = $this->test($class, 'AR', 'MONTHLY', 'اختبار النحو', 'Grammar test', $day, 20, [$this->layla => 18.0, $this->youssef => 15.0]);
        $this->present();
        $markOf = function (string $assessment, string $student): string {
            foreach ($this->get("/assessments/{$assessment}/marks")->items('rows') as $r) {
                if ($r->text('student.id') === $student) {
                    return $r->text('markId');
                }
            }

            throw new RuntimeException('The mark is not there');
        };
        $appeal = fn (string $parent, string $mark, string $reason): string => $this->api->post($this->asPhone($parent), '/appeals', ['markId' => $mark, 'reason' => $reason])->id();
        $step = fn (string $id, array $body, ?string $as = null): DemoJson => $this->api->post($as ?? $this->owner(), "/appeals/{$id}/transition", $body);
        // New; accepted after a second marking; and refused.
        $appeal('+201000000007', $markOf($arabic, $this->layla), 'أرجو مراجعة السؤال الثالث، الإجابة مطابقة للكتاب');
        foreach ([[$maths, 'جمع الدرجات في الصفحة الثانية غير صحيح', 15, 'ACCEPTED', 'ثبت الخطأ في الجمع'], [$arabic, 'أرى أن الإجابة تستحق درجة أعلى', 15, 'REJECTED', 'المراجعة أكدت الدرجة']] as [$test, $why, $value, $decision, $reason]) {
            $id = $appeal('+201000000009', $markOf($test, $this->youssef), $why);
            $step($id, ['action' => 'START_REVIEW']);
            $step($id, ['action' => 'ASSIGN_REMARKER', 'remarkerIds' => [$this->karim]]);
            $step($id, ['action' => 'SUBMIT_REMARK', 'remarkValue' => $value, 'reason' => 'أُعيد التصحيح'], $this->asStaff($this->karim));
            $step($id, ['action' => 'DECIDE', 'decision' => $decision, 'reason' => $reason]);
        }
    }

    // ── money ──

    private function money2(): void
    {
        $items = $this->get('/fee-items')->idsBy('code');
        $desk = fn (): string => $this->asStaff($this->accountant);
        $rule = fn (string $kind, string $ar, string $en, int $pct, array $conditions, bool $approval): string => $this->send('/discount-rules', [
            'kind' => $kind, 'name' => self::name($ar, $en), 'valueType' => 'PERCENT', 'value' => $pct, 'conditions' => (object) $conditions, 'feeItemIds' => [$items['TUITION']], 'requiresApproval' => $approval,
        ])->id();
        $merit = $rule('MERIT', 'منحة تفوق', 'Merit award', 25, [], true);
        $rule('SIBLING', 'خصم الأخوة', 'Sibling discount', 10, ['siblingOrderFrom' => 2], false);
        $granted = $this->api->post($desk(), '/discount-grants', ['studentId' => $this->farida, 'ruleId' => $merit, 'justification' => 'الأولى على الصف العام الماضي'])->id();
        $this->send("/discount-grants/{$granted}/review", ['decision' => 'APPROVE']);
        $this->api->post($desk(), '/discount-grants', ['studentId' => $this->adam, 'ruleId' => $merit, 'justification' => 'طلب ولي الأمر']);

        // Today's drawer is open; yesterday's was counted a little short.
        $pay = fn (string $student, int $amount, string $shift): string => $this->api->post($desk(), '/payments', ['studentId' => $student, 'method' => 'CASH', 'amount' => self::money($amount), 'shiftId' => $shift])->id();
        $this->api->at($this->now->subDay());
        $closed = $this->api->post($desk(), '/cashier-shifts', ['branchId' => $this->branch, 'openingFloat' => self::money(50_000)])->id();
        $pay($this->youssef, 330_000, $closed);
        $this->api->post($desk(), "/cashier-shifts/{$closed}/close", ['denominations' => [['valueMinor' => 20_000, 'count' => 18]], 'note' => 'فرق بسيط في العهدة']);
        $this->present();
        $drawer = $this->api->post($desk(), '/cashier-shifts', ['branchId' => $this->branch, 'openingFloat' => self::money(50_000)])->id();
        $part = $pay($this->mariam, 500_000, $drawer);
        $this->api->post($desk(), "/payments/{$part}/reversals", ['kind' => 'REFUND', 'amount' => self::money(100_000), 'reason' => 'سُجّل المبلغ بالزيادة']);

        $this->put('/finance/settings', ['lateFee' => self::money(5_000), 'lateFeeGraceDays' => 15, 'reminderDaysBefore' => 3]);
        $this->send('/exchange-rates', ['base' => 'USD', 'quote' => 'EGP', 'rate' => '48.25000000', 'validFrom' => $this->today->toDateString()]);
        $spend = fn (int $category, int $amount, string $what): string => $this->api->post($desk(), '/expenses', [
            'branchId' => $this->branch, 'categoryId' => $this->expenses[$category][0], 'amount' => self::money($amount), 'spentOn' => $this->today->toDateString(), 'description' => $what,
        ])->id();
        $this->send('/expenses/'.$spend(0, 120_000, 'إصلاح تكييف غرفة المعلمين').'/review', ['decision' => 'APPROVE']);
        $this->send('/expenses/'.$spend(1, 900_000, 'طابعة ملونة').'/review', ['decision' => 'REJECT', 'comment' => 'خارج الميزانية']);
        $spend(1, 35_000, 'أوراق وأقلام');
    }

    private function payroll(): void
    {
        foreach (array_values(array_unique(array_column($this->teachers, 0))) as $n => $t) {
            $this->send("/staff/{$t}/contracts", ['startsOn' => $this->yearStart->toDateString(), ...($t === $this->karim
                ? ['kind' => 'PART_TIME', 'payBasis' => 'MIXED', 'monthlySalary' => self::money(500_000), 'perSessionRate' => self::money(5_000)]
                : ['kind' => 'FULL_TIME', 'payBasis' => 'MONTHLY', 'monthlySalary' => self::money(800_000 + ($n % 5) * 50_000)])]);
        }
        // The months before are paid; this month is a draft.
        for ($m = $this->yearStart->startOfMonth(); $m <= $this->today; $m = $m->addMonth()) {
            $run = $this->api->post($this->asStaff($this->accountant), '/payroll-runs', ['period' => $m->format('Y-m'), 'branchId' => $this->branch])->id();
            if ($m->format('Y-m') !== $this->today->format('Y-m')) {
                $this->send("/payroll-runs/{$run}/workflow", ['action' => 'APPROVE']);
                $this->send("/payroll-runs/{$run}/workflow", ['action' => 'POST']);
            }
        }
    }

    // ── contact ──

    private function chat(): void
    {
        [$ahmed, $teacher] = [$this->asStaff($this->ahmed), $this->staffUser($this->ahmed)];
        $room = $this->api->post($ahmed, '/conversations', ['kind' => 'CLASS', 'contextRef' => $this->classA()->id])->id();
        $this->message($ahmed, $room, 'صباح الخير، لا تنسوا ورقة عمل المعادلات غدًا.');
        $this->message($this->asStudent($this->youssef), $room, 'تمام يا أستاذ، هل السؤال الخامس مطلوب؟');
        $this->message($ahmed, $room, 'نعم، كل الأسئلة مطلوبة.');
        $layla = $this->asStudent($this->layla);
        $question = $this->direct($layla, $teacher);
        $this->message($layla, $question, 'السلام عليكم يا أستاذ، لم أفهم مثال الصفحة ١٤.');
        $this->message($ahmed, $question, 'وعليكم السلام يا ليلى، نبدأ بتوحيد المقامات ثم نجمع البسطين. جربي وأخبريني.');
        $tarek = $this->asPhone('+201000000007');
        $family = $this->direct($tarek, $teacher);
        $this->message($tarek, $family, 'مساء الخير، كيف مستوى ليلى هذا الشهر؟');
        $this->message($ahmed, $family, 'ممتازة، الأولى على الفصل في اختبار الكسور.');
        // Something a moderator has to look at.
        $rude = $this->message($this->asStudent($this->adam), $room, 'هذا الواجب سخيف ولن أحله');
        $this->api->post($this->asStudent($this->mariam), "/messages/{$rude}/report", ['reason' => 'INAPPROPRIATE', 'note' => 'أسلوب غير لائق']);
    }

    private function tickets(): void
    {
        $open = fn (string $phone, string $kind, string $category, string $subject, string $body, ?string $student = null): string => $this->api->post($this->asPhone($phone), '/tickets', [
            'kind' => $kind, 'category' => $category, 'subject' => $subject, 'body' => $body, ...($student === null ? [] : ['studentId' => $student]),
        ])->id();
        $change = fn (string $id, array $body): DemoJson => $this->api->call('PATCH', "/tickets/{$id}", $this->owner(), $body, self::version($this->get("/tickets/{$id}")));
        [$tarek, $hany] = ['+201000000007', '+201000000009'];
        $open($tarek, 'COMPLAINT', 'TRANSPORT', 'تأخر الباص', 'الباص يتأخر كل يوم نصف ساعة', $this->layla);
        $working = $open($hany, 'REQUEST', 'ACADEMIC', 'مراجعة إضافية في الرياضيات', 'هل يمكن تنظيم حصة تقوية؟', $this->youssef);
        $change($working, ['priority' => 'HIGH', 'assigneeId' => $this->staffUser($this->ahmed)]);
        $this->api->post($this->asStaff($this->ahmed), "/tickets/{$working}/comments", ['body' => 'سنفتح مجموعة يوم الثلاثاء بعد المدرسة.']);
        $this->send("/tickets/{$working}/comments", ['body' => 'يحتاج موافقة المديرة على القاعة', 'internal' => true]);
        $solved = $open($tarek, 'REQUEST', 'FINANCE', 'إيصال السداد', 'لم يصلني إيصال القسط الأول', $this->layla);
        $this->send("/tickets/{$solved}/comments", ['body' => 'أُرسل الإيصال، ويمكنك تنزيله من شاشة المصروفات.']);
        $change($solved, ['status' => 'RESOLVED']);
        $closed = $open($hany, 'SUGGESTION', 'FACILITIES', 'مظلة في الفناء', 'الشمس شديدة وقت الفسحة');
        $this->send("/tickets/{$closed}/comments", ['body' => 'فكرة جيدة، رُكّبت المظلة.']);
        $change($closed, ['status' => 'RESOLVED']);
        $change($closed, ['status' => 'CLOSED']);
    }

    private function announcements(): void
    {
        $tell = fn (string $ar, string $en, string $body, array $audience, bool $critical = false): DemoJson => $this->send('/announcements', [
            'title' => self::name($ar, $en), 'body' => self::name($body, $body), 'audience' => $audience, 'channels' => ['IN_APP'], 'critical' => $critical,
        ]);
        $tell('اجتماع أولياء الأمور', "Parents' meeting", 'يسعدنا حضوركم الأسبوع القادم الساعة السادسة مساءً.', ['roles' => ['parent']]);
        $tell('تعديل موعد الحضور', 'New starting time', 'يبدأ الطابور الساعة ٧:٤٥ صباحًا.', ['classIds' => [$this->classA()->id]], true);
        $tell('تسليم الدرجات', 'Marks are due', 'برجاء إنهاء رصد درجات الشهر قبل الخميس.', ['roles' => ['teacher']]);
    }

    // ── office ──

    private function admissions(): void
    {
        $stages = $this->get('/admissions/stages')->idsBy('key');
        $n = 0;
        $apply = function (string $ar, string $en, bool $girl = false) use (&$n): string {
            $n++;

            return $this->api->post($this->asStaff($this->registrar), '/admissions/applications', [
                'branchId' => $this->branch, 'academicYearId' => $this->year, 'targetGradeNodeId' => $this->nodes['G1'],
                'applicant' => ['branchId' => $this->branch, 'fullName' => self::name($ar, $en), 'birthDate' => $this->today->subYears(6)->subDays($n * 10)->toDateString(), 'gender' => $girl ? 'FEMALE' : 'MALE'],
                'guardian' => ['fullName' => self::name("ولي أمر {$ar}", "Guardian of {$en}"), 'phone' => '+2010000000'.(30 + $n)],
            ])->id();
        };
        $move = fn (string $id, string $stage, string $note): DemoJson => $this->send("/admissions/applications/{$id}/transition", ['toStageId' => $stages[$stage], 'note' => $note]);
        $apply('نور وليد', 'Nour Walid', true);
        $interview = $apply('حمزة شريف', 'Hamza Sherif');
        $move($interview, 'interview', 'مقابلة مع الأخصائية');
        $this->send("/admissions/applications/{$interview}/interviews", ['at' => Instant::toJson($this->at($this->nextOpenDay($this->today->addDays(2)), '10:00')), 'interviewerId' => $this->mona]);
        $accepted = $apply('جودي أيمن', 'Joudy Ayman', true);
        $move($accepted, 'interview', 'تمت');
        $move($accepted, 'accepted', 'ممتازة');
        $enrolled = $apply('مالك ياسر', 'Malek Yasser');
        $move($enrolled, 'interview', 'تمت');
        $move($enrolled, 'accepted', 'مقبول');
        $this->send("/admissions/applications/{$enrolled}/enroll", ['classSectionId' => $this->classes['G1-A']]);
        $move($apply('ياسين حاتم', 'Yassin Hatem'), 'rejected', 'السن أقل من المطلوب');
    }

    private function bus(): void
    {
        $route = $this->send('/addons/transport/routes', [
            'name' => self::name('خط مصر الجديدة', 'Heliopolis line'), 'vehiclePlate' => 'أ ب ج 123', 'driverStaffId' => $this->driver, 'capacity' => 30,
            'stops' => [
                ['name' => 'ميدان روكسي', 'lat' => 30.0917, 'lng' => 31.3133, 'studentIds' => [$this->youssef]],
                ['name' => 'ميدان تريومف', 'lat' => 30.1030, 'lng' => 31.3405, 'studentIds' => [$this->layla, $this->omar]],
            ],
        ])->id();
        // One trip finished, one on the road now.
        $driver = $this->asStaff($this->driver);
        $morning = $this->api->post($driver, "/addons/transport/routes/{$route}/trips", ['direction' => 'TO_SCHOOL'])->id();
        $this->api->post($driver, "/addons/transport/trips/{$morning}/end");
        $home = $this->api->post($driver, "/addons/transport/routes/{$route}/trips", ['direction' => 'FROM_SCHOOL'])->id();
        $this->api->post($driver, "/addons/transport/trips/{$home}/positions", [['lat' => 30.0950, 'lng' => 31.3200, 'speedKmh' => 32, 'at' => Instant::toJson($this->now)]]);
    }

    private function shop(): void
    {
        $product = function (string $sku, string $ar, string $en, string $category, int $price, int $stock): string {
            $id = $this->send('/addons/inventory/products', ['sku' => $sku, 'name' => self::name($ar, $en), 'category' => $category, 'price' => self::money($price), 'allergens' => [], 'reorderLevel' => 5])->id();
            $this->send('/addons/inventory/stock-movements', ['productId' => $id, 'kind' => 'RECEIPT', 'quantity' => $stock]);

            return $id;
        };
        $juice = $product('JUICE', 'عصير برتقال', 'Orange juice', 'FOOD', 1_000, 50);
        $sandwich = $product('SANDWICH', 'ساندويتش جبنة', 'Cheese sandwich', 'FOOD', 1_500, 40);
        $biscuit = $product('BISCUIT', 'بسكويت بالفول السوداني', 'Peanut biscuit', 'FOOD', 700, 4); // below its reorder level
        $shirt = $product('SHIRT', 'قميص مدرسي', 'School shirt', 'UNIFORM', 25_000, 50);
        $product('BOOK7', 'كتاب الرياضيات', 'Maths book', 'BOOK', 12_000, 30);
        $desk = $this->asStaff($this->accountant);
        $this->api->post($desk, '/addons/pos/sales', ['lines' => [['productId' => $shirt, 'quantity' => 2]], 'method' => 'CASH']);
        // Layla has money and a daily limit, and may not buy the biscuit; Youssef's wallet is nearly empty.
        $tarek = $this->asPhone('+201000000007');
        $this->api->call('PATCH', "/addons/canteen/wallets/{$this->layla}", $tarek, ['dailyLimit' => self::money(5_000), 'blockedProductIds' => [$biscuit]]);
        $this->api->post($desk, "/addons/canteen/wallets/{$this->layla}/deposits", ['amount' => self::money(20_000), 'method' => 'CASH']);
        $this->api->post($desk, "/addons/canteen/wallets/{$this->youssef}/deposits", ['amount' => self::money(3_000), 'method' => 'CASH']);
        $buy = fn (string $student, array $products): DemoJson => $this->send('/addons/canteen/purchases', [
            'studentQr' => $this->get("/students/{$student}/id-card")->text('qrPayload'), 'lines' => array_map(static fn (string $p): array => ['productId' => $p, 'quantity' => 1], $products),
        ]);
        $buy($this->layla, [$juice, $sandwich]);
        $buy($this->youssef, [$sandwich]);
        $this->api->post($tarek, "/addons/canteen/wallets/{$this->omar}/top-ups", ['amount' => self::money(10_000)]);
    }

    private function library(): void
    {
        foreach ([['حكايات من مصر', 'هدى علي', ['LIB-1', 'LIB-2']], ['رحلة إلى المريخ', 'نبيل فاروق', ['LIB-3']], ['كليلة ودمنة', 'ابن المقفع', ['LIB-4']], ['الأيام', 'طه حسين', ['LIB-5', 'LIB-6']],
            ['قنديل أم هاشم', 'يحيى حقي', ['LIB-7']], ['أطلس الفضاء', 'سحر أمين', ['LIB-8', 'LIB-9']]] as [$title, $author, $copies]) {
            $this->send('/addons/library/items', ['title' => $title, 'authors' => [$author], 'language' => 'ar', 'copies' => array_map(static fn (string $c): array => ['barcode' => $c], $copies)]);
        }
        $this->put('/addons/library/settings', ['finePerDay' => self::money(200), 'maxLoans' => 2]);
        $lend = fn (string $barcode, string $who, int $days): string => $this->send('/addons/library/loans', ['itemCopyBarcode' => $barcode, 'borrowerId' => $who, 'dueOn' => $this->today->addDays($days)->toDateString()])->id();
        $lend('LIB-1', $this->layla, 7);
        $lend('LIB-3', $this->youssef, 1);
        $this->send('/addons/library/loans/'.$lend('LIB-4', $this->mariam, 7).'/return');
        $this->send('/addons/library/copies/LIB-2/status', ['status' => 'LOST']);
    }

    private function events(): void
    {
        $trip = $this->at($this->nextOpenDay($this->today->addDays(10)), '08:30');
        $id = $this->send('/addons/events', [
            'kind' => 'TRIP', 'title' => self::name('رحلة المتحف المصري الكبير', 'Grand Egyptian Museum trip'), 'startsAt' => Instant::toJson($trip), 'endsAt' => Instant::toJson($trip->addHours(7)), 'location' => 'الجيزة',
            'fee' => self::money(25_000), 'capacity' => 40, 'consentDeadline' => Instant::toJson($trip->subDays(2)), 'audienceClassIds' => [$this->classA()->id],
        ])->id();
        $this->api->post($this->asPhone('+201000000007'), "/addons/events/{$id}/consents", ['studentId' => $this->layla, 'consent' => true]);
        $this->api->post($this->asPhone('+201000000009'), "/addons/events/{$id}/consents", ['studentId' => $this->youssef, 'consent' => false]);
        $sports = $this->at($this->nextOpenDay($this->today->addDays(16)), '09:00');
        $this->send('/addons/events', ['kind' => 'EVENT', 'title' => self::name('اليوم الرياضي', 'Sports day'), 'startsAt' => Instant::toJson($sports), 'endsAt' => Instant::toJson($sports->addHours(4))]);
        $off = $this->send('/addons/events', ['kind' => 'COMPETITION', 'title' => self::name('مسابقة الخط العربي', 'Calligraphy contest'), 'startsAt' => Instant::toJson($sports->addDays(2))])->id();
        $this->send("/addons/events/{$off}/cancel", ['reason' => 'تعارض مع الامتحانات']);

        $survey = $this->send('/addons/forms', ['kind' => 'SURVEY', 'title' => self::name('رضا أولياء الأمور', "Parents' satisfaction"), 'anonymous' => true, 'audience' => ['PARENT'], 'fields' => [
            ['key' => 'score', 'type' => 'RATING', 'label' => self::name('تقييمك للمدرسة', 'Rate the school'), 'required' => true],
            ['key' => 'best', 'type' => 'SINGLE', 'label' => self::name('أكثر ما أعجبك', 'What you liked most'), 'options' => [self::name('المعلمون', 'Teachers'), self::name('الأنشطة', 'Activities'), self::name('المتابعة', 'Follow-up')]],
            ['key' => 'note', 'type' => 'TEXTAREA', 'label' => self::name('ملاحظات', 'Notes')],
        ]])->id();
        $this->api->post($this->asPhone('+201000000009'), "/addons/forms/{$survey}/responses", ['answers' => ['score' => 4, 'best' => 0, 'note' => 'نحتاج أنشطة أكثر']]);
        $this->send('/addons/forms', ['kind' => 'FORM', 'title' => self::name('اختيار النشاط المدرسي', 'Choose your activity'), 'audience' => ['STUDENT'], 'fields' => [
            ['key' => 'club', 'type' => 'SINGLE', 'label' => self::name('النشاط', 'Activity'), 'required' => true, 'options' => [self::name('كرة القدم', 'Football'), self::name('الرسم', 'Drawing'), self::name('الروبوت', 'Robotics')]],
        ]]);
        $template = $this->send('/addons/certificates/templates', [
            'title' => self::name('شهادة تقدير', 'Certificate of merit'), 'body' => 'تشهد {{institution}} أن {{name}} تفوق في {{subject}}.', 'locale' => 'ar', 'signatory' => 'مديرة المدرسة',
        ])->id();
        $this->send('/addons/certificates', ['templateId' => $template, 'recipientIds' => [$this->layla, $this->mariam], 'fields' => ['subject' => 'الرياضيات']]);
    }

    private function leave(): void
    {
        $this->put('/addons/hr/settings', ['annualDays' => 21]);
        $day = $this->nextOpenDay($this->today->addDays(8));
        $ask = fn (string $staff, string $kind, int $days, string $reason): string => $this->api->post($this->asStaff($staff), '/addons/hr/leave-requests', [
            'kind' => $kind, 'from' => $day->toDateString(), 'to' => $day->addDays($days)->toDateString(), 'reason' => $reason,
        ])->id();
        $this->send('/addons/hr/leave-requests/'.$ask($this->mona, 'ANNUAL', 1, 'ظرف عائلي').'/review', ['decision' => 'APPROVE', 'comment' => 'موافق']);
        $this->send('/addons/hr/leave-requests/'.$ask($this->karim, 'UNPAID', 5, 'سفر').'/review', ['decision' => 'REJECT', 'comment' => 'فترة امتحانات']);
        $ask($this->ahmed, 'SICK', 0, 'كشف طبي');
    }

    private function followUp(): void
    {
        $this->api->post($this->asStaff($this->ahmed), '/improvement-plans', [
            'studentId' => $this->adam, 'startsOn' => $this->today->toDateString(), 'reviewsOn' => $this->today->addDays(30)->toDateString(), 'parentVisible' => true,
            'goals' => [['subjectId' => $this->subjects['MATH'], 'description' => self::name('إتقان جمع الكسور', 'Master adding fractions'), 'measure' => '٨ من ١٠ في الاختبار القصير', 'followUps' => [['dueOn' => $this->today->addDays(14)->toDateString()]]]],
        ]);
        foreach ($this->classA()->teaching as $subject => $t) {
            $this->api->post($this->asStaff($this->manager), '/observations', [
                'teacherId' => $t['teacher'], 'classSectionId' => $this->classA()->id, 'subjectId' => $this->subjects[$subject], 'observedOn' => $this->today->toDateString(),
                'scores' => ['planning' => mt_rand(3, 5), 'delivery' => mt_rand(3, 5)], 'notes' => 'عرض منظم ومشاركة جيدة',
            ]);
        }
        $survey = $this->send('/surveys', [
            'title' => self::name('رأيك في معلمك', 'About your teacher'), 'audience' => 'BOTH', 'opensOn' => $this->today->toDateString(), 'closesOn' => $this->today->addDays(21)->toDateString(),
            'questions' => [['key' => 'clear', 'text' => self::name('يشرح بوضوح', 'Explains clearly')], ['key' => 'fair', 'text' => self::name('يعامل الجميع بعدل', 'Is fair to everyone')]],
        ])->id();
        foreach (array_slice($this->classA()->pupils, 1, 8) as $p) {
            $this->api->post($this->asStudent($p->id), "/surveys/{$survey}/responses", ['subjectTeacherId' => $this->ahmed, 'answers' => ['clear' => mt_rand(3, 5), 'fair' => mt_rand(4, 5)]]);
        }
        $this->api->post($this->asPhone('+201000000007'), '/privacy/requests', ['kind' => 'ACCESS', 'subjectUserId' => $this->studentUser($this->layla), 'details' => 'نسخة من بيانات ابنتي']);
    }

    private function tutoring(): void
    {
        $offering = $this->send('/tutoring/offerings', [
            'branchId' => $this->branch, 'subjectId' => $this->subjects['MATH'], 'gradeNodeId' => $this->nodes['G7'], 'teacherId' => $this->ahmed, 'title' => self::name('مجموعة تقوية رياضيات', 'Maths support group'),
            'pricing' => 'PER_SESSION', 'price' => self::money(8_000), 'capacity' => 10, 'teacherSharePct' => 60, 'openToExternal' => false,
            'cancellationPolicy' => ['fullRefundHoursBefore' => 24, 'partialRefundHoursBefore' => 6, 'partialRefundPct' => 50],
        ])->id();
        $day = $this->today->addDays(2);
        while ($day->dayOfWeekIso !== 2) {
            $day = $day->addDay();
        }
        $first = $this->at($day, '15:00');
        $sessions = $this->send("/tutoring/offerings/{$offering}/sessions", array_map(static fn (int $w): array => [
            'startsAt' => Instant::toJson($first->addWeeks($w)), 'endsAt' => Instant::toJson($first->addWeeks($w)->addHour()),
        ], [0, 1, 2]))->items();
        $this->api->post($this->asPhone('+201000000007'), '/tutoring/bookings', ['sessionId' => $sessions[0]->id(), 'payAt' => 'CENTER', 'learnerId' => $this->layla]);
    }

    private function moves(): void
    {
        $b = new DemoGroup('G7-B', $this->classes['G7-B']);
        $gone = $this->student('زياد عمرو', 'Ziad Amr', $this->today->subYears(12)->subDays(100), false, $b);
        $this->send("/students/{$gone}/lifecycle", ['action' => 'WITHDRAW', 'effectiveOn' => $this->today->toDateString(), 'reason' => 'انتقال الأسرة إلى محافظة أخرى']);
        $moved = $this->student('هنا مصطفى', 'Hana Mostafa', $this->today->subYears(12)->subDays(120), true, $b);
        $this->send("/students/{$moved}/lifecycle", ['action' => 'TRANSFER_CLASS', 'effectiveOn' => $this->today->toDateString(), 'targetClassId' => $this->classes['G8-A'], 'reason' => 'طلب ولي الأمر']);
    }

    private function pools(): void
    {
        foreach ([['أسئلة اختيارية سريعة', 'Quick objective questions', array_slice($this->bank, 0, 6)], ['أسئلة تحتاج خطوات', 'Questions with working', array_slice($this->bank, 6)]] as [$ar, $en, $questions]) {
            $this->api->post($this->asStaff($this->ahmed), '/question-pools', ['subjectId' => $this->subjects['MATH'], 'name' => self::name($ar, $en), 'questionIds' => $questions]);
        }
    }

    private function substitution(): void
    {
        $sunday = $this->today->addDay();
        while ($sunday->dayOfWeekIso !== 7) {
            $sunday = $sunday->addDay();
        }
        // Every class has a lesson at every hour, so every class teacher is busy: the school keeps one in reserve.
        $reserve = $this->staff('شريف عوض', 'Sherif Awad', '+201000000990', 'معلم احتياط', 'teacher', ['MATH']);
        $this->send('/substitutions', ['entryId' => $this->mathOnSunday, 'onDate' => $sunday->toDateString(), 'substituteTeacherId' => $reserve, 'reason' => 'إجازة مرضية']);
    }

    private function reports(): void
    {
        $column = static fn (string $field, ?string $aggregation = null): array => ['field' => $field, ...($aggregation === null ? [] : ['aggregation' => $aggregation])];
        $save = fn (string $ar, string $en, string $source, array $columns, array $roles, array $more = []): DemoJson => $this->send('/reports', [
            'name' => self::name($ar, $en), 'source' => $source, 'columns' => $columns, 'sharedWithRoles' => $roles, ...$more,
        ]);
        $save('المتأخرات حسب الفصل', 'Overdue fees by class', 'invoices', [$column('class'), $column('number', 'COUNT'), $column('balance', 'SUM')], ['accountant', 'branch-manager'], [
            'groupBy' => ['class'], 'filters' => [['field' => 'status', 'op' => 'EQ', 'value' => 'OVERDUE']], 'sort' => [['field' => 'balance_sum', 'dir' => 'DESC']],
        ]);
        $save('التحصيل حسب طريقة الدفع', 'Collections by payment method', 'payments', [$column('method'), $column('amount', 'COUNT'), $column('amount', 'SUM')], ['accountant'], ['groupBy' => ['method']]);
        $save('الغياب والتأخير حسب الطالب', 'Absence by student', 'attendance', [$column('class'), $column('student'), $column('absences', 'SUM'), $column('minutesLate', 'SUM')], ['branch-manager', 'supervisor'], [
            'groupBy' => ['class', 'student'], 'sort' => [['field' => 'absences_sum', 'dir' => 'DESC']],
        ]);
        $save('نتائج المواد', 'Subject results', 'results', array_map(static fn (string $f): array => $column($f), ['student', 'subject', 'period', 'percent', 'grade', 'outcome']), ['supervisor']);
    }

    /** The school's own report card; every other paper prints in the built-in layout. */
    private function templates(): void
    {
        foreach ($this->get('/document-templates/kinds')->items() as $kind) {
            if ($kind->text('kind') === 'REPORT_CARD') {
                $this->send('/document-templates', [
                    'kind' => 'REPORT_CARD', 'locale' => 'ar', 'name' => 'شهادة المدرسة', 'isDefault' => true,
                    'html' => $kind->text('starters.ar.html')."\n<p class=\"motto\">العلم نور</p>", 'css' => $kind->text('starters.ar.css')."\n.motto { margin-top: 10mm; text-align: center; color: #243B8C; font-weight: 700; }",
                ]);
            }
        }
    }
}
