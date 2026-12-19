<?php

declare(strict_types=1);

namespace App\Modules\People\Reading;

use App\Modules\Academic\AcademicApi;
use App\Modules\People\Students\StudentScopes;
use App\Platform\Imports\ImportChecks;
use App\Platform\Search\SearchHit;
use App\Platform\Search\SearchMatch;
use App\Platform\Search\SearchProvider;
use App\Platform\Security\Authz;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Contracts\Database\Query\Builder;
use stdClass;

/**
 * Students, guardians and staff in the global search (Kotlin `PeopleSearch`), each within the same scope as its own
 * list. Students and guardians match their `search_words`; staff, without such a column, are matched in memory among
 * those in scope.
 */
final readonly class PeopleSearch implements SearchProvider
{
    /** Candidates read before ranking. */
    private const int CANDIDATES = 200;

    public function __construct(private StudentScopes $scopes, private AcademicApi $academic, private ScopeResolver $dataScope, private TenantContext $context) {}

    public function types(): array
    {
        return ['STUDENT', 'GUARDIAN', 'STAFF'];
    }

    public function search(string $type, string $q, int $limit): array
    {
        return match ($type) {
            'STUDENT' => Authz::has('people:student:view') ? $this->students($q, $limit) : [],
            'GUARDIAN' => Authz::has('people:guardian:view') ? $this->guardians($q, $limit) : [],
            default => Authz::has('people:staff:view') ? $this->staff($q, $limit) : [],
        };
    }

    /** 1.0 for the exact code, 0.9 when the name starts with the query, 0.6 otherwise. */
    private static function score(string $name, string $code, string $q): float
    {
        return SearchMatch::same($code, $q) ? 1.0 : (SearchMatch::startsWith($name, $q) ? 0.9 : 0.6);
    }

    /**
     * Best first, then by Arabic name and id.
     *
     * @template T of array{id: string, name: array<string, mixed>, score: float}
     *
     * @param  array<int, T>  $found
     * @return list<T>
     */
    private static function rank(array $found, int $limit): array
    {
        usort($found, static fn (array $a, array $b): int => [$b['score'], (string) ($a['name']['ar'] ?? ''), $a['id']] <=> [$a['score'], (string) ($b['name']['ar'] ?? ''), $b['id']]);

        return array_slice($found, 0, $limit);
    }

    private function locale(): string
    {
        return $this->context->require()->locale;
    }

    /** @param  array<array-key, mixed>  $name */
    private function inLocale(array $name): string
    {
        $en = $name['en'] ?? null;

        return (string) ($this->locale() === 'en' && is_string($en) && $en !== '' ? $en : ($name['ar'] ?? ''));
    }

    /** @return list<SearchHit> */
    private function students(string $q, int $limit): array
    {
        $query = StudentScopeSql::openEnrollment(TenantDB::table('people_student', 's'))->whereNull('s.deleted_at');
        if (! StudentScopeSql::apply($query, $this->scopes->current())) {
            return [];
        }
        $rows = SearchMatch::where($query, 's.search_words', $q)->orderBy('s.id')->limit(self::CANDIDATES)
            ->get(['s.id', 's.full_name', 's.student_code', 'e.class_section_id'])->all();
        $found = array_map(static function (stdClass $r) use ($q): array {
            /** @var array<string, mixed> $name */
            $name = json_decode((string) $r->full_name, true);

            return ['id' => (string) $r->id, 'name' => $name, 'code' => (string) $r->student_code, 'classId' => $r->class_section_id === null ? null : (string) $r->class_section_id,
                'score' => self::score(SearchMatch::name($name), (string) $r->student_code, $q)];
        }, $rows);
        $found = self::rank($found, $limit);
        $classes = $this->academic->classes(array_values(array_filter(array_column($found, 'classId'))));

        return array_map(function (array $f) use ($classes): SearchHit {
            $class = $f['classId'] === null ? null : ($classes[$f['classId']] ?? null);
            $subtitle = implode(' · ', array_filter([$f['code'], $class === null ? null : $this->inLocale($class->name)], static fn (?string $s): bool => $s !== null));

            return new SearchHit('STUDENT', $f['id'], $this->inLocale($f['name']), $subtitle, "/students/{$f['id']}", $f['score']);
        }, $found);
    }

    /** @return list<SearchHit> A guardian opens on a child the caller may see. */
    private function guardians(string $q, int $limit): array
    {
        $phone = ImportChecks::normalizePhone($q);
        $query = TenantDB::table('people_guardian', 'g')->whereNull('g.deleted_at')
            ->where(static function ($w) use ($q, $phone): void {
                $w->where(static fn ($m): Builder => SearchMatch::where($m, 'g.search_words', $q));
                if ($phone !== null) {
                    $w->orWhere('g.phone_e164', $phone);
                }
            });
        $rows = $query->orderBy('g.id')->limit(self::CANDIDATES)->get(['g.id', 'g.full_name', 'g.phone_e164'])->all();
        if ($rows === []) {
            return [];
        }
        $children = StudentScopeSql::openEnrollment(TenantDB::table('people_student_guardian', 'sg')
            ->join('people_student as s', static fn ($j) => $j->on('s.id', '=', 'sg.student_id')->on('s.tenant_id', '=', 'sg.tenant_id')->whereNull('s.deleted_at')))
            ->whereIn('sg.guardian_id', array_map(static fn (stdClass $r): string => (string) $r->id, $rows))->whereNull('sg.deleted_at');
        if (! StudentScopeSql::apply($children, $this->scopes->current())) {
            return [];
        }
        $child = [];
        foreach ($children->oldest('s.created_at')->orderBy('s.id')->get(['sg.guardian_id', 's.id', 's.full_name'])->all() as $c) {
            $child[(string) $c->guardian_id] ??= $c;
        }
        $found = [];
        foreach ($rows as $r) {
            $c = $child[(string) $r->id] ?? null;
            if ($c === null) {
                continue;
            }
            /** @var array<string, mixed> $name */
            $name = json_decode((string) $r->full_name, true);
            $found[] = ['id' => (string) $r->id, 'name' => $name, 'phone' => (string) $r->phone_e164, 'child' => $c, 'score' => self::score(SearchMatch::name($name), (string) $r->phone_e164, $q)];
        }

        return array_map(function (array $f): SearchHit {
            /** @var array<string, mixed> $childName */
            $childName = json_decode((string) $f['child']->full_name, true);

            return new SearchHit('GUARDIAN', $f['id'], $this->inLocale($f['name']), "{$f['phone']} · ".$this->inLocale($childName), "/students/{$f['child']->id}", $f['score']);
        }, self::rank($found, $limit));
    }

    /** @return list<SearchHit> Person-level scopes are not offices: they find staff through the pages made for them. */
    private function staff(string $q, int $limit): array
    {
        $query = TenantDB::table('people_staff', 'st')->whereNull('st.deleted_at');
        $kind = $this->context->require()->scope->kind;
        if ($kind === AccessScope::BRANCHES || $kind === AccessScope::DEPARTMENT) {
            $branches = $this->dataScope->branches() ?? [];
            if ($branches === []) {
                return [];
            }
            $query->whereIn('st.branch_id', $branches);
        } elseif ($kind !== AccessScope::TENANT && $kind !== AccessScope::PLATFORM) {
            return [];
        }
        $phone = ImportChecks::normalizePhone($q);
        $found = [];
        foreach ($query->get(['st.id', 'st.full_name', 'st.staff_code', 'st.job_title', 'st.phone_e164'])->all() as $r) {
            /** @var array<string, mixed> $name */
            $name = json_decode((string) $r->full_name, true);
            if (SearchMatch::matches(SearchMatch::name($name).' '.$r->staff_code, $q) || ($phone !== null && $r->phone_e164 === $phone)) {
                $found[] = ['id' => (string) $r->id, 'name' => $name, 'code' => (string) $r->staff_code, 'job' => (string) $r->job_title,
                    'score' => self::score(SearchMatch::name($name), (string) $r->staff_code, $q)];
            }
        }

        return array_map(fn (array $f): SearchHit => new SearchHit('STAFF', $f['id'], $this->inLocale($f['name']), "{$f['code']} · {$f['job']}", "/staff?q={$f['code']}", $f['score']),
            self::rank($found, $limit));
    }
}
