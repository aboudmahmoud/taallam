<?php

declare(strict_types=1);

namespace Tests\Support\Academic;

use Carbon\CarbonImmutable;

/**
 * A school configured through the API from `tests/Fixtures/academic/school-setup.json`
 * (Kotlin `SchoolTest.setupSchool`): node types, the stage → grade tree, the year with two
 * terms and monthly grading periods, subjects, grade subjects and classes.
 */
final readonly class School
{
    /**
     * @param  array<string, string>  $auth
     * @param  list<string>  $termIds
     * @param  array<string, string>  $grades  code => node id
     * @param  array<string, string>  $classes  code => class id
     * @param  array<string, string>  $subjects  code => subject id
     */
    public function __construct(
        public array $auth,
        public string $branchId,
        public string $yearId,
        public array $termIds,
        public array $grades,
        public array $classes,
        public array $subjects,
    ) {}

    /** @return array<string, mixed> */
    public static function fixture(): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/academic/school-setup.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, string>  $auth
     * @param  list<string>|null  $gradeCodes
     * @param  list<string>|null  $subjectCodes
     */
    public static function setup(
        array $auth,
        ?string $yearStart = null,
        ?string $yearEnd = null,
        ?array $gradeCodes = null,
        ?array $subjectCodes = null,
        bool $activate = true,
    ): self {
        $t = test();
        $fx = self::fixture();
        $branch = (string) $t->getJson('/api/v1/branches', $auth)->assertOk()->json('0.id');
        $types = collect($t->putJson('/api/v1/structure/node-types', $fx['nodeTypes'], $auth)->assertOk()->json())->pluck('id', 'key');

        $grades = [];
        foreach ($fx['stages'] as $stage) {
            $stageGrades = array_values(array_filter($stage['grades'], static fn (array $g): bool => $gradeCodes === null || in_array($g['code'], $gradeCodes, true)));
            if ($stageGrades === []) {
                continue;
            }
            $s = $t->postJson('/api/v1/structure/nodes', [
                'branchId' => $branch, 'typeId' => $types['STAGE'], 'code' => $stage['code'], 'name' => $stage['name'], 'sortOrder' => $stage['sortOrder'],
            ], $auth)->assertCreated();
            foreach ($stageGrades as $g) {
                $grades[$g['code']] = (string) $t->postJson('/api/v1/structure/nodes', [
                    'branchId' => $branch, 'parentId' => $s->json('id'), 'typeId' => $types['GRADE'], 'code' => $g['code'], 'name' => $g['name'], 'sortOrder' => $g['sortOrder'],
                ], $auth)->assertCreated()->json('id');
            }
        }

        $start = CarbonImmutable::parse($yearStart ?? $fx['year']['startsOn']);
        $end = CarbonImmutable::parse($yearEnd ?? $fx['year']['endsOn']);
        $yearId = (string) $t->postJson('/api/v1/academic-years', [
            'branchId' => $branch, 'name' => $fx['year']['name'], 'startsOn' => $start->toDateString(), 'endsOn' => $end->toDateString(),
        ], $auth)->assertCreated()->json('id');

        // Two terms split around the middle of the year, then one grading period per calendar month inside each term.
        $mid = $start->addDays(intdiv((int) $start->diffInDays($end), 2));
        $termDates = [[$start, $mid], [$mid->addDay(), $end]];
        $terms = $t->putJson("/api/v1/academic-years/{$yearId}/terms", array_map(
            static fn (array $term, int $i): array => [
                'name' => $term['name'], 'ordinal' => $term['ordinal'], 'startsOn' => $termDates[$i][0]->toDateString(), 'endsOn' => $termDates[$i][1]->toDateString(),
            ],
            $fx['terms'], array_keys($fx['terms']),
        ), $auth)->assertOk()->json();
        foreach ($terms as $i => $term) {
            $m = $termDates[$i][0]->startOfMonth();
            while (! $m->isAfter($termDates[$i][1])) {
                $from = $m->max($termDates[$i][0]);
                $to = $m->addMonthNoOverflow()->subDay()->min($termDates[$i][1]);
                $t->postJson("/api/v1/academic-years/{$yearId}/grading-periods", [
                    'termId' => $term['id'], 'kind' => 'MONTH', 'name' => ['ar' => "شهر {$m->month}", 'en' => "Month {$m->month}"],
                    'startsOn' => $from->toDateString(), 'endsOn' => $to->toDateString(),
                ], $auth)->assertCreated();
                $m = $m->addMonthNoOverflow();
            }
        }

        $subjects = [];
        foreach ($fx['subjects'] as $s) {
            if ($subjectCodes !== null && ! in_array($s['code'], $subjectCodes, true)) {
                continue;
            }
            $subjects[$s['code']] = (string) $t->postJson('/api/v1/subjects', $s, $auth)->assertCreated()->json('id');
        }
        $offered = array_values(array_filter($fx['gradeSubjects']['codes'], static fn (string $c): bool => isset($subjects[$c])));
        foreach ($grades as $gradeId) {
            $t->putJson("/api/v1/structure/nodes/{$gradeId}/subjects", array_map(
                static fn (string $c): array => ['subjectId' => $subjects[$c], 'weeklyPeriods' => $fx['gradeSubjects']['weeklyPeriods']],
                $offered,
            ), $auth)->assertOk();
        }

        $classes = [];
        foreach ($grades as $code => $gradeId) {
            foreach ($fx['classesPerGrade'] as $letter) {
                $classes["{$code}-{$letter}"] = (string) $t->postJson('/api/v1/classes', [
                    'gradeNodeId' => $gradeId, 'academicYearId' => $yearId, 'code' => "{$code}-{$letter}", 'name' => ['ar' => "{$code} {$letter}"],
                    'capacity' => $fx['classCapacity'],
                ], $auth)->assertCreated()->json('id');
            }
        }
        if ($activate) {
            $t->postJson("/api/v1/academic-years/{$yearId}/activate", [], $auth)->assertOk();
        }

        return new self($auth, $branch, $yearId, array_column($terms, 'id'), $grades, $classes, $subjects);
    }
}
