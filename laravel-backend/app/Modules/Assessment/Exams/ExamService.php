<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Exams;

use App\Modules\Academic\AcademicApi;
use App\Modules\Assessment\Events\ExamApproved;
use App\Modules\Assessment\Models\Exam;
use App\Modules\Assessment\Models\ExamQuestion;
use App\Modules\Assessment\Models\ExamSection;
use App\Modules\Assessment\Models\ExamVariant;
use App\Modules\Assessment\Models\Question;
use App\Modules\Assessment\Models\QuestionVersion;
use App\Modules\Assessment\Questions\QuestionPoolService;
use App\Modules\Assessment\Questions\QuestionService;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\RichText\RichDocs;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Exams (Kotlin `ExamService`, R12): header, sections and question versions, blueprints drawn from the bank, the
 * review workflow that freezes the variants, copies and templates.
 *
 * @phpstan-import-type VariantInput from Variants
 * @phpstan-import-type GeneratedVariant from Variants
 *
 * @phpstan-type ExamInput array{title: array{ar: string, en: string|null}, subjectId: string, gradeNodeId: string, branchId: string|null, academicYearId: string|null, instructions: array<string, mixed>|null, durationMin: int, mode: string, lang: string, heldOn: string|null, termLabel: array{ar: string, en: string|null}|null, shuffleQuestions: bool, shuffleOptions: bool, variantCount: int, isTemplate: bool}
 * @phpstan-type PlacedQuestion array{questionId: string, questionVersionId: string|null, marks: string|null, answerLines: int|null}
 * @phpstan-type SectionInput array{title: array{ar: string, en: string|null}, instructions: array<string, mixed>|null, questions: list<PlacedQuestion>}
 * @phpstan-type BlueprintRule array{unitId: string|null, lessonId: string|null, difficulty: int|null, type: string|null, count: int, marks: string|null, poolId: string|null}
 * @phpstan-type ExamContent array{exam: Exam, sections: list<ExamSection>, questions: list<ExamQuestion>, versions: array<string, QuestionVersion>}
 */
final readonly class ExamService
{
    public const array MODES = ['PAPER', 'ONLINE', 'BOTH'];

    public const array STATUSES = ['DRAFT', 'SUBMITTED', 'APPROVED', 'ARCHIVED'];

    public function __construct(
        private AssessmentAccess $access,
        private QuestionService $questions,
        private QuestionPoolService $pools,
        private AcademicApi $academic,
        private PeopleApi $people,
        private TenancyApi $tenancy,
        private AuditTrail $audit,
        private OutboxWriter $outbox,
        private TenantContext $context,
    ) {}

    /** @return CursorPage<array<string, mixed>> */
    public function list(?string $subjectId, ?string $status, ?bool $templates, ?string $q, ?string $cursor, ?int $limit): CursorPage
    {
        $size = max(1, min(200, $limit ?? 50));
        $query = Exam::query();
        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
        }
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($templates !== null) {
            $query->where('is_template', $templates);
        }
        $needle = $q === null ? '' : mb_strtolower(str_replace('%', '', trim($q)));
        if ($needle !== '') {
            $query->whereRaw('lower(cast(title as char)) like ?', ['%'.addcslashes($needle, '_\\').'%']);
        }
        if ($cursor !== null) {
            if (! Str::isUuid($cursor)) {
                throw new DomainProblem('invalid-cursor', 'Malformed cursor');
            }
            $query->where('id', '>', strtolower($cursor));
        }
        $query = $this->visibleTo($query);
        if ($query === null) {
            return new CursorPage([], null);
        }
        $rows = array_values($query->orderBy('id')->limit($size + 1)->get()->all());
        $page = array_slice($rows, 0, $size);
        $counts = $page === [] ? [] : TenantDB::table('assessment_exam_question')->whereNull('deleted_at')
            ->whereIn('exam_id', array_map(static fn (Exam $e): string => $e->id, $page))->groupBy('exam_id')->selectRaw('exam_id, count(*) as n')->pluck('n', 'exam_id')->all();
        $authors = $this->authorNames($page);
        $items = array_map(fn (Exam $e): array => $this->dto($e, null, (int) ($counts[$e->id] ?? 0), $authors[$e->author_id ?? ''] ?? null), $page);

        return new CursorPage($items, count($rows) > $size ? $page[count($page) - 1]->id : null);
    }

    /**
     * Restricts an exam query to what the caller may see (Kotlin `list` scope clauses); null when they see nothing.
     *
     * @param  Builder<Exam>  $query
     * @return Builder<Exam>|null
     */
    private function visibleTo(Builder $query): ?Builder
    {
        $me = $this->access->userId();
        $s = $this->access->scope();
        switch ($s->kind) {
            case AccessScope::TENANT:
            case AccessScope::PLATFORM:
                return $query;
            case AccessScope::BRANCHES:
                return $query->where(static fn (Builder $q) => $q->where('created_by', $me)->orWhereIn('branch_id', $s->branchIds));
            case AccessScope::DEPARTMENT:
                if ($s->subjectIds === [] || $s->branchIds === []) {
                    return $query->where('created_by', $me);
                }

                return $query->where(static fn (Builder $q) => $q->where('created_by', $me)
                    ->orWhere(static fn (Builder $q) => $q->whereIn('branch_id', $s->branchIds)->whereIn('subject_id', $s->subjectIds)));
            case AccessScope::ASSIGNMENTS:
                $subjects = $this->access->teacherSubjects() ?? [];
                $branch = $this->access->staffBranch();
                if ($subjects === [] || $branch === null) {
                    return $query->where('created_by', $me);
                }

                return $query->where(static fn (Builder $q) => $q->where('created_by', $me)
                    ->orWhere(static fn (Builder $q) => $q->where('status', 'APPROVED')->where('branch_id', $branch)->whereIn('subject_id', $subjects)));
            default:
                return null;
        }
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $e = $this->loadVisible($id);
        $content = $this->content($e);

        return $this->dto($e, $this->sectionDtos($content), count($content['questions']), $this->authorNames([$e])[$e->author_id ?? ''] ?? null);
    }

    /**
     * @param  ExamInput  $w
     * @return array<string, mixed>
     */
    public function create(array $w): array
    {
        $id = TenantDB::transaction(function () use ($w): string {
            $this->validate($w);
            $branch = $this->resolveBranch($w);
            if ($this->access->isTeacher() && ! $this->access->seesSubject($w['subjectId'])) {
                throw new DomainProblem('subject-not-taught', 'You can build exams only for subjects you teach');
            }
            if (! $this->access->isTeacher() && ! $this->access->officeSees($branch, $w['subjectId'])) {
                throw new DomainProblem('out-of-scope', 'This subject or branch is outside your scope');
            }
            $e = new Exam([
                'branch_id' => $branch, 'status' => 'DRAFT', 'author_id' => $this->access->staffId(), 'seed' => random_int(PHP_INT_MIN, PHP_INT_MAX), 'total_marks' => '0',
            ]);
            $this->apply($e, $w);
            $e->save();
            $this->audit->record('exam.create', 'Exam', $e->id);

            return $e->id;
        });

        return $this->get($id);
    }

    /**
     * @param  ExamInput  $w
     * @return array<string, mixed>
     */
    public function update(string $id, array $w, ?int $expected): array
    {
        TenantDB::transaction(function () use ($id, $w, $expected): void {
            $e = $this->loadVisible($id);
            $this->requireEditable($e);
            $e->checkVersion($expected);
            $this->validate($w);
            if ($w['subjectId'] !== $e->subject_id && ExamQuestion::query()->where('exam_id', $e->id)->exists()) {
                throw new ConflictProblem('exam-has-questions', 'Remove the questions before changing the subject');
            }
            $this->apply($e, $w);
            $e->touch();
            $this->audit->record('exam.update', 'Exam', $e->id);
        });

        return $this->get($id);
    }

    /**
     * Replaces sections and questions in one step (the builder saves the whole structure).
     *
     * @param  list<SectionInput>  $sections
     * @return array<string, mixed>
     */
    public function saveStructure(string $id, array $sections, ?int $expected): array
    {
        TenantDB::transaction(function () use ($id, $sections, $expected): void {
            $e = $this->loadVisible($id);
            $this->requireEditable($e);
            $e->checkVersion($expected);
            $this->writeStructure($e, $sections);
            $e->touch();
            $count = array_sum(array_map(static fn (array $s): int => count($s['questions']), $sections));
            $this->audit->record('exam.structure', 'Exam', $e->id, after: ['sections' => count($sections), 'questions' => $count]);
        });

        return $this->get($id);
    }

    /**
     * Draws approved questions of the exam's subject per blueprint rule (R12.1), deterministically from the seed, one
     * section per question type in the order the rules name them. Replaces the current structure.
     *
     * @param  list<BlueprintRule>  $rules
     * @return array<string, mixed>
     */
    public function generateFromBlueprint(string $id, array $rules, ?int $seed, ?int $expected): array
    {
        TenantDB::transaction(function () use ($id, $rules, $seed, $expected): void {
            $e = $this->loadVisible($id);
            $this->requireEditable($e);
            $e->checkVersion($expected);
            if ($rules === [] || count($rules) > 50) {
                throw new DomainProblem('invalid-blueprint', 'A blueprint has 1 to 50 rules');
            }
            foreach ($rules as $r) {
                if ($r['count'] < 1 || $r['count'] > 100) {
                    throw new DomainProblem('invalid-blueprint', 'Each rule draws 1 to 100 questions');
                }
                if ($r['difficulty'] !== null && ($r['difficulty'] < 1 || $r['difficulty'] > 5)) {
                    throw new DomainProblem('invalid-blueprint', 'Difficulty is 1 to 5');
                }
            }
            $poolIds = array_values(array_unique(array_filter(array_map(static fn (array $r): ?string => $r['poolId'], $rules))));
            $poolQuestions = $this->pools->forBlueprint($poolIds, $e->subject_id);
            $seed ??= random_int(PHP_INT_MIN, PHP_INT_MAX);
            $rng = new SplitMix64($seed);
            /** @var list<Question> $pool */
            $pool = array_values(Question::query()->where('status', 'APPROVED')->where('subject_id', $e->subject_id)
                ->where(static fn (Builder $q) => $q->whereNull('grade_node_id')->orWhere('grade_node_id', $e->grade_node_id))
                ->orderBy('id')->get()->all());
            $taken = [];
            $shortages = [];
            $drawn = [];
            foreach ($rules as $i => $r) {
                $candidates = array_values(array_filter($pool, static fn (Question $q): bool => ! isset($taken[$q->id])
                    && ($r['unitId'] === null || $q->unit_id === $r['unitId']) && ($r['lessonId'] === null || $q->lesson_id === $r['lessonId'])
                    && ($r['difficulty'] === null || $q->difficulty === $r['difficulty']) && ($r['type'] === null || $q->type === $r['type'])
                    && ($r['poolId'] === null || in_array($q->id, $poolQuestions[$r['poolId']] ?? [], true))));
                if (count($candidates) < $r['count']) {
                    $shortages[] = ['rule' => $i, 'required' => $r['count'], 'available' => count($candidates)];
                }
                $picked = array_slice($rng->shuffled($candidates), 0, $r['count']);
                foreach ($picked as $q) {
                    $taken[$q->id] = true;
                }
                $drawn[] = [$r, $picked];
            }
            if ($shortages !== []) {
                throw new DomainProblem('blueprint-short', 'Not enough approved questions for some rules', ['rules' => $shortages]);
            }
            /** @var array<string, list<PlacedQuestion>> $byType */
            $byType = [];
            foreach ($drawn as [$rule, $picked]) {
                foreach ($picked as $q) {
                    $byType[$q->type][] = ['questionId' => $q->id, 'questionVersionId' => null, 'marks' => $rule['marks'], 'answerLines' => null];
                }
            }
            $structure = [];
            foreach ($byType as $type => $qs) {
                $structure[] = ['title' => self::sectionTitle($type), 'instructions' => null, 'questions' => $qs];
            }
            $this->writeStructure($e, $structure);
            $e->blueprint = ['seed' => $seed, 'rules' => array_map(static fn (array $r): array => [
                'unitId' => $r['unitId'], 'lessonId' => $r['lessonId'], 'difficulty' => $r['difficulty'], 'type' => $r['type'], 'count' => $r['count'],
                'marks' => $r['marks'] === null ? null : (float) $r['marks'], 'poolId' => $r['poolId'],
            ], $rules)];
            $e->touch();
            $this->audit->record('exam.blueprint', 'Exam', $e->id, after: ['seed' => $seed, 'rules' => count($rules)]);
        });

        return $this->get($id);
    }

    /**
     * SUBMIT (author, DRAFT → SUBMITTED), APPROVE or RETURN (`exams:exam:approve`, someone other than the author,
     * SUBMITTED → APPROVED / DRAFT), ARCHIVE (APPROVED → ARCHIVED). Approval freezes the variants (R12.4).
     *
     * @return array<string, mixed>
     */
    public function review(string $id, string $action, ?string $note, ?int $expected): array
    {
        TenantDB::transaction(function () use ($id, $action, $note, $expected): void {
            $e = $this->loadVisible($id);
            $e->checkVersion($expected);
            $me = $this->access->userId();
            switch ($action) {
                case 'SUBMIT':
                    $this->requireEditable($e);
                    $content = $this->content($e);
                    if ($content['questions'] === []) {
                        throw new DomainProblem('exam-empty', 'Add questions before submitting');
                    }
                    $latest = $this->latest($content['versions']);
                    foreach ($content['questions'] as $eq) {
                        $q = $latest[$content['versions'][$eq->question_version_id]->question_id] ?? null;
                        if ($q !== null && self::unapprovedAi($q)) {
                            throw new ConflictProblem('ai-question-not-approved', 'A question written by AI is still waiting for approval', ['examQuestionId' => $eq->id]);
                        }
                        if ($q === null || $q->status === 'RETIRED') {
                            throw new ConflictProblem('question-retired', 'A question in this exam was retired or deleted', ['examQuestionId' => $eq->id]);
                        }
                    }
                    $e->status = 'SUBMITTED';
                    $e->submitted_at = $this->access->now();
                    $e->review_note = null;
                    break;
                case 'APPROVE':
                case 'RETURN':
                    Authz::require('exams:exam:approve');
                    if ($e->status !== 'SUBMITTED') {
                        throw new ConflictProblem('exam-not-submitted', 'Only a submitted exam is reviewed');
                    }
                    if ($e->created_by === $me) {
                        throw new DomainProblem('self-approval', 'Someone else approves your exam');
                    }
                    if ($action === 'APPROVE') {
                        $this->freezeVariants($e);
                        $e->status = 'APPROVED';
                        $e->approved_by = $me;
                        $e->approved_at = $this->access->now();
                        $e->review_note = $note;
                        $this->outbox->record(new ExamApproved($this->context->tenantId(), $e->id, $e->subject_id, $e->title, $e->author_id));
                    } else {
                        if ($note === null || trim($note) === '') {
                            throw new DomainProblem('note-required', 'Say what to change');
                        }
                        $e->status = 'DRAFT';
                        $e->review_note = $note;
                    }
                    break;
                case 'ARCHIVE':
                    if ($e->status !== 'APPROVED') {
                        throw new ConflictProblem('exam-not-approved', 'Only an approved exam is archived');
                    }
                    if ($e->created_by !== $me) {
                        Authz::require('exams:exam:approve');
                    }
                    $e->status = 'ARCHIVED';
                    break;
                default:
                    throw new DomainProblem('invalid-action', 'Action is SUBMIT, APPROVE, RETURN or ARCHIVE');
            }
            $e->touch();
            $this->audit->record('exam.'.strtolower($action), 'Exam', $e->id, after: ['note' => $note]);
        });

        return $this->get($id);
    }

    /**
     * A new DRAFT from any visible exam or template (R12.4 templates), with the same question versions and a new seed.
     *
     * @param  array{ar: string, en: string|null}|null  $title
     * @return array<string, mixed>
     */
    public function copy(string $id, ?array $title, bool $asTemplate, ?string $heldOn): array
    {
        $newId = TenantDB::transaction(function () use ($id, $title, $asTemplate, $heldOn): string {
            $src = $this->loadVisible($id);
            $content = $this->content($src);
            $branch = $this->access->isTeacher() ? ($this->access->staffBranch() ?? $src->branch_id) : $src->branch_id;
            $total = BigDecimal::zero();
            foreach ($content['questions'] as $q) {
                $total = $total->plus($q->marks);
            }
            $e = new Exam([
                'branch_id' => $branch, 'subject_id' => $src->subject_id, 'grade_node_id' => $src->grade_node_id, 'academic_year_id' => $src->academic_year_id,
                'title' => $title ?? $src->title, 'instructions' => $src->instructions, 'duration_min' => $src->duration_min, 'mode' => $src->mode, 'lang' => $src->lang,
                'status' => 'DRAFT', 'author_id' => $this->access->staffId(), 'seed' => random_int(PHP_INT_MIN, PHP_INT_MAX), 'copied_from' => $src->id,
                'is_template' => $asTemplate, 'held_on' => $heldOn, 'term_label' => $src->term_label, 'shuffle_questions' => $src->shuffle_questions,
                'shuffle_options' => $src->shuffle_options, 'variant_count' => $src->variant_count, 'blueprint' => $src->blueprint, 'total_marks' => (string) $total,
            ]);
            $e->save();
            $sectionMap = [];
            foreach ($content['sections'] as $s) {
                $sectionMap[$s->id] = ExamSection::query()->create(['exam_id' => $e->id, 'title' => $s->title, 'instructions' => $s->instructions, 'ordinal' => $s->ordinal])->id;
            }
            foreach ($content['questions'] as $q) {
                ExamQuestion::query()->create([
                    'exam_id' => $e->id, 'section_id' => $sectionMap[$q->section_id], 'question_version_id' => $q->question_version_id, 'marks' => $q->marks,
                    'ordinal' => $q->ordinal, 'answer_lines' => $q->answer_lines,
                ]);
            }
            $this->audit->record('exam.copy', 'Exam', $e->id, after: ['from' => $src->id]);

            return $e->id;
        });

        return $this->get($newId);
    }

    public function delete(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $e = $this->loadVisible($id);
            $this->requireEditable($e);
            $e->delete();
            $this->audit->record('exam.delete', 'Exam', $e->id);
        });
    }

    /**
     * Frozen variants of an approved exam, or a preview built from the current structure.
     *
     * @return list<array<string, mixed>>
     */
    public function variants(string $id): array
    {
        $e = $this->loadVisible($id);
        $stored = $this->stored($e);
        if ($stored !== []) {
            return array_map(static fn (ExamVariant $v): array => [
                'label' => $v->label, 'seed' => $v->seed, 'questions' => $v->question_order, 'answerKey' => $v->answer_key, 'frozen' => true,
            ], $stored);
        }

        return array_map(static fn (array $g): array => [
            'label' => $g['label'], 'seed' => $g['seed'], 'questions' => $g['questions'], 'answerKey' => self::keyJson($g['key']), 'frozen' => false,
        ], $this->generate($this->content($e)));
    }

    public function loadVisible(string $id): Exam
    {
        $e = Exam::query()->find($id) ?? throw new NotFoundProblem('Exam', $id);
        if ($e->created_by === $this->access->userId()) {
            return $e;
        }
        $visible = $this->access->isTeacher()
            ? $e->status === 'APPROVED' && $e->branch_id === $this->access->staffBranch() && $this->access->seesSubject($e->subject_id)
            : $this->access->officeSees($e->branch_id, $e->subject_id);
        if (! $visible) {
            throw new NotFoundProblem('Exam', $id);
        }

        return $e;
    }

    /** @return ExamContent */
    public function content(Exam $e): array
    {
        /** @var list<ExamSection> $sections */
        $sections = array_values(ExamSection::query()->where('exam_id', $e->id)->orderBy('ordinal')->get()->all());
        $order = [];
        foreach ($sections as $i => $s) {
            $order[$s->id] = $i;
        }
        /** @var list<ExamQuestion> $qs */
        $qs = array_values(ExamQuestion::query()->where('exam_id', $e->id)->orderBy('ordinal')->get()->all());
        usort($qs, static fn (ExamQuestion $a, ExamQuestion $b): int => [$order[$a->section_id] ?? PHP_INT_MAX, $a->ordinal] <=> [$order[$b->section_id] ?? PHP_INT_MAX, $b->ordinal]);
        $versionIds = array_values(array_unique(array_map(static fn (ExamQuestion $q): string => $q->question_version_id, $qs)));

        return ['exam' => $e, 'sections' => $sections, 'questions' => $qs, 'versions' => $this->questions->versionsById($versionIds)];
    }

    /** May the caller print this exam (R13, "X(approved)" for teachers)? */
    public function canPrint(Exam $e): bool
    {
        if (! Authz::has('exams:exam:print') || $e->status === 'ARCHIVED') {
            return false;
        }

        return $e->status === 'APPROVED' || (! $this->access->isTeacher() && $this->access->officeSees($e->branch_id, $e->subject_id));
    }

    /**
     * @param  ExamContent  $content
     * @return list<GeneratedVariant>
     */
    public function generate(array $content): array
    {
        $e = $content['exam'];

        return Variants::generate($e->seed, $e->variant_count, $this->variantInput($content), $e->shuffle_questions, $e->shuffle_options);
    }

    /**
     * The frozen variants, or ones generated from the current structure (printing a draft).
     *
     * @param  ExamContent  $content
     * @return list<array{label: string, seed: int, questions: list<array<string, mixed>>, key: list<array<string, mixed>>}>
     */
    public function storedOrGenerated(array $content): array
    {
        $stored = $this->stored($content['exam']);
        if ($stored !== []) {
            return array_map(static fn (ExamVariant $v): array => ['label' => $v->label, 'seed' => $v->seed, 'questions' => $v->question_order, 'key' => $v->answer_key], $stored);
        }

        return array_map(static fn (array $g): array => ['label' => $g['label'], 'seed' => $g['seed'], 'questions' => $g['questions'], 'key' => self::keyJson($g['key'])], $this->generate($content));
    }

    /** @return list<ExamVariant> */
    private function stored(Exam $e): array
    {
        return array_values(ExamVariant::query()->where('exam_id', $e->id)->orderBy('label')->get()->all());
    }

    /**
     * @param  ExamContent  $content
     * @return list<VariantInput>
     */
    private function variantInput(array $content): array
    {
        $out = [];
        foreach ($content['questions'] as $eq) {
            $v = $content['versions'][$eq->question_version_id] ?? throw new NotFoundProblem('QuestionVersion', $eq->question_version_id);
            $spec = $v->answer_spec ?? [];
            $items = match ($v->type) {
                'MATCHING' => is_array($spec['pairs'] ?? null) ? count($spec['pairs']) : 0,
                'ORDERING' => is_array($spec['items'] ?? null) ? count($spec['items']) : 0,
                default => 0,
            };
            $answer = match ($v->type) {
                'TRUE_FALSE' => ['value' => $spec['value'] ?? null],
                'NUMERIC' => ['value' => $spec['value'] ?? null, 'tolerance' => $spec['tolerance'] ?? 0, 'unit' => $spec['unit'] ?? null],
                'FILL_BLANK' => ['blanks' => $spec['blanks'] ?? null],
                'SHORT_ANSWER' => ['accepted' => $spec['accepted'] ?? []],
                'ESSAY' => $v->rubric === null ? null : ['rubric' => $v->rubric],
                default => null,
            };
            $options = QuestionService::options($v->options);
            $fixed = [];
            $correct = [];
            foreach ($options as $i => $o) {
                if ($o['fixed']) {
                    $fixed[] = $i;
                }
                if ($o['correct']) {
                    $correct[] = $i;
                }
            }
            $out[] = [
                'examQuestionId' => $eq->id, 'sectionId' => $eq->section_id, 'type' => $v->type, 'marks' => $eq->marks, 'optionCount' => count($options),
                'fixedOptions' => $fixed, 'correctOptions' => $correct, 'itemCount' => $items, 'answer' => $answer,
            ];
        }

        return $out;
    }

    /**
     * Key entries as stored and served: marks are JSON numbers, as Kotlin's BigDecimal.
     *
     * @param  list<array<string, mixed>>  $key
     * @return list<array<string, mixed>>
     */
    private static function keyJson(array $key): array
    {
        return array_map(static fn (array $k): array => [...$k, 'marks' => is_numeric($k['marks'] ?? null) ? (float) $k['marks'] : 0.0], $key);
    }

    private function freezeVariants(Exam $e): void
    {
        foreach ($this->stored($e) as $v) {
            $v->delete();
        }
        foreach ($this->generate($this->content($e)) as $g) {
            ExamVariant::query()->create(['exam_id' => $e->id, 'label' => $g['label'], 'seed' => $g['seed'], 'question_order' => $g['questions'], 'answer_key' => self::keyJson($g['key'])]);
        }
    }

    /** @param list<SectionInput> $sections */
    private function writeStructure(Exam $e, array $sections): void
    {
        if (count($sections) > 20) {
            throw new DomainProblem('invalid-structure', 'At most 20 sections');
        }
        $all = array_merge(...array_map(static fn (array $s): array => $s['questions'], $sections));
        if (count($all) > 200) {
            throw new DomainProblem('invalid-structure', 'At most 200 questions');
        }
        $ids = array_map(static fn (array $w): string => $w['questionId'], $all);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new DomainProblem('duplicate-question', 'A question appears twice');
        }
        $resolved = [];
        foreach ($all as $w) {
            $q = $this->questions->loadVisible($w['questionId']);
            if (self::unapprovedAi($q)) {
                throw new DomainProblem('ai-question-not-approved', 'A question written by AI must be approved before it is used', ['questionId' => $q->id]);
            }
            if ($q->status === 'RETIRED') {
                throw new DomainProblem('question-retired', 'A retired question cannot be added', ['questionId' => $q->id]);
            }
            if ($q->subject_id !== $e->subject_id) {
                throw new DomainProblem('question-wrong-subject', 'A question belongs to another subject', ['questionId' => $q->id]);
            }
            if ($w['questionVersionId'] !== null) {
                $v = $this->questions->versionsById([$w['questionVersionId']])[$w['questionVersionId']] ?? null;
                if ($v === null || $v->question_id !== $q->id) {
                    throw new DomainProblem('invalid-structure', 'Unknown question version');
                }
            } else {
                $v = QuestionVersion::query()->where('question_id', $q->id)->where('number', $q->current_version)->first() ?? throw new NotFoundProblem('QuestionVersion', $q->id);
            }
            if ($w['marks'] !== null) {
                $m = BigDecimal::of($w['marks']);
                if ($m->isNegativeOrZero() || $m->isGreaterThan(1000)) {
                    throw new DomainProblem('invalid-structure', 'Marks must be positive');
                }
            }
            if ($w['answerLines'] !== null && ($w['answerLines'] < 0 || $w['answerLines'] > 60)) {
                throw new DomainProblem('invalid-structure', 'Answer lines are 0 to 60');
            }
            $resolved[$w['questionId']] = $v;
        }
        foreach ($sections as $s) {
            if (trim($s['title']['ar']) === '') {
                throw new DomainProblem('invalid-structure', 'Each section needs a title');
            }
            RichDocs::validate($s['instructions']);
        }
        foreach (ExamSection::query()->where('exam_id', $e->id)->get() as $old) {
            $old->delete();
        }
        foreach (ExamQuestion::query()->where('exam_id', $e->id)->get() as $old) {
            $old->delete();
        }
        $total = BigDecimal::zero();
        foreach ($sections as $i => $s) {
            $section = ExamSection::query()->create(['exam_id' => $e->id, 'title' => $s['title'], 'instructions' => $s['instructions'], 'ordinal' => $i + 1]);
            foreach ($s['questions'] as $j => $w) {
                $v = $resolved[$w['questionId']];
                $marks = BigDecimal::of($w['marks'] ?? $v->default_marks)->toScale(2);
                $total = $total->plus($marks);
                ExamQuestion::query()->create([
                    'exam_id' => $e->id, 'section_id' => $section->id, 'question_version_id' => $v->id, 'marks' => (string) $marks, 'ordinal' => $j + 1, 'answer_lines' => $w['answerLines'],
                ]);
            }
        }
        $e->total_marks = (string) $total->toScale(2);
    }

    /**
     * The live questions behind some versions, by question id.
     *
     * @param  array<string, QuestionVersion>  $versions
     * @return array<string, Question>
     */
    private function latest(array $versions): array
    {
        $ids = array_values(array_unique(array_map(static fn (QuestionVersion $v): string => $v->question_id, $versions)));

        return $ids === [] ? [] : Question::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    /**
     * @param  ExamContent  $c
     * @return list<array<string, mixed>>
     */
    private function sectionDtos(array $c): array
    {
        $latest = $this->latest($c['versions']);
        $bySection = [];
        foreach ($c['questions'] as $eq) {
            $bySection[$eq->section_id][] = $eq;
        }

        return array_map(static fn (ExamSection $s): array => [
            'id' => $s->id, 'title' => Binding::show($s->title), 'instructions' => $s->instructions, 'ordinal' => $s->ordinal,
            'questions' => array_map(static function (ExamQuestion $eq) use ($c, $latest): array {
                $v = $c['versions'][$eq->question_version_id];
                $q = $latest[$v->question_id] ?? null;

                return [
                    'id' => $eq->id, 'questionId' => $v->question_id, 'questionVersionId' => $v->id, 'versionNumber' => $v->number,
                    'latestVersionNumber' => $q === null ? $v->number : $q->current_version, 'type' => $v->type, 'marks' => (float) $eq->marks,
                    'ordinal' => $eq->ordinal, 'answerLines' => $eq->answer_lines, 'difficulty' => $q === null ? 0 : $q->difficulty, 'unitId' => $q?->unit_id,
                    'stem' => $v->stem, 'options' => QuestionService::options($v->options), 'answerSpec' => $v->answer_spec, 'rubric' => $v->rubric,
                ];
            }, $bySection[$s->id] ?? []),
        ], $c['sections']);
    }

    private static function unapprovedAi(Question $q): bool
    {
        return $q->source === 'AI' && $q->status === 'DRAFT';
    }

    private function canEdit(Exam $e): bool
    {
        return $e->status === 'DRAFT' && ($e->created_by === $this->access->userId()
            || (! $this->access->isTeacher() && Authz::has('exams:exam:update') && $this->access->officeSees($e->branch_id, $e->subject_id)));
    }

    private function requireEditable(Exam $e): void
    {
        if ($e->status !== 'DRAFT') {
            throw new ConflictProblem('exam-not-draft', 'Only a draft exam can be changed');
        }
        if (! $this->canEdit($e)) {
            throw new DomainProblem('exam-read-only', 'Only the author or the department can change this exam');
        }
    }

    /** @param ExamInput $w */
    private function validate(array $w): void
    {
        if (trim($w['title']['ar']) === '') {
            throw new DomainProblem('invalid-exam', 'The exam needs a title', ['field' => 'title']);
        }
        if ($w['durationMin'] < 1 || $w['durationMin'] > 600) {
            throw new DomainProblem('invalid-exam', 'Duration is 1 to 600 minutes', ['field' => 'durationMin']);
        }
        if ($w['variantCount'] < 1 || $w['variantCount'] > count(Variants::LABELS)) {
            throw new DomainProblem('invalid-exam', '1 to 6 variants', ['field' => 'variantCount']);
        }
        if (! in_array($w['lang'], ['ar', 'en'], true)) {
            throw new DomainProblem('invalid-exam', 'Language is ar or en', ['field' => 'lang']);
        }
        RichDocs::validate($w['instructions']);
        if ($this->academic->subject($w['subjectId']) === null) {
            throw new DomainProblem('invalid-exam', 'Unknown subject', ['field' => 'subjectId']);
        }
        if ($this->academic->gradeNode($w['gradeNodeId']) === null) {
            throw new DomainProblem('invalid-exam', 'Unknown grade', ['field' => 'gradeNodeId']);
        }
        if ($w['academicYearId'] !== null && $this->academic->year($w['academicYearId']) === null) {
            throw new DomainProblem('invalid-exam', 'Unknown academic year', ['field' => 'academicYearId']);
        }
    }

    /** @param ExamInput $w */
    private function resolveBranch(array $w): string
    {
        if ($this->access->isTeacher()) {
            return $this->access->staffBranch() ?? throw new DomainProblem('no-branch', 'Your staff record has no branch');
        }
        if ($w['branchId'] !== null) {
            if (! in_array($w['branchId'], $this->tenancy->branchIds(), true)) {
                throw new DomainProblem('invalid-exam', 'Unknown branch', ['field' => 'branchId']);
            }

            return $w['branchId'];
        }

        return $this->academic->gradeNode($w['gradeNodeId'])->branchId ?? throw new DomainProblem('invalid-exam', 'Choose a branch', ['field' => 'branchId']);
    }

    /** @param ExamInput $w */
    private function apply(Exam $e, array $w): void
    {
        $e->subject_id = $w['subjectId'];
        $e->grade_node_id = $w['gradeNodeId'];
        $e->academic_year_id = $w['academicYearId'];
        $e->title = $w['title'];
        $e->instructions = $w['instructions'];
        $e->duration_min = $w['durationMin'];
        $e->mode = $w['mode'];
        $e->lang = $w['lang'];
        $e->setAttribute('held_on', $w['heldOn']);
        $e->term_label = $w['termLabel'];
        $e->shuffle_questions = $w['shuffleQuestions'];
        $e->shuffle_options = $w['shuffleOptions'];
        $e->variant_count = $w['variantCount'];
        $e->is_template = $w['isTemplate'];
    }

    /**
     * @param  list<Exam>  $list
     * @return array<string, array<array-key, mixed>>
     */
    private function authorNames(array $list): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (Exam $e): ?string => $e->author_id, $list))));
        $out = [];
        foreach ($this->people->staff($ids) as $id => $s) {
            $out[$id] = $s->fullName;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>|null  $sections
     * @param  array<array-key, mixed>|null  $author
     * @return array<string, mixed>
     */
    private function dto(Exam $e, ?array $sections, int $count, ?array $author): array
    {
        return [
            'id' => $e->id, 'title' => Binding::show($e->title), 'subjectId' => $e->subject_id, 'gradeNodeId' => $e->grade_node_id, 'branchId' => $e->branch_id,
            'academicYearId' => $e->academic_year_id, 'instructions' => $e->instructions, 'durationMin' => $e->duration_min, 'totalMarks' => (float) $e->total_marks,
            'questionCount' => $count, 'mode' => $e->mode, 'lang' => $e->lang, 'status' => $e->status, 'isTemplate' => $e->is_template,
            'heldOn' => $e->held_on?->toDateString(), 'termLabel' => $e->term_label === null ? null : Binding::show($e->term_label),
            'shuffleQuestions' => $e->shuffle_questions, 'shuffleOptions' => $e->shuffle_options, 'variantCount' => $e->variant_count, 'blueprint' => $e->blueprint,
            'authorId' => $e->author_id, 'authorName' => Binding::show($author), 'submittedAt' => $e->submitted_at === null ? null : Instant::toJson($e->submitted_at),
            'approvedAt' => $e->approved_at === null ? null : Instant::toJson($e->approved_at), 'reviewNote' => $e->review_note, 'sections' => $sections,
            'canEdit' => $this->canEdit($e), 'canApprove' => $e->status === 'SUBMITTED' && Authz::has('exams:exam:approve') && $e->created_by !== $this->access->userId(),
            'canPrint' => $this->canPrint($e), 'version' => $e->currentVersion(),
        ];
    }

    /** @return array{ar: string, en: string} */
    public static function sectionTitle(string $type): array
    {
        return match ($type) {
            'SINGLE_CHOICE' => ['ar' => 'اختر الإجابة الصحيحة', 'en' => 'Choose the correct answer'],
            'MULTIPLE_CHOICE' => ['ar' => 'اختر كل الإجابات الصحيحة', 'en' => 'Choose all correct answers'],
            'TRUE_FALSE' => ['ar' => 'ضع علامة (✓) أمام العبارة الصحيحة وعلامة (✗) أمام الخاطئة', 'en' => 'Mark each statement true or false'],
            'FILL_BLANK' => ['ar' => 'أكمل الفراغات', 'en' => 'Fill in the blanks'],
            'MATCHING' => ['ar' => 'صل من العمود (أ) ما يناسبه من العمود (ب)', 'en' => 'Match column A with column B'],
            'ORDERING' => ['ar' => 'رتّب ما يلي', 'en' => 'Put in order'],
            'NUMERIC' => ['ar' => 'أوجد ناتج ما يلي', 'en' => 'Calculate'],
            'SHORT_ANSWER' => ['ar' => 'أجب باختصار', 'en' => 'Answer briefly'],
            default => ['ar' => 'أجب عما يلي', 'en' => 'Answer the following'],
        };
    }
}
