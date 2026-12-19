<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Modules\Academic\AcademicApi;
use App\Modules\Assessment\Models\Question;
use App\Modules\Assessment\Models\QuestionPool;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\TenantDB;

/**
 * Question pools (Kotlin `QuestionPoolService`, R14.4): named sets of questions of one subject. A blueprint rule with a
 * pool draws only from it, so each exam copy or make-up attempt can take different questions of equal standing.
 * Whoever may see the subject's bank sees its pools; the author and the department change them.
 */
final readonly class QuestionPoolService
{
    public const int MAX = 500;

    public function __construct(private AssessmentAccess $access, private AcademicApi $academic, private QuestionService $questions, private AuditTrail $audit) {}

    /** @return list<array<string, mixed>> */
    public function list(?string $subjectId): array
    {
        $query = QuestionPool::query()->oldest()->orderBy('id');
        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
        }
        $rows = array_values(array_filter($query->get()->all(), $this->visible(...)));
        $items = $this->items(array_map(static fn (QuestionPool $p): string => $p->id, $rows));
        $all = array_values(array_unique(array_merge([], ...array_values($items))));
        $byId = $all === [] ? [] : Question::query()->whereIn('id', $all)->get()->keyBy('id')->all();

        return array_map(fn (QuestionPool $r): array => $this->dto($r, array_values(array_filter(array_map(static fn (string $id): ?Question => $byId[$id] ?? null, $items[$r->id] ?? [])))), $rows);
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $r = $this->load($id);

        return $this->dto($r, $this->questionsOf($r->id));
    }

    /**
     * @param  array{ar: string, en: string|null}  $name
     * @param  list<string>  $questionIds
     * @return array<string, mixed>
     */
    public function create(string $subjectId, array $name, array $questionIds): array
    {
        $id = TenantDB::transaction(function () use ($subjectId, $name, $questionIds): string {
            if ($this->academic->subject($subjectId) === null) {
                throw new DomainProblem('invalid-pool', 'Unknown subject', ['field' => 'subjectId']);
            }
            if (! $this->access->seesSubject($subjectId)) {
                throw new DomainProblem('subject-not-taught', 'You can add pools only for subjects you teach');
            }
            $ids = $this->check($subjectId, $questionIds, []);
            $p = QuestionPool::query()->create(['subject_id' => $subjectId, 'name' => Binding::store($name)]);
            $this->write($p->id, $ids);
            $this->audit->record('question-pool.create', 'QuestionPool', $p->id, after: ['questions' => count($ids)]);

            return $p->id;
        });

        return $this->get($id);
    }

    /**
     * Replaces the name and the questions. Questions of the pool the caller may not see stay in it.
     *
     * @param  array{ar: string, en: string|null}  $name
     * @param  list<string>  $questionIds
     * @return array<string, mixed>
     */
    public function update(string $id, string $subjectId, array $name, array $questionIds, ?int $expected): array
    {
        TenantDB::transaction(function () use ($id, $subjectId, $name, $questionIds, $expected): void {
            $r = $this->load($id);
            $this->requireEditable($r);
            if ($subjectId !== $r->subject_id) {
                throw new DomainProblem('invalid-pool', 'A pool keeps its subject', ['field' => 'subjectId']);
            }
            $current = $this->questionsOf($id);
            $ids = $this->check($r->subject_id, $questionIds, array_map(static fn (Question $q): string => $q->id, $current));
            $hidden = array_map(static fn (Question $q): string => $q->id, array_filter($current, fn (Question $q): bool => ! $this->questions->sees($q)));
            $r->checkVersion($expected);
            $r->name = Binding::store($name);
            // Always a new version: the questions changed even when the name did not.
            $r->isDirty() ? $r->save() : $r->touch();
            TenantDB::table('assessment_question_pool_item')->where('pool_id', $id)->delete();
            $this->write($id, array_values(array_unique([...$ids, ...$hidden])));
            $this->audit->record('question-pool.update', 'QuestionPool', $id, after: ['questions' => count($ids)]);
        });

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $r = $this->load($id);
            $this->requireEditable($r);
            $r->delete();
            $this->audit->record('question-pool.delete', 'QuestionPool', $id);
        });
    }

    /**
     * The question ids of each pool, for a blueprint of an exam in the subject; unknown or foreign pools are refused.
     *
     * @param  list<string>  $ids
     * @return array<string, list<string>>
     */
    public function forBlueprint(array $ids, string $subjectId): array
    {
        $out = [];
        foreach ($ids as $id) {
            $r = $this->load($id);
            if ($r->subject_id !== $subjectId) {
                throw new DomainProblem('invalid-blueprint', 'The pool belongs to another subject');
            }
            $out[$id] = $this->items([$id])[$id] ?? [];
        }

        return $out;
    }

    /**
     * @param  list<string>  $questionIds
     * @param  list<string>  $present
     * @return list<string>
     */
    private function check(string $subjectId, array $questionIds, array $present): array
    {
        $ids = array_values(array_unique($questionIds));
        if (count($ids) > self::MAX) {
            throw new DomainProblem('invalid-pool', 'A pool has at most '.self::MAX.' questions', ['field' => 'questionIds']);
        }
        $found = $ids === [] ? [] : Question::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
        foreach ($ids as $id) {
            $q = $found[$id] ?? null;
            if ($q === null || (! $this->questions->sees($q) && ! in_array($id, $present, true))) {
                throw new NotFoundProblem('Question', $id);
            }
            if ($q->subject_id !== $subjectId) {
                throw new DomainProblem('invalid-pool', "Every question belongs to the pool's subject", ['field' => 'questionIds']);
            }
        }

        return $ids;
    }

    /** @param list<string> $ids */
    private function write(string $pool, array $ids): void
    {
        foreach ($ids as $i => $q) {
            TenantDB::insert('assessment_question_pool_item', ['pool_id' => $pool, 'question_id' => $q, 'ordinal' => $i]);
        }
    }

    private function load(string $id): QuestionPool
    {
        $r = QuestionPool::query()->find($id);
        if ($r === null || ! $this->visible($r)) {
            throw new NotFoundProblem('QuestionPool', $id);
        }

        return $r;
    }

    private function visible(QuestionPool $r): bool
    {
        return $r->created_by === $this->access->userId() || $this->access->seesSubject($r->subject_id);
    }

    private function canEdit(QuestionPool $r): bool
    {
        return $r->created_by === $this->access->userId()
            || (! $this->access->isTeacher() && Authz::has('questions:question:update') && $this->access->seesSubject($r->subject_id));
    }

    private function requireEditable(QuestionPool $r): void
    {
        if (! $this->canEdit($r)) {
            throw new DomainProblem('pool-read-only', 'Only the author or the department can change this pool');
        }
    }

    /** @return list<Question> */
    private function questionsOf(string $pool): array
    {
        $ids = $this->items([$pool])[$pool] ?? [];
        $byId = $ids === [] ? [] : Question::query()->whereIn('id', $ids)->get()->keyBy('id')->all();

        return array_values(array_filter(array_map(static fn (string $id): ?Question => $byId[$id] ?? null, $ids)));
    }

    /**
     * @param  list<string>  $pools
     * @return array<string, list<string>>
     */
    private function items(array $pools): array
    {
        if ($pools === []) {
            return [];
        }
        $out = [];
        foreach (TenantDB::table('assessment_question_pool_item')->whereIn('pool_id', $pools)->orderBy('ordinal')->get(['pool_id', 'question_id']) as $row) {
            $out[(string) $row->pool_id][] = (string) $row->question_id;
        }

        return $out;
    }

    /**
     * @param  list<Question>  $qs
     * @return array<string, mixed>
     */
    private function dto(QuestionPool $r, array $qs): array
    {
        $shown = array_values(array_filter($qs, $this->questions->sees(...)));

        return [
            'id' => $r->id, 'subjectId' => $r->subject_id, 'name' => Binding::show($r->name), 'questionIds' => array_map(static fn (Question $q): string => $q->id, $shown),
            'approved' => count(array_filter($qs, static fn (Question $q): bool => $q->status === 'APPROVED')), 'canEdit' => $this->canEdit($r), 'version' => $r->currentVersion(),
        ];
    }
}
