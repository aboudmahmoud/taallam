<?php

declare(strict_types=1);

namespace App\Modules\Support\Lessons;

use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Identity\IdentityApi;
use App\Modules\People\PeopleApi;
use App\Modules\Support\SupportAccess;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Support\Str;
use stdClass;

/**
 * Per-lesson Q&A (R10.2, Kotlin `LessonQaService`). A student asks about a lesson; the question belongs to their class,
 * whose students read the thread (without the names of classmates: minors' data, Law 151/2020). The teachers of that
 * subject and class answer, and are told of each new question; the student is told of each answer. Parents read their
 * children's questions.
 */
final readonly class LessonQaService
{
    public function __construct(
        private SupportAccess $access,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private IdentityApi $identity,
        private AuditTrail $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(string $lessonId): array
    {
        return TenantDB::transaction(function () use ($lessonId): array {
            $lesson = $this->curriculum->lessons([$lessonId])[$lessonId] ?? throw new NotFoundProblem('Lesson', $lessonId);
            $rows = array_values(TenantDB::table('support_lesson_question')->where('lesson_id', $lessonId)->oldest()->orderBy('id')->get()->all());

            return $this->withAnswers(array_values(array_filter($rows, fn (stdClass $r): bool => $this->canSee((string) $r->student_id, (string) $r->class_section_id, $lesson->subjectId))));
        });
    }

    /** @return array<string, mixed> */
    public function ask(string $lessonId, string $text): array
    {
        return TenantDB::transaction(function () use ($lessonId, $text): array {
            $lesson = $this->curriculum->lessons([$lessonId])[$lessonId] ?? throw new NotFoundProblem('Lesson', $lessonId);
            $scope = $this->access->scope();
            $student = $scope->kind === AccessScope::SELF ? $scope->personId : null;
            if ($student === null) {
                throw new ForbiddenProblem('students-only', 'Students ask questions about their lessons');
            }
            $body = trim($text);
            if ($body === '') {
                throw new DomainProblem('body-required', 'Write the question');
            }
            if (mb_strlen($body) > 4000) {
                throw new DomainProblem('body-too-long', 'At most 4000 characters');
            }
            $class = $this->people->currentClasses([$student])[$student] ?? throw new DomainProblem('no-class', 'You are not in a class this year');
            $now = Instant::toDb($this->access->now());
            $id = (string) Str::uuid7();
            TenantDB::insert('support_lesson_question', [
                'id' => $id, 'lesson_id' => $lessonId, 'subject_id' => $lesson->subjectId, 'class_section_id' => $class, 'student_id' => $student,
                'asked_by' => $this->access->me(), 'body' => $body, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $teachers = [];
            foreach ($this->identity->usersOfPersons($this->teachersOf($class, $lesson->subjectId)) as $users) {
                array_push($teachers, ...$users);
            }
            $this->access->notify($teachers, 'support.lesson-question', ['lesson.title' => (string) ($lesson->title['ar'] ?? '')], "lesson-question:{$id}", "/lessons/{$lessonId}/questions");

            return $this->one($id);
        });
    }

    /** @return array<string, mixed> */
    public function answer(string $questionId, string $text): array
    {
        return TenantDB::transaction(function () use ($questionId, $text): array {
            $q = TenantDB::table('support_lesson_question')->where('id', $questionId)->first() ?? throw new NotFoundProblem('LessonQuestion', $questionId);
            $staff = $this->access->callerStaffId();
            $teaches = $staff !== null && in_array($staff, $this->teachersOf((string) $q->class_section_id, (string) $q->subject_id), true);
            $student = (string) $q->student_id;
            $office = $this->access->isOffice() && $this->access->officeSees($this->people->studentBranches([$student])[$student] ?? null);
            if (! $teaches && ! $office) {
                throw new NotFoundProblem('LessonQuestion', $questionId);
            }
            if ($q->status === 'CLOSED') {
                throw new DomainProblem('question-closed', 'The question is closed');
            }
            $body = trim($text);
            if ($body === '') {
                throw new DomainProblem('body-required', 'Write the answer');
            }
            if (mb_strlen($body) > 4000) {
                throw new DomainProblem('body-too-long', 'At most 4000 characters');
            }
            $now = Instant::toDb($this->access->now());
            $aid = (string) Str::uuid7();
            TenantDB::insert('support_lesson_answer', ['id' => $aid, 'question_id' => $questionId, 'author_id' => $this->access->me(), 'body' => $body, 'created_at' => $now]);
            TenantDB::table('support_lesson_question')->where('id', $questionId)->update(['status' => 'ANSWERED', 'updated_at' => $now]);
            $this->audit->record('support.lesson-question.answer', 'LessonQuestion', $questionId, null, ['answerId' => $aid]);
            $lessonId = (string) $q->lesson_id;
            $lesson = $this->curriculum->lessons([$lessonId])[$lessonId] ?? null;
            $this->access->notify($this->access->studentAndGuardians($student), 'support.lesson-answered', ['lesson.title' => (string) ($lesson?->title['ar'] ?? '')],
                "lesson-answer:{$aid}", "/lessons/{$lessonId}/questions");

            return $this->one($questionId);
        });
    }

    /** @return array<string, mixed> */
    private function one(string $id): array
    {
        return $this->withAnswers([TenantDB::table('support_lesson_question')->where('id', $id)->first() ?? throw new NotFoundProblem('LessonQuestion', $id)])[0];
    }

    /** @return list<string> staff ids teaching the subject to the class today */
    private function teachersOf(string $classId, string $subjectId): array
    {
        $out = [];
        foreach ($this->curriculum->activeAssignments($this->access->today()) as $a) {
            if ($a->classSectionId === $classId && $a->subjectId === $subjectId) {
                $out[$a->teacherId] = true;
            }
        }

        return array_map(strval(...), array_keys($out));
    }

    private function canSee(string $student, string $class, string $subject): bool
    {
        $mine = $this->access->callerStudents();
        if ($mine !== null) {
            if (in_array($student, $mine, true)) {
                return true;
            }
            // Classmates read the thread of their class.
            $scope = $this->access->scope();

            return $scope->kind === AccessScope::SELF && $scope->personId !== null && ($this->people->currentClasses($mine)[$scope->personId] ?? null) === $class;
        }
        $staff = $this->access->callerStaffId();
        if ($staff !== null && in_array($staff, $this->teachersOf($class, $subject), true)) {
            return true;
        }

        return $this->access->isOffice() && $this->access->officeSees($this->people->studentBranches([$student])[$student] ?? null);
    }

    /**
     * Adds answers and names. Students see their own name only; staff and parents see who asked.
     *
     * @param  list<stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    private function withAnswers(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $answers = [];
        $authors = [];
        foreach (TenantDB::table('support_lesson_answer')->whereIn('question_id', array_map(static fn (stdClass $r): string => (string) $r->id, $rows))->oldest()->orderBy('id')->get() as $a) {
            $answers[(string) $a->question_id][] = $a;
            $authors[] = (string) $a->author_id;
        }
        $names = $this->access->names([...array_map(static fn (stdClass $r): string => (string) $r->asked_by, $rows), ...$authors]);
        $me = $this->access->me();
        $mine = $this->access->callerStudents();
        $lessons = $this->curriculum->lessons(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->lesson_id, $rows))));
        $studentCaller = $this->access->scope()->kind === AccessScope::SELF;

        return array_map(static function (stdClass $q) use ($answers, $names, $me, $mine, $lessons, $studentCaller): array {
            $own = $q->asked_by === $me || ($mine !== null && in_array((string) $q->student_id, $mine, true));

            return [
                'id' => (string) $q->id, 'lessonId' => (string) $q->lesson_id, 'subjectId' => (string) $q->subject_id, 'classSectionId' => (string) $q->class_section_id,
                'studentId' => (string) $q->student_id, 'askedByName' => ! $studentCaller || $own ? ($names[(string) $q->asked_by] ?? null) : null, 'mine' => $own,
                'body' => (string) $q->body, 'status' => (string) $q->status, 'createdAt' => Instant::toJson(Instant::fromDb((string) $q->created_at)),
                'answers' => array_map(static fn (stdClass $a): array => [
                    'id' => (string) $a->id, 'authorId' => (string) $a->author_id, 'authorName' => $names[(string) $a->author_id] ?? null, 'body' => (string) $a->body,
                    'at' => Instant::toJson(Instant::fromDb((string) $a->created_at)),
                ], $answers[(string) $q->id] ?? []),
                'lessonTitle' => isset($lessons[(string) $q->lesson_id]) ? $lessons[(string) $q->lesson_id]->title : null,
            ];
        }, $rows);
    }
}
