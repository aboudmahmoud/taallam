<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Modules\Academic\AcademicApi;
use App\Modules\Assessment\Models\Question;
use App\Modules\Assessment\Models\QuestionVersion;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Search\ArabicNormalizer;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The question bank (Kotlin `QuestionService`, R11): nine types, versioned content, review and retirement.
 *
 * @phpstan-import-type QuestionInput from QuestionRules
 * @phpstan-import-type QuestionOption from QuestionRules
 */
final readonly class QuestionService
{
    public function __construct(
        private AssessmentAccess $access,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private PeopleApi $people,
        private AuditTrail $audit,
    ) {}

    /**
     * Restricts a question query to what the caller may see (Kotlin `list` scope clauses); null when they see nothing.
     *
     * @param  Builder<Question>  $query
     * @return Builder<Question>|null
     */
    public function visibleTo(Builder $query, bool $mine): ?Builder
    {
        $me = $this->access->userId();
        $s = $this->access->scope();
        switch ($s->kind) {
            case AccessScope::TENANT:
            case AccessScope::PLATFORM:
            case AccessScope::BRANCHES:
                return $mine ? $query->where('created_by', $me) : $query;
            case AccessScope::DEPARTMENT:
                if ($mine) {
                    return $query->where('created_by', $me);
                }
                if ($s->subjectIds === []) {
                    return null;
                }

                return $query->where(static fn (Builder $q) => $q->where('created_by', $me)->orWhereIn('subject_id', $s->subjectIds));
            case AccessScope::ASSIGNMENTS:
                $subjects = $this->access->teacherSubjects() ?? [];
                if ($mine || $subjects === []) {
                    return $query->where('created_by', $me);
                }

                return $query->where(static fn (Builder $q) => $q->where('created_by', $me)
                    ->orWhere(static fn (Builder $q) => $q->where('status', 'APPROVED')->whereIn('subject_id', $subjects)));
            default:
                return null;
        }
    }

    /** @return CursorPage<array<string, mixed>> */
    public function list(
        ?string $subjectId, ?string $unitId, ?string $lessonId, ?string $type, ?int $difficulty, ?string $status, ?string $q, bool $mine, ?string $cursor, ?int $limit,
    ): CursorPage {
        $size = max(1, min(200, $limit ?? 50));
        $query = Question::query();
        foreach (['subject_id' => $subjectId, 'unit_id' => $unitId, 'lesson_id' => $lessonId, 'type' => $type, 'difficulty' => $difficulty, 'status' => $status] as $col => $v) {
            if ($v !== null) {
                $query->where($col, $v);
            }
        }
        $needle = $q === null ? '' : ArabicNormalizer::words($q);
        if ($needle !== '') {
            $query->where('search_words', 'like', '%'.addcslashes($needle, '%_\\').'%');
        }
        if ($cursor !== null) {
            if (! Str::isUuid($cursor)) {
                throw new DomainProblem('invalid-cursor', 'Malformed cursor');
            }
            $query->where('id', '>', strtolower($cursor));
        }
        $query = $this->visibleTo($query, $mine);
        if ($query === null) {
            return new CursorPage([], null);
        }
        $rows = array_values($query->orderBy('id')->limit($size + 1)->get()->all());
        $page = array_slice($rows, 0, $size);

        return new CursorPage($this->dtos($page), count($rows) > $size ? $page[count($page) - 1]->id : null);
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        return $this->dtos([$this->loadVisible($id)])[0];
    }

    /** @return list<array<string, mixed>> */
    public function history(string $id): array
    {
        $q = $this->loadVisible($id);
        $author = $this->authorNames([$q]);

        return array_values(array_map(
            fn (QuestionVersion $v): array => $this->dto($q, $v, $author[$q->author_id ?? ''] ?? null),
            QuestionVersion::query()->where('question_id', $q->id)->orderBy('number')->get()->all(),
        ));
    }

    /**
     * @param  QuestionInput  $w
     * @return array<string, mixed>
     */
    public function create(array $w, string $source = 'MANUAL'): array
    {
        return $this->get($this->createRaw($w, $source));
    }

    /**
     * Creates the question and its first version; returns its id (imports and AI drafts call this in their transaction).
     *
     * @param  QuestionInput  $w
     */
    public function createRaw(array $w, string $source): string
    {
        return TenantDB::transaction(function () use ($w, $source): string {
            QuestionRules::validate($w);
            $this->checkPlacement($w);
            if (! Authz::has('questions:question:approve') && ! $this->access->seesSubject($w['subjectId'])) {
                throw new DomainProblem('subject-not-taught', 'You can add questions only for subjects you teach');
            }
            $text = QuestionRules::searchText($w);
            $q = Question::query()->create([
                'subject_id' => $w['subjectId'], 'grade_node_id' => $w['gradeNodeId'], 'unit_id' => $w['unitId'], 'lesson_id' => $w['lessonId'],
                'objective_id' => $w['objectiveId'], 'type' => $w['type'], 'difficulty' => $w['difficulty'], 'bloom_level' => $w['bloomLevel'],
                'default_marks' => self::marks($w['defaultMarks']), 'lang' => $w['lang'], 'tags' => array_values(array_unique($w['tags'])), 'status' => 'DRAFT',
                'author_id' => $this->access->staffId(), 'source' => $source, 'current_version' => 1, 'search_text' => $text, 'search_words' => ArabicNormalizer::words($text),
            ]);
            $this->writeVersion($q->id, 1, $w);
            $this->audit->record('question.create', 'Question', $q->id);

            return $q->id;
        });
    }

    /**
     * Saves metadata in place; a change of content (type, stem, options, answer, rubric or marks) becomes a new version.
     * A new version of an approved question goes back to DRAFT for approval; exams keep the version they were built with.
     *
     * @param  QuestionInput  $w
     * @return array<string, mixed>
     */
    public function update(string $id, array $w, ?int $expected): array
    {
        TenantDB::transaction(function () use ($id, $w, $expected): void {
            $q = $this->loadVisible($id);
            $this->requireEditable($q);
            $q->checkVersion($expected);
            QuestionRules::validate($w);
            $this->checkPlacement($w);
            $current = QuestionVersion::query()->where('question_id', $q->id)->where('number', $q->current_version)->first() ?? throw new NotFoundProblem('QuestionVersion', $q->id);
            $changed = $current->type !== $w['type'] || ! self::sameJson($current->stem, $w['stem']) || ! self::sameJson(self::options($current->options), $w['options'])
                || ! self::sameJson($current->answer_spec, $w['answerSpec']) || ! self::sameJson($current->rubric, $w['rubric'])
                || ! BigDecimal::of($current->default_marks)->isEqualTo(BigDecimal::of($w['defaultMarks']));
            if ($changed) {
                $q->current_version++;
                $this->writeVersion($q->id, $q->current_version, $w);
                if ($q->status === 'APPROVED') {
                    $q->status = 'DRAFT';
                    $q->approved_by = null;
                    $q->approved_at = null;
                }
            }
            $text = QuestionRules::searchText($w);
            $q->fill([
                'subject_id' => $w['subjectId'], 'grade_node_id' => $w['gradeNodeId'], 'unit_id' => $w['unitId'], 'lesson_id' => $w['lessonId'],
                'objective_id' => $w['objectiveId'], 'type' => $w['type'], 'difficulty' => $w['difficulty'], 'bloom_level' => $w['bloomLevel'],
                'default_marks' => self::marks($w['defaultMarks']), 'lang' => $w['lang'], 'tags' => array_values(array_unique($w['tags'])),
                'search_text' => $text, 'search_words' => ArabicNormalizer::words($text),
            ]);
            $q->isDirty() ? $q->save() : $q->touch();
            $this->audit->record('question.update', 'Question', $q->id, after: ['newVersion' => $changed, 'versionNumber' => $q->current_version]);
        });

        return $this->get($id);
    }

    /**
     * APPROVE, RETIRE or REINSTATE (R11.3). Approving needs `questions:question:approve` and is never your own question.
     *
     * @return array<string, mixed>
     */
    public function review(string $id, string $action, ?string $note, ?int $expected): array
    {
        TenantDB::transaction(function () use ($id, $action, $note, $expected): void {
            $q = $this->loadVisible($id);
            $q->checkVersion($expected);
            $me = $this->access->userId();
            switch ($action) {
                case 'APPROVE':
                case 'REINSTATE':
                    Authz::require('questions:question:approve');
                    if ($q->created_by === $me) {
                        throw new DomainProblem('self-approval', 'Someone else approves your questions');
                    }
                    if ($action === 'APPROVE' && $q->status !== 'DRAFT') {
                        throw new ConflictProblem('question-not-draft', 'Only a draft is approved');
                    }
                    if ($action === 'REINSTATE' && $q->status !== 'RETIRED') {
                        throw new ConflictProblem('question-not-retired', 'Only a retired question is reinstated');
                    }
                    $q->status = 'APPROVED';
                    $q->approved_by = $me;
                    $q->approved_at = $this->access->now();
                    break;
                case 'RETIRE':
                    if ($q->created_by !== $me) {
                        Authz::require('questions:question:approve');
                    }
                    $q->status = 'RETIRED';
                    break;
                default:
                    throw new DomainProblem('invalid-action', 'Action is APPROVE, RETIRE or REINSTATE');
            }
            $q->isDirty() ? $q->save() : $q->touch();
            $this->audit->record('question.'.strtolower($action), 'Question', $q->id, after: ['note' => $note]);
        });

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $q = $this->loadVisible($id);
            $this->requireEditable($q);
            Authz::require('questions:question:delete');
            $versionIds = QuestionVersion::query()->where('question_id', $q->id)->pluck('id')->all();
            if ($versionIds !== [] && TenantDB::table('assessment_exam_question')->whereNull('deleted_at')->whereIn('question_version_id', $versionIds)->exists()) {
                throw new ConflictProblem('question-in-use', 'An exam uses this question; retire it instead');
            }
            $q->delete();
            $this->audit->record('question.delete', 'Question', $q->id);
        });
    }

    /**
     * Versions by id, for exam building and printing (no visibility check: the exam was already checked).
     *
     * @param  list<string>  $ids
     * @return array<string, QuestionVersion>
     */
    public function versionsById(array $ids): array
    {
        return $ids === [] ? [] : QuestionVersion::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    public function loadVisible(string $id): Question
    {
        $q = Question::query()->find($id) ?? throw new NotFoundProblem('Question', $id);
        if (! $this->sees($q)) {
            throw new NotFoundProblem('Question', $id);
        }

        return $q;
    }

    /** Your own; otherwise the subject's bank, approved questions only for a teacher. */
    public function sees(Question $q): bool
    {
        if ($q->created_by === $this->access->userId()) {
            return true;
        }

        return $this->access->seesSubject($q->subject_id) && (! $this->access->isTeacher() || $q->status === 'APPROVED');
    }

    private function canEdit(Question $q): bool
    {
        return $q->created_by === $this->access->userId()
            || (! $this->access->isTeacher() && Authz::has('questions:question:update') && $this->access->seesSubject($q->subject_id));
    }

    private function requireEditable(Question $q): void
    {
        if (! $this->canEdit($q)) {
            throw new DomainProblem('question-read-only', 'Only the author or the department can change this question');
        }
    }

    /** @param QuestionInput $w */
    private function checkPlacement(array $w): void
    {
        if ($this->academic->subject($w['subjectId']) === null) {
            throw new DomainProblem('invalid-question', 'Unknown subject', ['field' => 'subjectId']);
        }
        if ($w['gradeNodeId'] !== null && $this->academic->gradeNode($w['gradeNodeId']) === null) {
            throw new DomainProblem('invalid-question', 'Unknown grade', ['field' => 'gradeNodeId']);
        }
        if ($w['lessonId'] !== null) {
            $lesson = $this->curriculum->lessons([$w['lessonId']])[$w['lessonId']] ?? throw new DomainProblem('invalid-question', 'Unknown lesson', ['field' => 'lessonId']);
            if ($lesson->subjectId !== $w['subjectId']) {
                throw new DomainProblem('invalid-question', 'The lesson belongs to another subject', ['field' => 'lessonId']);
            }
            if ($w['unitId'] !== null && $lesson->unitId !== $w['unitId']) {
                throw new DomainProblem('invalid-question', 'The lesson belongs to another unit', ['field' => 'lessonId']);
            }
        }
        if ($w['unitId'] !== null) {
            $unit = $this->curriculum->units([$w['unitId']])[$w['unitId']] ?? throw new DomainProblem('invalid-question', 'Unknown unit', ['field' => 'unitId']);
            if ($unit->subjectId !== $w['subjectId']) {
                throw new DomainProblem('invalid-question', 'The unit belongs to another subject', ['field' => 'unitId']);
            }
        }
    }

    /** @param QuestionInput $w */
    private function writeVersion(string $questionId, int $number, array $w): void
    {
        QuestionVersion::query()->create([
            'question_id' => $questionId, 'number' => $number, 'type' => $w['type'], 'stem' => $w['stem'], 'options' => $w['options'],
            'answer_spec' => $w['answerSpec'], 'rubric' => $w['rubric'], 'default_marks' => self::marks($w['defaultMarks']),
        ]);
    }

    private static function marks(string $v): string
    {
        return (string) BigDecimal::of($v)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Stored options in their canonical form.
     *
     * @param  array<array-key, mixed>  $options
     * @return list<QuestionOption>
     */
    public static function options(array $options): array
    {
        $out = [];
        foreach ($options as $o) {
            if (is_array($o)) {
                $out[] = ['body' => is_array($o['body'] ?? null) ? $o['body'] : [], 'correct' => (bool) ($o['correct'] ?? false), 'fixed' => (bool) ($o['fixed'] ?? false)];
            }
        }

        return $out;
    }

    /** Structural equality of decoded JSON (object key order ignored, as Kotlin's map equality). */
    private static function sameJson(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(mixed $v): mixed
    {
        if (! is_array($v)) {
            return is_int($v) ? (float) $v : $v;
        }
        if (! array_is_list($v)) {
            ksort($v);
        }

        return array_map(self::canonical(...), $v);
    }

    /**
     * @param  list<Question>  $list
     * @return array<string, array<array-key, mixed>>
     */
    private function authorNames(array $list): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (Question $q): ?string => $q->author_id, $list))));
        $out = [];
        foreach ($this->people->staff($ids) as $id => $s) {
            $out[$id] = $s->fullName;
        }

        return $out;
    }

    /**
     * @param  list<Question>  $list
     * @return list<array<string, mixed>>
     */
    public function dtos(array $list): array
    {
        if ($list === []) {
            return [];
        }
        $versions = [];
        foreach ($list as $q) {
            $versions[$q->id] = QuestionVersion::query()->where('question_id', $q->id)->where('number', $q->current_version)->first() ?? throw new NotFoundProblem('QuestionVersion', $q->id);
        }
        $authors = $this->authorNames($list);

        return array_map(fn (Question $q): array => $this->dto($q, $versions[$q->id], $authors[$q->author_id ?? ''] ?? null), $list);
    }

    /**
     * @param  array<array-key, mixed>|null  $authorName
     * @return array<string, mixed>
     */
    private function dto(Question $q, QuestionVersion $v, ?array $authorName): array
    {
        return [
            'id' => $q->id, 'subjectId' => $q->subject_id, 'gradeNodeId' => $q->grade_node_id, 'unitId' => $q->unit_id, 'lessonId' => $q->lesson_id,
            'objectiveId' => $q->objective_id, 'type' => $v->type, 'difficulty' => $q->difficulty, 'bloomLevel' => $q->bloom_level,
            'defaultMarks' => (float) $v->default_marks, 'lang' => $q->lang, 'tags' => $q->tags, 'status' => $q->status, 'source' => $q->source,
            'versionNumber' => $v->number, 'versionId' => $v->id, 'stem' => $v->stem, 'options' => self::options($v->options), 'answerSpec' => $v->answer_spec,
            'rubric' => $v->rubric, 'authorId' => $q->author_id, 'authorName' => Binding::show($authorName),
            'approvedAt' => $q->approved_at === null ? null : Instant::toJson($q->approved_at), 'canEdit' => $this->canEdit($q), 'version' => $q->currentVersion(),
        ];
    }
}
