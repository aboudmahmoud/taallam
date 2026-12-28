<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Printing;

use App\Modules\Academic\AcademicApi;
use App\Modules\Assessment\Exams\ExamService;
use App\Modules\Assessment\Models\Exam;
use App\Modules\Assessment\Models\ExamQuestion;
use App\Modules\Assessment\Models\QuestionVersion;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Modules\Documents\Api\BuiltInPage;
use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Api\DocumentTemplatesApi;
use App\Modules\Documents\Api\Html;
use App\Modules\Documents\Api\RendererUnavailable;
use App\Modules\Documents\Api\RichDocHtml;
use App\Modules\Documents\Api\TrustedHtml;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Qr\QrImage;
use App\Platform\RichText\RichDocs;
use App\Platform\Search\ArabicNormalizer;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;

/**
 * Exam printing (Kotlin `ExamPrinting`, R13): the paper per variant, answer keys, the rubric, bubble sheets with a signed
 * QR, seating plans and hall lists, as PDF through the documents module or as Word for the paper, key and hall list.
 *
 * @phpstan-import-type ExamContent from ExamService
 *
 * @phpstan-type PrintRequest array{document: string, format: string, variants: list<string>, classIds: list<string>, roomIds: list<string>, mixClasses: bool, blankSheets: int}
 * @phpstan-type Seat array{roomId: string, seatNo: int, studentId: string, studentCode: string, studentName: array<string, string|null>, classId: string|null, className: array<string, string|null>|null, variant: string}
 * @phpstan-type SeatingRoom array{roomId: string, roomName: array<string, string|null>, capacity: int, seats: list<Seat>}
 * @phpstan-type SeatingPlan array{examId: string, rooms: list<SeatingRoom>, unseated: int}
 * @phpstan-type Variant array{label: string, seed: int, questions: list<array<string, mixed>>, key: list<array<string, mixed>>}
 * @phpstan-type SheetTarget array{variant: string, student: Seat|null}
 * @phpstan-type Bundle array{content: ExamContent, variants: list<Variant>, schoolName: string, branchName: string, subjectName: array<string, string|null>, gradeName: array<string, string|null>, images: array<string, string>, seating: SeatingPlan|null, sheets: list<SheetTarget>}
 * @phpstan-type Paper array{header: string, content: string, variant: string|null}
 */
final readonly class ExamPrinting
{
    public const array DOCUMENTS = ['EXAM', 'ANSWER_KEY', 'RUBRIC', 'BUBBLE_SHEETS', 'SEATING_PLAN', 'HALL_LIST'];

    public const array FORMATS = ['PDF', 'DOCX'];

    public const string DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public function __construct(
        private ExamService $exams,
        private AssessmentAccess $access,
        private AcademicApi $academic,
        private PeopleApi $people,
        private TenancyApi $tenancy,
        private FilesApi $files,
        private DocumentsApi $documents,
        private DocumentTemplatesApi $templates,
        private JobService $jobs,
        private SheetSigner $signer,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /**
     * Starts a print job (R13); the PDF or DOCX is stored as a generated file and linked from the job.
     *
     * @param  PrintRequest  $r
     */
    public function start(string $examId, array $r): JobView
    {
        if ($r['format'] === 'DOCX' && ! in_array($r['document'], ['EXAM', 'ANSWER_KEY', 'HALL_LIST'], true)) {
            throw new DomainProblem('format-unsupported', 'Word export is available for the exam paper, answer key and hall list');
        }
        TenantDB::transaction(fn (): array => $this->bundle($examId, $r));
        if ($r['format'] === 'PDF' && ! $this->documents->available()) {
            throw new RendererUnavailable;
        }
        $this->audit->record('exam.print', 'Exam', $examId, after: ['document' => $r['document'], 'format' => $r['format']]);

        return $this->jobs->start('assessment.print', new PrintWork($examId, $r));
    }

    /**
     * Renders and stores the printout (run by the job).
     *
     * @param  PrintRequest  $r
     */
    public function render(string $examId, array $r): string
    {
        $bundle = TenantDB::transaction(fn (): array => $this->bundle($examId, $r));
        [$bytes, $mime, $ext] = $r['format'] === 'DOCX'
            ? [$this->docx($bundle, $r), self::DOCX_MIME, 'docx']
            : [$this->documents->renderPdf($this->html($bundle, $r)), 'application/pdf', 'pdf'];
        $name = mb_substr($bundle['content']['exam']->title['ar'] ?? '', 0, 60).' - '.str_replace('_', '-', strtolower($r['document'])).'.'.$ext;

        return TenantDB::transaction(fn (): string => $this->files->store($name, $mime, FilePurpose::Generated, $bytes)->id);
    }

    /**
     * The seating plan as data, for previewing before printing.
     *
     * @param  PrintRequest  $r
     * @return SeatingPlan
     */
    public function seating(string $examId, array $r): array
    {
        return TenantDB::transaction(function () use ($examId, $r): array {
            $e = $this->exams->loadVisible($examId);
            if (! $this->exams->canPrint($e)) {
                throw new DomainProblem('print-not-allowed', 'This exam cannot be printed yet');
            }

            return $this->seat($e, $r, array_column($this->exams->storedOrGenerated($this->exams->content($e)), 'label'));
        });
    }

    // ─────────────── data ───────────────

    /**
     * @param  PrintRequest  $r
     * @return Bundle
     */
    public function bundle(string $examId, array $r): array
    {
        $e = $this->exams->loadVisible($examId);
        if (! $this->exams->canPrint($e)) {
            throw new DomainProblem('print-not-allowed', 'This exam cannot be printed yet');
        }
        $content = $this->exams->content($e);
        if ($content['questions'] === []) {
            throw new DomainProblem('exam-empty', 'The exam has no questions');
        }
        $all = $this->exams->storedOrGenerated($content);
        $chosen = $all;
        if ($r['variants'] !== []) {
            $chosen = array_values(array_filter($all, static fn (array $v): bool => in_array($v['label'], $r['variants'], true)));
            if (count($chosen) !== count(array_unique($r['variants']))) {
                throw new DomainProblem('invalid-variant', 'Unknown variant label');
            }
        }
        $tenant = $this->tenancy->tenantInfo($this->context->tenantId());
        $branch = null;
        foreach ($this->tenancy->branches() as $b) {
            if ($b->id === $e->branch_id) {
                $branch = $b;
            }
        }
        $labels = array_column($all, 'label');
        $seating = in_array($r['document'], ['SEATING_PLAN', 'HALL_LIST'], true) || ($r['document'] === 'BUBBLE_SHEETS' && $r['roomIds'] !== [])
            ? $this->seat($e, $r, $labels) : null;
        $sheets = $r['document'] === 'BUBBLE_SHEETS' ? $this->sheetTargets($r, array_column($chosen, 'label'), $seating) : [];

        return [
            'content' => $content, 'variants' => $chosen, 'schoolName' => $tenant->name['ar'] ?? '', 'branchName' => $branch->name['ar'] ?? '',
            'subjectName' => $this->academic->subject($e->subject_id)->name ?? ['ar' => ''], 'gradeName' => $this->academic->gradeNode($e->grade_node_id)->name ?? ['ar' => ''],
            'images' => $this->images($content), 'seating' => $seating, 'sheets' => $sheets,
        ];
    }

    /**
     * Images used by the questions and instructions, as data URIs (at most 5 MB each).
     *
     * @param  ExamContent  $content
     * @return array<string, string>
     */
    private function images(array $content): array
    {
        $ids = [...RichDocs::fileIds($content['exam']->instructions)];
        foreach ($content['versions'] as $v) {
            array_push($ids, ...RichDocs::fileIds($v->stem));
            foreach ($v->options as $o) {
                array_push($ids, ...RichDocs::fileIds($o['body']));
            }
        }
        foreach ($content['sections'] as $s) {
            array_push($ids, ...RichDocs::fileIds($s->instructions));
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->files->infos($ids) as $id => $info) {
            if (! str_starts_with($info->mime, 'image/') || ($info->size ?? 0) > 5_000_000) {
                continue;
            }
            try {
                $stream = $this->files->open($id);
                $bytes = (string) stream_get_contents($stream);
                fclose($stream);
                $out[$id] = 'data:'.$info->mime.';base64,'.base64_encode($bytes);
            } catch (\Throwable) {
                // A missing image prints as its placeholder.
            }
        }

        return $out;
    }

    /**
     * The students of the classes, each class in name order.
     *
     * @param  list<string>  $classIds
     * @return list<Seat>
     */
    private function students(array $classIds): array
    {
        if ($classIds === []) {
            throw new DomainProblem('classes-required', 'Choose the classes sitting the exam');
        }
        $classes = $this->academic->classes($classIds);
        foreach ($classIds as $id) {
            if (! isset($classes[$id])) {
                throw new DomainProblem('invalid-class', 'Unknown class');
            }
        }
        $rosters = $this->people->rosters($classIds, $this->access->today());
        $summaries = [];
        foreach ($this->people->studentSummaries(array_values(array_unique(array_merge([], ...array_values($rosters))))) as $s) {
            $summaries[$s->id] = $s;
        }
        $out = [];
        foreach ($classIds as $cid) {
            $list = array_values(array_filter(array_map(static fn (string $id) => $summaries[$id] ?? null, $rosters[$cid] ?? [])));
            usort($list, static fn ($a, $b): int => strcmp(ArabicNormalizer::text($a->fullName['ar'] ?? ''), ArabicNormalizer::text($b->fullName['ar'] ?? '')));
            foreach ($list as $s) {
                $out[] = [
                    'roomId' => '00000000-0000-0000-0000-000000000000', 'seatNo' => 0, 'studentId' => $s->id, 'studentCode' => $s->studentCode, 'studentName' => $s->fullName,
                    'classId' => $cid, 'className' => $classes[$cid]->name, 'variant' => '',
                ];
            }
        }

        return $out;
    }

    /**
     * Seats the classes' students in the halls in order, neighbours on different variants.
     *
     * @param  PrintRequest  $r
     * @param  list<string>  $labels
     * @return SeatingPlan
     */
    private function seat(Exam $e, array $r, array $labels): array
    {
        if ($r['roomIds'] === []) {
            throw new DomainProblem('rooms-required', 'Choose the exam halls');
        }
        $rooms = $this->academic->rooms($r['roomIds']);
        foreach ($r['roomIds'] as $id) {
            $room = $rooms[$id] ?? throw new DomainProblem('invalid-room', 'Unknown hall');
            if ($room->branchId !== $e->branch_id) {
                throw new DomainProblem('invalid-room', 'The hall is in another branch');
            }
            if (($room->capacity ?? 0) <= 0) {
                throw new DomainProblem('room-capacity-missing', "Set the hall's capacity first", ['roomId' => $id]);
            }
        }
        $list = $this->students($r['classIds']);
        if ($r['mixClasses']) {
            $queues = [];
            foreach ($list as $s) {
                $queues[$s['classId']][] = $s;
            }
            $queues = array_values($queues);
            $mixed = [];
            for ($i = 0; count($mixed) < count($list); $i++) {
                foreach ($queues as $q) {
                    if (isset($q[$i])) {
                        $mixed[] = $q[$i];
                    }
                }
            }
            $list = $mixed;
        }
        $capacity = array_sum(array_map(static fn (string $id): int => $rooms[$id]->capacity ?? 0, $r['roomIds']));
        if ($capacity < count($list)) {
            throw new DomainProblem('not-enough-seats', "The halls seat {$capacity} of ".count($list).' students', ['capacity' => $capacity, 'students' => count($list)]);
        }
        $n = 0;
        $plan = [];
        foreach ($r['roomIds'] as $id) {
            $room = $rooms[$id];
            $seats = [];
            for ($seatNo = 1; $seatNo <= ($room->capacity ?? 0) && $n < count($list); $seatNo++) {
                $seats[] = [...$list[$n], 'roomId' => $id, 'seatNo' => $seatNo, 'variant' => $labels[$n % count($labels)]];
                $n++;
            }
            if ($seats !== []) {
                $plan[] = ['roomId' => $id, 'roomName' => $room->name, 'capacity' => $room->capacity ?? 0, 'seats' => $seats];
            }
        }

        return ['examId' => $e->id, 'rooms' => $plan, 'unseated' => 0];
    }

    /**
     * @param  PrintRequest  $r
     * @param  list<string>  $labels
     * @param  SeatingPlan|null  $seating
     * @return list<SheetTarget>
     */
    private function sheetTargets(array $r, array $labels, ?array $seating): array
    {
        if ($r['blankSheets'] < 0 || $r['blankSheets'] > 500) {
            throw new DomainProblem('invalid-request', 'Up to 500 blank sheets');
        }
        $named = [];
        if ($seating !== null) {
            foreach ($seating['rooms'] as $room) {
                foreach ($room['seats'] as $s) {
                    if (in_array($s['variant'], $labels, true)) {
                        $named[] = ['variant' => $s['variant'], 'student' => $s];
                    }
                }
            }
        } elseif ($r['classIds'] !== []) {
            foreach ($this->students($r['classIds']) as $i => $s) {
                $named[] = ['variant' => $labels[$i % count($labels)], 'student' => $s];
            }
        }
        $blank = [];
        foreach ($labels as $l) {
            for ($i = 0; $i < $r['blankSheets']; $i++) {
                $blank[] = ['variant' => $l, 'student' => null];
            }
        }
        if ($named === [] && $blank === []) {
            throw new DomainProblem('classes-required', 'Choose classes, or ask for blank sheets');
        }
        if (count($named) + count($blank) > 3000) {
            throw new DomainProblem('invalid-request', 'At most 3000 sheets per print');
        }

        return [...$named, ...$blank];
    }

    // ─────────────── HTML ───────────────

    /**
     * @param  Bundle  $b
     * @param  PrintRequest  $r
     */
    public function html(array $b, array $r): string
    {
        $e = $b['content']['exam'];
        $t = new Texts($e->lang);
        $css = self::EXAM_CSS.$this->draftCss($e, $t);

        return match ($r['document']) {
            'EXAM' => $this->laidOut(DocumentKind::Exam, $b, array_map(fn (array $v): array => $this->examPaper($b, $v, $t), $b['variants']), $css),
            'ANSWER_KEY' => $this->laidOut(DocumentKind::AnswerKey, $b, array_map(fn (array $v): array => $this->answerKey($b, $v, $t), $b['variants']), $css),
            'RUBRIC' => $this->laidOut(DocumentKind::Rubric, $b, [$this->rubric($b, $t)], self::EXAM_CSS),
            'BUBBLE_SHEETS' => $this->documents->page($e->title['ar'] ?? '', $e->lang, implode('', array_map(fn (array $s): string => $this->bubbleSheet($b, $s, $t), $b['sheets'])), self::SHEET_CSS, false),
            'SEATING_PLAN' => $this->laidOut(DocumentKind::SeatingPlan, $b, $this->seatingPlan($b, $t), self::EXAM_CSS.self::SEATING_CSS, true),
            default => $this->laidOut(DocumentKind::HallList, $b, $this->hallLists($b, $t), self::EXAM_CSS),
        };
    }

    /**
     * The institution's template for this paper when it has one, else the built-in page.
     *
     * @param  Bundle  $b
     * @param  list<Paper>  $papers
     */
    private function laidOut(DocumentKind $kind, array $b, array $papers, string $css, bool $landscape = false): string
    {
        $e = $b['content']['exam'];
        $pick = static fn (?array $l): ?string => $l === null ? null : ($e->lang === 'en' ? ($l['en'] ?? $l['ar'] ?? null) : ($l['ar'] ?? null));
        $common = [
            'title' => $pick($e->title), 'subject' => $pick($b['subjectName']), 'grade' => $pick($b['gradeName']), 'term' => $pick($e->term_label), 'branch' => $b['branchName'],
            'durationMin' => $e->duration_min, 'totalMarks' => self::num($e->total_marks), 'heldOn' => $e->held_on?->toDateString(),
        ];
        $body = implode('', array_map(static fn (array $p): string => '<div class="paper">'.$p['header'].$p['content'].'</div>', $papers));

        return $this->templates->page($kind, $e->title['ar'] ?? '', $e->lang, new BuiltInPage($body, $css, landscape: $landscape), array_map(static fn (array $p): array => [
            ...$common, 'variant' => $p['variant'], 'header' => new TrustedHtml($p['header']), 'content' => new TrustedHtml('<div class="paper">'.$p['content'].'</div>'),
        ], $papers));
    }

    /** @param array<string, string|null>|null $l */
    private static function text(?array $l, string $lang): string
    {
        return Html::esc($l === null ? null : ($lang === 'en' ? ($l['en'] ?? $l['ar'] ?? null) : ($l['ar'] ?? null)));
    }

    /** @param Bundle $b */
    private function header(array $b, Texts $t, ?string $variant, string $extra = ''): string
    {
        $e = $b['content']['exam'];
        $term = $e->term_label === null ? '' : '<br>'.self::text($e->term_label, $e->lang);
        $held = $e->held_on === null ? '' : '<br>'.$t->w('date').': '.$e->held_on->toDateString();
        $v = $variant === null ? '' : '<br><b>'.$t->w('variant').' '.$variant.'</b>';

        return '<table class="head"><tr>'
            .'<td class="h-school">'.Html::esc($b['schoolName']).'<br>'.Html::esc($b['branchName']).$term.'</td>'
            .'<td class="h-title"><div class="title">'.self::text($e->title, $e->lang).'</div>'.$t->w('subject').': '.self::text($b['subjectName'], $e->lang)
            .' — '.$t->w('grade').': '.self::text($b['gradeName'], $e->lang).$extra.'</td>'
            .'<td class="h-meta">'.$t->w('duration').': '.$e->duration_min.' '.$t->w('minutes').'<br>'.$t->w('total').': '.self::num($e->total_marks).' '.$t->w('marks').$held.$v.'</td>'
            .'</tr></table>';
    }

    /** @param Bundle $b */
    private static function imagesOf(array $b): Closure
    {
        $images = $b['images'];

        return static fn (string $id): ?string => $images[$id] ?? null;
    }

    /**
     * @param  Bundle  $b
     * @param  Variant  $v
     * @return Paper
     */
    private function examPaper(array $b, array $v, Texts $t): array
    {
        $c = $b['content'];
        $e = $c['exam'];
        $images = self::imagesOf($b);
        $eqById = self::byId($c['questions']);
        $label = count($b['variants']) > 1 || $e->variant_count > 1 ? $v['label'] : null;
        $sb = '<table class="student"><tr><td>'.$t->w('name').': ……………………………………………</td><td>'.$t->w('klass').': ……………</td><td>'.$t->w('seat').': ……………</td></tr></table>';
        if ($e->instructions !== null) {
            $sb .= '<div class="instructions">'.RichDocHtml::render($e->instructions, $images).'</div>';
        }
        $bySection = [];
        foreach ($v['questions'] as $vq) {
            $eq = $eqById[self::str($vq['examQuestionId'] ?? null)] ?? null;
            if ($eq !== null) {
                $bySection[$eq->section_id][] = $vq;
            }
        }
        foreach ($c['sections'] as $s) {
            $qs = $bySection[$s->id] ?? [];
            if ($qs === []) {
                continue;
            }
            $marks = BigDecimal::zero();
            foreach ($qs as $vq) {
                $marks = $marks->plus($eqById[self::str($vq['examQuestionId'])]->marks);
            }
            $sb .= '<section><h2>'.self::text($s->title, $e->lang).' <span class="sec-marks">('.self::num((string) $marks).' '.$t->w('marks').')</span></h2>';
            if ($s->instructions !== null) {
                $sb .= '<div class="instructions">'.RichDocHtml::render($s->instructions, $images).'</div>';
            }
            foreach ($qs as $vq) {
                $sb .= $this->question($b, $eqById[self::str($vq['examQuestionId'])], $vq, $t);
            }
            $sb .= '</section>';
        }
        $sb .= '<p class="end">'.$t->w('end').'</p>';

        return ['header' => $this->header($b, $t, $label), 'content' => $sb, 'variant' => $label];
    }

    /**
     * @param  Bundle  $b
     * @param  array<string, mixed>  $vq
     */
    private function question(array $b, ExamQuestion $eq, array $vq, Texts $t): string
    {
        $v = $b['content']['versions'][$eq->question_version_id];
        $images = self::imagesOf($b);
        $number = self::int($vq['number'] ?? 0);
        $sb = '<div class="q" data-q="'.$number.'"><div class="q-head"><span class="q-num">'.$number.'.</span><div class="q-stem">'
            .RichDocHtml::render($v->stem, $images).'</div><span class="q-marks">('.self::num($eq->marks).')</span></div>';
        $spec = $v->answer_spec ?? [];
        switch ($v->type) {
            case 'SINGLE_CHOICE':
            case 'MULTIPLE_CHOICE':
                $sb .= '<ol class="opts">';
                foreach (self::ints($vq['options'] ?? []) as $i => $orig) {
                    $sb .= '<li><span class="letter">'.$t->letter($i).')</span> '.RichDocHtml::inline($v->options[$orig]['body'] ?? null, $images).'</li>';
                }
                $sb .= '</ol>';
                break;
            case 'TRUE_FALSE':
                $sb .= '<div class="tf">(&nbsp;&nbsp;&nbsp;&nbsp;)</div>';
                break;
            case 'MATCHING':
                $pairs = self::pairs($spec);
                $items = self::ints($vq['items'] ?? []);
                $sb .= '<table class="match"><tr><th>'.$t->w('colA').'</th><th></th><th>'.$t->w('colB').'</th></tr>';
                foreach ($pairs as $i => $p) {
                    $right = $pairs[$items[$i] ?? $i]['right'] ?? null;
                    $sb .= '<tr><td>'.($i + 1).'. '.Html::esc($p['left']).'</td><td class="ans-cell">(&nbsp;&nbsp;&nbsp;&nbsp;)</td><td>'.$t->letter($i).') '.Html::esc($right).'</td></tr>';
                }
                $sb .= '</table>';
                break;
            case 'ORDERING':
                $items = self::strings($spec['items'] ?? []);
                $sb .= '<ol class="order">';
                foreach (self::ints($vq['items'] ?? []) as $i => $orig) {
                    $sb .= '<li><span class="box"></span> '.$t->letter($i).') '.Html::esc($items[$orig] ?? '').'</li>';
                }
                $sb .= '</ol>';
                break;
            case 'FILL_BLANK':
                break;
            case 'NUMERIC':
            case 'SHORT_ANSWER':
                $sb .= self::lines($eq->answer_lines ?? 1);
                break;
            default:
                $sb .= self::lines($eq->answer_lines ?? self::essayLines($eq));
        }

        return $sb.'</div>';
    }

    private static function essayLines(ExamQuestion $eq): int
    {
        return max(4, min(30, (BigDecimal::of($eq->marks)->toScale(0, RoundingMode::Down)->toInt()) * 2));
    }

    private static function lines(int $n): string
    {
        return $n <= 0 ? '' : '<div class="lines" style="height:'.($n * 9).'mm"></div>';
    }

    /**
     * @param  Bundle  $b
     * @param  Variant  $v
     * @return Paper
     */
    private function answerKey(array $b, array $v, Texts $t): array
    {
        $c = $b['content'];
        $eqById = self::byId($c['questions']);
        $sb = '<table class="key"><tr><th>'.$t->w('number').'</th><th>'.$t->w('answer').'</th><th>'.$t->w('marks').'</th></tr>';
        foreach ($v['key'] as $k) {
            $version = $c['versions'][$eqById[self::str($k['examQuestionId'] ?? null)]->question_version_id];
            $sb .= '<tr><td>'.self::int($k['number'] ?? 0).'</td><td>'.Html::esc($this->answerText($k, $version, $t)).'</td><td>'.self::num(self::scalar($k['marks'] ?? 0)).'</td></tr>';
        }
        $sb .= '</table>';

        return ['header' => $this->header($b, $t, $v['label'], '<br><b>'.$t->w('answerKey').'</b>'), 'content' => $sb, 'variant' => $v['label']];
    }

    /** @param array<string, mixed> $k */
    public function answerText(array $k, QuestionVersion $v, Texts $t): string
    {
        $a = is_array($k['answer'] ?? null) ? $k['answer'] : [];
        $sep = $t->w('listSep');

        return match (self::str($k['type'] ?? null)) {
            'SINGLE_CHOICE', 'MULTIPLE_CHOICE' => implode($sep, array_map($t->letter(...), self::ints($k['correct'] ?? []))),
            'TRUE_FALSE' => ($a['value'] ?? null) === true ? $t->w('trueWord') : $t->w('falseWord'),
            'NUMERIC' => self::scalar($a['value'] ?? '')
                .((is_int($a['tolerance'] ?? null) || is_float($a['tolerance'] ?? null)) && $a['tolerance'] > 0 ? ' ± '.self::scalar($a['tolerance']) : '')
                .(is_string($a['unit'] ?? null) ? ' '.$a['unit'] : ''),
            'FILL_BLANK' => implode(' | ', array_map(static fn (mixed $alts): string => implode(' / ', self::strings($alts)), is_array($a['blanks'] ?? null) ? $a['blanks'] : [])),
            'SHORT_ANSWER' => ($s = implode(' / ', self::strings($a['accepted'] ?? []))) === '' ? $t->w('manual') : $s,
            'MATCHING' => implode($sep, array_map(static fn (int $left, int $letter): string => ($left + 1).' ← '.$t->letter($letter), array_keys(self::ints($k['sequence'] ?? [])), self::ints($k['sequence'] ?? []))),
            'ORDERING' => implode($sep, array_map($t->letter(...), self::ints($k['sequence'] ?? []))),
            default => $v->rubric !== null ? $t->w('seeRubric') : $t->w('manual'),
        };
    }

    /**
     * @param  Bundle  $b
     * @return Paper
     */
    private function rubric(array $b, Texts $t): array
    {
        $c = $b['content'];
        $first = $b['variants'][0] ?? null;
        if ($first === null) {
            return ['header' => '', 'content' => '', 'variant' => null];
        }
        $eqById = self::byId($c['questions']);
        $images = self::imagesOf($b);
        $sb = '';
        $any = false;
        foreach ($first['questions'] as $vq) {
            $eq = $eqById[self::str($vq['examQuestionId'] ?? null)];
            $v = $c['versions'][$eq->question_version_id];
            if (! in_array($v->type, ['ESSAY', 'SHORT_ANSWER'], true)) {
                continue;
            }
            $any = true;
            $sb .= '<div class="q"><div class="q-head"><span class="q-num">'.self::int($vq['number'] ?? 0).'.</span><div class="q-stem">'
                .RichDocHtml::render($v->stem, $images).'</div><span class="q-marks">('.self::num($eq->marks).')</span></div>';
            $criteria = array_values(array_filter(is_array($v->rubric['criteria'] ?? null) ? $v->rubric['criteria'] : [], is_array(...)));
            if ($criteria === []) {
                $sb .= '<p>'.$t->w('noRubric').'</p>';
            } else {
                // Criteria marks are scaled when the exam gives the question other marks than its default.
                $scale = (float) $eq->marks / max(0.000001, (float) $v->default_marks);
                $sb .= '<table class="key"><tr><th>'.$t->w('criterion').'</th><th>'.$t->w('description').'</th><th>'.$t->w('marks').'</th></tr>';
                foreach ($criteria as $cr) {
                    $m = (is_int($cr['marks'] ?? null) || is_float($cr['marks'] ?? null) ? (float) $cr['marks'] : 0.0) * $scale;
                    $sb .= '<tr><td>'.Html::esc(is_string($cr['title'] ?? null) ? $cr['title'] : null).'</td><td>'.Html::esc(is_string($cr['description'] ?? null) ? $cr['description'] : null)
                        .'</td><td>'.self::num((string) BigDecimal::of(sprintf('%.10F', $m))).'</td></tr>';
                }
                $sb .= '</table>';
            }
            $sb .= '</div>';
        }
        if (! $any) {
            $sb .= '<p>'.$t->w('noEssays').'</p>';
        }

        return ['header' => $this->header($b, $t, null, '<br><b>'.$t->w('rubric').'</b>'), 'content' => $sb, 'variant' => null];
    }

    /**
     * @param  Bundle  $b
     * @param  SheetTarget  $s
     */
    private function bubbleSheet(array $b, array $s, Texts $t): string
    {
        $c = $b['content'];
        $e = $c['exam'];
        $variant = array_values(array_filter($b['variants'], static fn (array $v): bool => $v['label'] === $s['variant']))[0];
        $eqById = self::byId($c['questions']);
        $st = $s['student'];
        $qr = QrImage::dataUri($this->signer->sign($this->context->tenantId(), $e->id, $s['variant'], $st['studentId'] ?? null), margin: 4, modulePx: 8);
        $sb = '<div class="sheet"><div class="mark tl"></div><div class="mark tr"></div><div class="mark bl"></div><div class="mark br"></div>'
            .'<img class="qr" src="'.$qr.'" alt="">'
            .'<div class="sheet-head"><div class="title">'.self::text($e->title, $e->lang).'</div>'
            .'<div>'.Html::esc($b['schoolName']).' — '.self::text($b['subjectName'], $e->lang).'</div>'
            .'<div>'.$t->w('name').': '.($st === null ? '……………………………………' : self::text($st['studentName'], $e->lang)).'</div>'
            .'<div>'.$t->w('code').': <span dir="ltr">'.($st === null ? '……………' : Html::esc($st['studentCode'])).'</span> — '.$t->w('klass').': '
            .($st === null || $st['className'] === null ? '……' : self::text($st['className'], $e->lang))
            .($st !== null && $st['seatNo'] > 0 ? ' — '.$t->w('seat').': '.$st['seatNo'] : '').'</div>'
            .'<div class="variant">'.$t->w('variant').' '.$s['variant'].'</div></div><div class="grid">';
        foreach ($variant['questions'] as $vq) {
            $v = $c['versions'][$eqById[self::str($vq['examQuestionId'] ?? null)]->question_version_id];
            $choices = match ($v->type) {
                'SINGLE_CHOICE', 'MULTIPLE_CHOICE' => array_map($t->letter(...), array_keys(self::ints($vq['options'] ?? []))),
                'TRUE_FALSE' => [$t->w('trueShort'), $t->w('falseShort')],
                default => null,
            };
            if ($choices === null) {
                continue;
            }
            $sb .= '<div class="row"><span class="rn">'.self::int($vq['number'] ?? 0).'</span>'.implode('', array_map(static fn (string $l): string => '<span class="bubble">'.$l.'</span>', $choices)).'</div>';
        }

        return $sb.'</div><div class="sheet-foot">'.$t->w('sheetHint').'</div></div>';
    }

    /**
     * @param  Bundle  $b
     * @return list<Paper>
     */
    private function seatingPlan(array $b, Texts $t): array
    {
        $e = $b['content']['exam'];

        return array_map(fn (array $room): array => [
            'header' => $this->header($b, $t, null, '<br><b>'.$t->w('seatingPlan').': '.self::text($room['roomName'], $e->lang).'</b>'),
            'content' => '<div class="seats">'.implode('', array_map(static fn (array $s): string => '<div class="seat"><div class="seat-no">'.$s['seatNo'].'</div><div>'
                .self::text($s['studentName'], $e->lang).'</div><div class="small">'.self::text($s['className'], $e->lang).' — '.$t->w('variant').' '.$s['variant'].'</div></div>', $room['seats'])).'</div>',
            'variant' => null,
        ], $b['seating']['rooms'] ?? []);
    }

    /**
     * @param  Bundle  $b
     * @return list<Paper>
     */
    private function hallLists(array $b, Texts $t): array
    {
        $e = $b['content']['exam'];

        return array_map(fn (array $room): array => [
            'header' => $this->header($b, $t, null, '<br><b>'.$t->w('hallList').': '.self::text($room['roomName'], $e->lang).' ('.count($room['seats']).')</b>'),
            'content' => '<table class="key"><tr><th>'.$t->w('seat').'</th><th>'.$t->w('code').'</th><th>'.$t->w('name').'</th><th>'.$t->w('klass').'</th><th>'.$t->w('variant')
                .'</th><th>'.$t->w('signature').'</th></tr>'.implode('', array_map(static fn (array $s): string => '<tr><td>'.$s['seatNo'].'</td><td dir="ltr">'.Html::esc($s['studentCode'])
                .'</td><td>'.self::text($s['studentName'], $e->lang).'</td><td>'.self::text($s['className'], $e->lang).'</td><td>'.$s['variant'].'</td><td class="sign"></td></tr>', $room['seats']))
                .'</table><p class="invigilator">'.$t->w('invigilator').': ……………………………… '.$t->w('signature').': ………………</p>',
            'variant' => null,
        ], $b['seating']['rooms'] ?? []);
    }

    private function draftCss(Exam $e, Texts $t): string
    {
        return $e->status === 'APPROVED' ? '' : 'body::before { content: "'.$t->w('draft').'"; position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 72pt; '
            .'color: rgba(0,0,0,0.08); transform: rotate(-30deg); z-index: 0; }';
    }

    // ─────────────── DOCX ───────────────

    /**
     * @param  Bundle  $b
     * @param  PrintRequest  $r
     */
    public function docx(array $b, array $r): string
    {
        $c = $b['content'];
        $e = $c['exam'];
        $t = new Texts($e->lang);
        $doc = new DocxBuilder($e->lang === 'ar');
        $plain = static fn (?array $l): string => $l === null ? '' : (string) ($e->lang === 'en' ? ($l['en'] ?? $l['ar'] ?? '') : ($l['ar'] ?? ''));
        $headerBlock = function (?string $variant, ?string $subtitle) use ($doc, $b, $e, $t, $plain): void {
            $doc->para($b['schoolName'].(trim($b['branchName']) === '' ? '' : ' — '.$b['branchName']), bold: true, center: true);
            $doc->para($plain($e->title), bold: true, size: 15, center: true);
            $doc->para($t->w('subject').': '.$plain($b['subjectName']).' — '.$t->w('grade').': '.$plain($b['gradeName']).' — '.$t->w('duration').': '.$e->duration_min.' '
                .$t->w('minutes').' — '.$t->w('total').': '.self::num($e->total_marks).' '.$t->w('marks'), center: true);
            if ($variant !== null) {
                $doc->para($t->w('variant').' '.$variant, bold: true, center: true);
            }
            if ($subtitle !== null) {
                $doc->para($subtitle, bold: true, center: true);
            }
        };
        $eqById = self::byId($c['questions']);
        $first = true;
        switch ($r['document']) {
            case 'EXAM':
                foreach ($b['variants'] as $v) {
                    if (! $first) {
                        $doc->para('', pageBreak: true);
                    }
                    $first = false;
                    $headerBlock($e->variant_count > 1 ? $v['label'] : null, null);
                    $doc->para($t->w('name').': ………………………………   '.$t->w('klass').': ………   '.$t->w('seat').': ………');
                    if ($e->instructions !== null) {
                        $doc->para(RichDocs::plainText($e->instructions));
                    }
                    $bySection = [];
                    foreach ($v['questions'] as $vq) {
                        $bySection[$eqById[self::str($vq['examQuestionId'] ?? null)]->section_id][] = $vq;
                    }
                    foreach ($c['sections'] as $s) {
                        $qs = $bySection[$s->id] ?? [];
                        if ($qs === []) {
                            continue;
                        }
                        $doc->para($plain($s->title), bold: true, size: 13);
                        foreach ($qs as $vq) {
                            $eq = $eqById[self::str($vq['examQuestionId'])];
                            $ver = $c['versions'][$eq->question_version_id];
                            $doc->para(self::int($vq['number'] ?? 0).'. '.self::docText($ver->stem).' ('.self::num($eq->marks).')');
                            $spec = $ver->answer_spec ?? [];
                            switch ($ver->type) {
                                case 'SINGLE_CHOICE':
                                case 'MULTIPLE_CHOICE':
                                    foreach (self::ints($vq['options'] ?? []) as $i => $orig) {
                                        $doc->para('    '.$t->letter($i).') '.self::docText($ver->options[$orig]['body'] ?? null));
                                    }
                                    break;
                                case 'TRUE_FALSE':
                                    $doc->para('    (      )');
                                    break;
                                case 'MATCHING':
                                    $pairs = self::pairs($spec);
                                    $items = self::ints($vq['items'] ?? []);
                                    $doc->table([$t->w('colA'), '', $t->w('colB')], array_map(static fn (int $i): array => [
                                        ($i + 1).'. '.$pairs[$i]['left'], '(    )', $t->letter($i).') '.($pairs[$items[$i] ?? $i]['right'] ?? ''),
                                    ], array_keys($pairs)));
                                    break;
                                case 'ORDERING':
                                    $list = self::strings($spec['items'] ?? []);
                                    foreach (self::ints($vq['items'] ?? []) as $i => $orig) {
                                        $doc->para('    [   ] '.$t->letter($i).') '.($list[$orig] ?? ''));
                                    }
                                    break;
                                case 'FILL_BLANK':
                                    break;
                                default:
                                    $n = $eq->answer_lines ?? ($ver->type === 'ESSAY' ? self::essayLines($eq) : 1);
                                    for ($i = 0; $i < $n; $i++) {
                                        $doc->para('……………………………………………………………………………………………………');
                                    }
                            }
                        }
                    }
                }
                break;
            case 'ANSWER_KEY':
                foreach ($b['variants'] as $v) {
                    if (! $first) {
                        $doc->para('', pageBreak: true);
                    }
                    $first = false;
                    $headerBlock($v['label'], $t->w('answerKey'));
                    $doc->table([$t->w('number'), $t->w('answer'), $t->w('marks')], array_map(fn (array $k): array => [
                        (string) self::int($k['number'] ?? 0), $this->answerText($k, $c['versions'][$eqById[self::str($k['examQuestionId'] ?? null)]->question_version_id], $t),
                        self::num(self::scalar($k['marks'] ?? 0)),
                    ], $v['key']));
                }
                break;
            case 'HALL_LIST':
                foreach ($b['seating']['rooms'] ?? [] as $room) {
                    if (! $first) {
                        $doc->para('', pageBreak: true);
                    }
                    $first = false;
                    $headerBlock(null, $t->w('hallList').': '.$plain($room['roomName']).' ('.count($room['seats']).')');
                    $doc->table([$t->w('seat'), $t->w('code'), $t->w('name'), $t->w('klass'), $t->w('variant'), $t->w('signature')], array_map(static fn (array $s): array => [
                        (string) $s['seatNo'], $s['studentCode'], $plain($s['studentName']), $plain($s['className']), $s['variant'], '',
                    ], $room['seats']));
                }
                break;
            default:
                throw new DomainProblem('format-unsupported', 'Word export is not available for this document');
        }

        return $doc->bytes();
    }

    /**
     * Plain text with equations as their LaTeX between \( \), since Word has no KaTeX.
     *
     * @param  array<array-key, mixed>|null  $doc
     */
    public static function docText(?array $doc): string
    {
        $sb = '';
        $walk = static function (mixed $n) use (&$walk, &$sb): void {
            if (! is_array($n)) {
                return;
            }
            $children = is_array($n['content'] ?? null) ? $n['content'] : [];
            switch ($n['type'] ?? null) {
                case 'text':
                    $sb .= is_string($n['text'] ?? null) ? $n['text'] : '';
                    break;
                case 'mathInline':
                case 'mathBlock':
                    $latex = is_array($n['attrs'] ?? null) && is_string($n['attrs']['latex'] ?? null) ? $n['attrs']['latex'] : '';
                    $sb .= ' \\('.$latex.'\\) ';
                    break;
                case 'hardBreak':
                    $sb .= ' ';
                    break;
                case 'paragraph':
                    if ($sb !== '') {
                        $sb .= ' ';
                    }
                    foreach ($children as $ch) {
                        $walk($ch);
                    }
                    break;
                default:
                    foreach ($children as $ch) {
                        $walk($ch);
                    }
            }
        };
        $walk($doc);

        return trim($sb);
    }

    /** A decimal without trailing zeros (Kotlin `num`). */
    public static function num(string|int|float $v): string
    {
        return (string) BigDecimal::of(is_float($v) ? sprintf('%.10F', $v) : $v)->strippedOfTrailingZeros();
    }

    /**
     * @param  list<ExamQuestion>  $qs
     * @return array<string, ExamQuestion>
     */
    private static function byId(array $qs): array
    {
        $out = [];
        foreach ($qs as $q) {
            $out[$q->id] = $q;
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $spec
     * @return list<array{left: string, right: string|null}>
     */
    private static function pairs(array $spec): array
    {
        $out = [];
        foreach (is_array($spec['pairs'] ?? null) ? $spec['pairs'] : [] as $p) {
            if (is_array($p)) {
                $out[] = ['left' => is_string($p['left'] ?? null) ? $p['left'] : '', 'right' => is_string($p['right'] ?? null) ? $p['right'] : null];
            }
        }

        return $out;
    }

    /** @return list<int> */
    private static function ints(mixed $v): array
    {
        return is_array($v) ? array_values(array_map(self::int(...), $v)) : [];
    }

    /** @return list<string> */
    private static function strings(mixed $v): array
    {
        return is_array($v) ? array_values(array_map(static fn (mixed $x): string => is_scalar($x) ? (string) $x : '', $v)) : [];
    }

    private static function int(mixed $v): int
    {
        return is_int($v) ? $v : (is_numeric($v) ? (int) $v : 0);
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private static function scalar(mixed $v): string
    {
        return match (true) {
            is_float($v) => self::num($v),
            is_int($v), is_string($v) => (string) $v,
            is_bool($v) => $v ? 'true' : 'false',
            default => '',
        };
    }

    public const string EXAM_CSS = <<<'CSS'
.paper { break-after: page; position: relative; z-index: 1; }
.paper:last-child { break-after: auto; }
table.head { width: 100%; border-collapse: collapse; border: 1.5px solid #000; margin-bottom: 6pt; }
table.head td { padding: 4pt 6pt; vertical-align: middle; font-size: 10.5pt; }
.h-title { text-align: center; } .h-title .title { font-size: 15pt; font-weight: bold; }
.h-meta { text-align: end; white-space: nowrap; }
table.student { width: 100%; margin: 4pt 0 8pt; } table.student td { padding: 2pt 0; }
.instructions { border: 1px dashed #777; padding: 4pt 8pt; margin-bottom: 8pt; font-size: 10.5pt; }
section h2 { font-size: 12.5pt; margin: 10pt 0 4pt; border-bottom: 1px solid #000; break-after: avoid; }
.sec-marks { font-weight: normal; font-size: 10.5pt; }
.q { break-inside: avoid; margin: 0 0 8pt; }
.q-head { display: flex; gap: 6pt; align-items: baseline; }
.q-num { font-weight: bold; min-width: 18pt; } .q-stem { flex: 1; } .q-marks { font-size: 9.5pt; white-space: nowrap; }
ol.opts { list-style: none; margin: 3pt 0 0; padding-inline-start: 24pt; display: flex; flex-wrap: wrap; gap: 3pt 18pt; }
ol.opts li { min-width: 40%; } .letter { font-weight: bold; }
.tf { text-align: end; font-weight: bold; }
table.match { border-collapse: collapse; margin-inline-start: 24pt; } table.match td, table.match th { padding: 2pt 8pt; } .ans-cell { white-space: nowrap; }
ol.order { list-style: none; padding-inline-start: 24pt; margin: 3pt 0; } .box { display: inline-block; width: 14pt; height: 14pt; border: 1px solid #000; vertical-align: middle; }
.lines { margin: 3pt 24pt 0; background: repeating-linear-gradient(to bottom, transparent 0, transparent 8.6mm, #999 8.6mm, #999 9mm); }
.end { text-align: center; margin-top: 12pt; font-weight: bold; }
table.key { width: 100%; border-collapse: collapse; } table.key td, table.key th { border: 1px solid #000; padding: 3pt 6pt; text-align: start; }
table.key tr { break-inside: avoid; } td.sign { width: 30mm; }
.invigilator { margin-top: 16pt; }

CSS;

    public const string SEATING_CSS = <<<'CSS'
.seats { display: grid; grid-template-columns: repeat(6, 1fr); gap: 4pt; }
.seat { border: 1px solid #000; padding: 4pt; text-align: center; break-inside: avoid; font-size: 9.5pt; }
.seat-no { font-size: 16pt; font-weight: bold; } .small { font-size: 8.5pt; }

CSS;

    /** A4 with no page margin: the four corner marks sit at fixed positions for the scanner. */
    public const string SHEET_CSS = <<<'CSS'
@page { margin: 0; }
.sheet { position: relative; width: 210mm; height: 297mm; box-sizing: border-box; padding: 20mm 18mm; break-after: page; overflow: hidden; }
.sheet:last-child { break-after: auto; }
.mark { position: absolute; width: 7mm; height: 7mm; background: #000; }
.mark.tl { top: 8mm; left: 8mm; } .mark.tr { top: 8mm; right: 8mm; } .mark.bl { bottom: 8mm; left: 8mm; } .mark.br { bottom: 8mm; right: 8mm; }
.qr { position: absolute; top: 16mm; inset-inline-end: 16mm; width: 36mm; height: 36mm; image-rendering: pixelated; }
.sheet-head { margin-inline-end: 36mm; min-height: 32mm; font-size: 11pt; }
.sheet-head .title { font-size: 14pt; font-weight: bold; } .sheet-head .variant { font-size: 13pt; font-weight: bold; margin-top: 2pt; }
.grid { columns: 3; column-gap: 8mm; margin-top: 6mm; }
.row { display: flex; align-items: center; gap: 2.2mm; height: 7.5mm; break-inside: avoid; }
.rn { width: 8mm; text-align: center; font-weight: bold; font-size: 10pt; }
.bubble { display: inline-flex; align-items: center; justify-content: center; width: 5.6mm; height: 5.6mm; border: 1.2px solid #000; border-radius: 50%; font-size: 7.5pt; }
.sheet-foot { position: absolute; bottom: 18mm; left: 18mm; right: 18mm; font-size: 9pt; text-align: center; }

CSS;
}
