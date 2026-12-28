<?php

declare(strict_types=1);

namespace App\Modules\Academic\Seeding;

use App\Modules\Academic\AcademicStructure;
use App\Modules\Academic\AcademicYears;
use App\Modules\Tenancy\Api\InstitutionSeeder;
use Carbon\CarbonImmutable;

/**
 * Seeds the structure, the current academic year with its terms and months, subjects, rooms and classes from a template
 * (Kotlin `AcademicSeeder`, R33.1). The year runs from the template's first month and always contains today, so a new
 * institution can start at once.
 */
final readonly class AcademicSeeder implements InstitutionSeeder
{
    public function __construct(private AcademicStructure $structure, private AcademicYears $years) {}

    public function section(): string
    {
        return 'academic';
    }

    public function order(): int
    {
        return 10;
    }

    public function seed(array $part, string $branchId): void
    {
        if ($this->years->listYears($branchId) !== []) {
            return;
        }
        $types = [];
        foreach ($this->structure->replaceNodeTypes(array_map(static fn (array $t): array => [
            'key' => (string) $t['key'], 'label' => self::text($t['label']), 'depth' => (int) $t['depth'],
        ], self::items($part['nodeTypes'] ?? []))) as $t) {
            $types[$t->type_key] = $t->id;
        }
        $subjects = [];
        foreach (self::items($part['subjects'] ?? []) as $s) {
            $subjects[] = $this->structure->createSubject([
                'code' => (string) $s['code'], 'name' => self::text($s['name']), 'category' => (string) ($s['category'] ?? 'CORE'),
                'creditHours' => isset($s['creditHours']) ? (string) $s['creditHours'] : null, 'color' => null, 'language' => null,
            ])->id;
        }
        // The day in Egypt: midnight there is still the month before in UTC.
        $today = CarbonImmutable::parse(CarbonImmutable::now('Africa/Cairo')->toDateString(), 'UTC');
        $firstMonth = (int) $part['yearStartMonth'];
        $start = CarbonImmutable::parse(sprintf('%04d-%02d-01', $today->month >= $firstMonth ? $today->year : $today->year - 1, $firstMonth), 'UTC');
        $end = $start->addYear()->subDay();
        $label = "{$start->year}/{$end->year}";
        $year = $this->years->createYear($branchId, ['ar' => $label, 'en' => $label], $start, $end);
        $labels = array_map(self::text(...), self::items($part['terms'] ?? []));
        $monthsPerTerm = intdiv(12, max(1, count($labels)));
        $terms = $this->years->replaceTerms($year->id, array_map(static function (array $label, int $i) use ($start, $end, $monthsPerTerm, $labels): array {
            $from = $start->addMonthsNoOverflow($i * $monthsPerTerm);

            return ['id' => null, 'name' => $label, 'ordinal' => $i + 1, 'startsOn' => $from,
                'endsOn' => $i === count($labels) - 1 ? $end : $from->addMonthsNoOverflow($monthsPerTerm)->subDay()];
        }, $labels, array_keys($labels)));
        foreach ($terms as $t) {
            for ($m = $t->starts_on; $m->lessThanOrEqualTo($t->ends_on); $m = $m->addMonthsNoOverflow(1)) {
                $this->years->createPeriod($year->id, $t->id, 'MONTH', ['ar' => "شهر {$m->month}", 'en' => "Month {$m->month}"], $m, $m->addMonthsNoOverflow(1)->subDay());
            }
        }
        $letters = array_values(array_map(strval(...), is_array($part['classesPerGrade'] ?? null) ? $part['classesPerGrade'] : []));
        $capacity = isset($part['classCapacity']) ? (int) $part['classCapacity'] : null;
        $weekly = isset($part['weeklyPeriods']) ? (int) $part['weeklyPeriods'] : null;
        $this->walk(self::items($part['nodes'] ?? []), null, $branchId, $year->id, $types, $subjects, $letters, $capacity, $weekly);
        foreach (self::items($part['rooms'] ?? []) as $r) {
            $this->structure->createRoom($branchId, (string) $r['code'], self::text($r['name']), (string) $r['kind'], isset($r['capacity']) ? (int) $r['capacity'] : null);
        }
        $this->years->activateYear($year->id);
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, string>  $types
     * @param  list<string>  $subjects
     * @param  list<string>  $letters
     */
    private function walk(array $nodes, ?string $parent, string $branchId, string $yearId, array $types, array $subjects, array $letters, ?int $capacity, ?int $weekly): void
    {
        foreach ($nodes as $i => $n) {
            $name = self::text($n['name']);
            $node = $this->structure->createNode([
                'branchId' => $branchId, 'parentId' => $parent, 'typeId' => $types[strtoupper((string) $n['type'])] ?? $types[(string) $n['type']],
                'code' => (string) $n['code'], 'name' => $name, 'sortOrder' => $i,
            ]);
            $children = self::items($n['children'] ?? []);
            if ($children !== []) {
                $this->walk($children, $node->id, $branchId, $yearId, $types, $subjects, $letters, $capacity, $weekly);

                continue;
            }
            if (($n['offersSubjects'] ?? true) !== false && $subjects !== []) {
                $this->structure->setGradeSubjects($node->id, array_map(static fn (string $s): array => ['subjectId' => $s, 'weeklyPeriods' => $weekly, 'graded' => true], $subjects));
            }
            foreach ($letters as $c) {
                $this->structure->createClass([
                    'gradeNodeId' => $node->id, 'academicYearId' => $yearId, 'code' => "{$node->code}-{$c}",
                    'name' => array_filter(['ar' => "{$name['ar']} {$c}", 'en' => isset($name['en']) ? "{$name['en']} {$c}" : null], static fn (?string $v): bool => $v !== null),
                    'capacity' => $capacity, 'homeroomTeacherId' => null, 'roomId' => null,
                ]);
            }
        }
    }

    /** @return array<string, string> */
    private static function text(mixed $t): array
    {
        $t = is_array($t) ? $t : [];
        $out = ['ar' => (string) ($t['ar'] ?? '')];
        if (isset($t['en']) && is_string($t['en'])) {
            $out['en'] = $t['en'];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function items(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, is_array(...))) : [];
    }
}
