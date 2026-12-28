<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Surveys;

use App\Modules\Academic\AcademicApi;
use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Analytics\Support\Metrics;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use stdClass;

/**
 * Surveys (R28.1, Kotlin `Surveys`): students and parents rate their teachers; only aggregates are ever shown.
 *
 * @phpstan-type Question array{key: string, text: array{ar: string, en: string|null}}
 * @phpstan-type Survey array{id: string, title: array<string, mixed>, questions: list<Question>, audience: string, opensOn: string, closesOn: string, responses: int|null}
 */
final readonly class Surveys
{
    public function __construct(
        private AnalyticsCalendar $calendar,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private AcademicApi $academic,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /**
     * @param  array{ar: string, en: string|null}  $title
     * @param  list<Question>  $questions
     * @return Survey
     */
    public function create(array $title, array $questions, string $audience, CarbonImmutable $opensOn, CarbonImmutable $closesOn): array
    {
        return TenantDB::transaction(function () use ($title, $questions, $audience, $opensOn, $closesOn): array {
            if (! in_array($audience, ['STUDENT', 'PARENT', 'BOTH'], true)) {
                throw new DomainProblem('invalid-audience', 'Audience is STUDENT, PARENT or BOTH');
            }
            if ($questions === [] || count($questions) > 30) {
                throw new DomainProblem('invalid-questions', 'Give between 1 and 30 questions');
            }
            $keys = array_column($questions, 'key');
            if (count(array_unique($keys)) !== count($keys) || array_filter($keys, static fn (string $k): bool => trim($k) === '' || mb_strlen($k) > 40) !== []) {
                throw new DomainProblem('invalid-questions', 'Question keys are unique, 1–40 characters');
            }
            if ($closesOn < $opensOn) {
                throw new DomainProblem('invalid-range', 'The survey closes before it opens');
            }
            if (trim($title['ar']) === '') {
                throw new DomainProblem('title-required', 'Give the survey a title');
            }
            $id = (string) Str::uuid7();
            TenantDB::insert('analytics_survey', [
                'id' => $id, 'title' => self::encode($title), 'questions' => self::encode($questions), 'audience' => $audience,
                'opens_on' => $opensOn->toDateString(), 'closes_on' => $closesOn->toDateString(), 'created_at' => Instant::toDb($this->calendar->now()),
                'created_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('analytics.survey.create', 'Survey', $id, null, ['audience' => $audience, 'opensOn' => $opensOn->toDateString(), 'closesOn' => $closesOn->toDateString()]);

            return ['id' => $id, 'title' => $title, 'questions' => $questions, 'audience' => $audience, 'opensOn' => $opensOn->toDateString(),
                'closesOn' => $closesOn->toDateString(), 'responses' => 0];
        });
    }

    /**
     * Surveys managers see all of (with response counts); students and parents see the open ones meant for them.
     *
     * @return list<Survey>
     */
    public function list(): array
    {
        return TenantDB::transaction(function (): array {
            $manager = Authz::has('analytics:teacher:configure');
            $audience = match ($this->context->require()->scope->kind) {
                AccessScope::SELF => ['STUDENT', 'BOTH'],
                AccessScope::CHILDREN => ['PARENT', 'BOTH'],
                default => ['STUDENT', 'PARENT', 'BOTH'],
            };
            $today = $this->calendar->today()->toDateString();
            $rows = TenantDB::table('analytics_survey', 's')->latest('s.opens_on')->limit(200)
                ->select(['s.*'])->selectSub(TenantDB::table('analytics_survey_response', 'r')->whereColumn('r.survey_id', 's.id')->selectRaw('count(*)'), 'responses')->get()->all();
            $out = [];
            foreach ($rows as $r) {
                $s = self::row($r);
                if ($manager || (in_array($s['audience'], $audience, true) && $s['opensOn'] <= $today && $s['closesOn'] >= $today)) {
                    $out[] = $manager ? $s : [...$s, 'responses' => null];
                }
            }

            return $out;
        });
    }

    /**
     * The teachers the caller (a student, or a parent for their children) may rate in the survey, with what they teach.
     *
     * @return list<array{teacherId: string, name: array<string, mixed>, subjects: list<array<string, mixed>>, answered: bool}>
     */
    public function teachers(string $surveyId): array
    {
        return TenantDB::transaction(function () use ($surveyId): array {
            $this->open($surveyId);
            $classes = array_values(array_unique(array_values($this->people->currentClasses($this->respondentStudents()))));
            $byTeacher = [];
            foreach ($this->curriculum->activeAssignments($this->calendar->today()) as $a) {
                if ($a->classSectionId !== null && in_array($a->classSectionId, $classes, true)) {
                    $byTeacher[$a->teacherId][] = $a->subjectId;
                }
            }
            $homeroom = array_values(array_filter(array_map(fn (string $c): ?string => $this->academic->classInfo($c)?->homeroomTeacherId, $classes), is_string(...)));
            $ids = array_values(array_unique([...array_map(strval(...), array_keys($byTeacher)), ...$homeroom]));
            $staff = $this->people->staff($ids);
            $subjects = $this->academic->subjects(array_values(array_unique(array_merge([], ...array_values($byTeacher)))));
            $answered = TenantDB::table('analytics_survey_response')->where('survey_id', $surveyId)->where('respondent_user_id', $this->context->require()->requireUser())
                ->pluck('teacher_id')->map(static fn (mixed $v): string => (string) $v)->all();
            $out = [];
            foreach ($ids as $id) {
                $s = $staff[$id] ?? null;
                if ($s === null) {
                    continue;
                }
                $names = [];
                foreach ($byTeacher[$id] ?? [] as $subject) {
                    if (isset($subjects[$subject])) {
                        $names[json_encode($subjects[$subject]->name, JSON_THROW_ON_ERROR)] = $subjects[$subject]->name;
                    }
                }
                $out[] = ['teacherId' => $id, 'name' => $s->fullName, 'subjects' => array_values($names), 'answered' => in_array($id, $answered, true)];
            }
            usort($out, static fn (array $a, array $b): int => strcmp((string) ($a['name']['ar'] ?? ''), (string) ($b['name']['ar'] ?? '')));

            return $out;
        });
    }

    /**
     * One response per respondent, survey and teacher; the teacher must teach the student (or the parent's child).
     *
     * @param  array<string, mixed>  $answers
     */
    public function respond(string $surveyId, ?string $teacherId, array $answers): string
    {
        return TenantDB::transaction(function () use ($surveyId, $teacherId, $answers): string {
            $survey = $this->open($surveyId);
            $teacher = $teacherId ?? throw new DomainProblem('teacher-required', 'Choose the teacher this response is about');
            $students = $this->respondentStudents();
            $taught = [...array_values(array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->classSectionId,
                $this->curriculum->activeAssignments($this->calendar->today(), $teacher)), is_string(...))), ...$this->academic->homeroomClasses($teacher)];
            if (array_intersect(array_values($this->people->currentClasses($students)), $taught) === []) {
                throw new DomainProblem('teacher-not-yours', 'This teacher does not teach you');
            }
            $keys = array_column($survey['questions'], 'key');
            if (array_diff(array_map(strval(...), array_keys($answers)), $keys) !== []) {
                throw new DomainProblem('unknown-question', 'An answer refers to a question that is not in the survey');
            }
            $scores = array_values(array_map(floatval(...), array_filter($answers, static fn (mixed $v): bool => is_int($v) || is_float($v))));
            if ($scores === [] || array_filter($scores, static fn (float $v): bool => $v < 1.0 || $v > 5.0) !== []) {
                throw new DomainProblem('invalid-answers', 'Rate at least one question from 1 to 5');
            }
            $id = (string) Str::uuid7();
            $inserted = TenantDB::insertOrIgnore('analytics_survey_response', [
                'id' => $id, 'survey_id' => $surveyId, 'respondent_user_id' => $this->context->require()->requireUser(), 'teacher_id' => $teacher,
                'answers' => self::encode((object) $answers), 'mean_score' => Metrics::round2(array_sum($scores) / count($scores)), 'created_at' => Instant::toDb($this->calendar->now()),
            ]);
            if ($inserted === 0) {
                throw new DomainProblem('already-answered', 'You have already answered this survey about this teacher');
            }

            return $id;
        });
    }

    /** @return Survey */
    private function open(string $surveyId): array
    {
        foreach ($this->list() as $s) {
            if ($s['id'] === $surveyId) {
                return $s;
            }
        }

        throw new NotFoundProblem('Survey', $surveyId);
    }

    /** @return list<string> */
    private function respondentStudents(): array
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::SELF => $s->personId === null ? [] : [$s->personId],
            AccessScope::CHILDREN => $s->studentIds,
            default => throw new DomainProblem('not-a-respondent', 'Only students and parents answer surveys'),
        };
    }

    /** @return Survey */
    private static function row(stdClass $r): array
    {
        /** @var list<Question> $questions */
        $questions = json_decode((string) $r->questions, true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $title */
        $title = json_decode((string) $r->title, true, 512, JSON_THROW_ON_ERROR);

        return ['id' => (string) $r->id, 'title' => $title, 'questions' => $questions, 'audience' => (string) $r->audience,
            'opensOn' => substr((string) $r->opens_on, 0, 10), 'closesOn' => substr((string) $r->closes_on, 0, 10), 'responses' => (int) $r->responses];
    }

    private static function encode(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
