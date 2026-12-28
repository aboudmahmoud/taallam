<?php

declare(strict_types=1);

namespace App\Modules\Academic\Reading;

use App\Platform\Search\SearchHit;
use App\Platform\Search\SearchMatch;
use App\Platform\Search\SearchProvider;
use App\Platform\Security\Authz;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;

/**
 * Classes and subjects in the global search (Kotlin `AcademicSearch`). They open on pages of the school office, so only
 * staff are offered them. Both lists are small: they are matched in memory.
 */
final readonly class AcademicSearch implements SearchProvider
{
    public function __construct(private ScopeResolver $dataScope, private TenantContext $context) {}

    public function types(): array
    {
        return ['CLASS', 'SUBJECT'];
    }

    public function search(string $type, string $q, int $limit): array
    {
        $ctx = $this->context->require();
        if (in_array($ctx->scope->kind, [AccessScope::SELF, AccessScope::CHILDREN, AccessScope::NONE], true)) {
            return [];
        }
        $text = static function (mixed $json) use ($ctx): string {
            /** @var array<string, mixed> $t */
            $t = json_decode((string) $json, true);
            $en = $t['en'] ?? null;

            return (string) ($ctx->locale === 'en' && is_string($en) && $en !== '' ? $en : ($t['ar'] ?? ''));
        };
        $hits = [];
        if ($type === 'CLASS') {
            if (! Authz::has('academic:class:view')) {
                return [];
            }
            $query = TenantDB::table('academic_class_section', 'c')
                ->join('academic_structure_node as n', static fn ($j) => $j->on('n.id', '=', 'c.grade_node_id')->on('n.tenant_id', '=', 'c.tenant_id'))
                ->join('academic_academic_year as y', static fn ($j) => $j->on('y.id', '=', 'c.academic_year_id')->on('y.tenant_id', '=', 'c.tenant_id'))
                ->whereNull('c.deleted_at')->where('y.status', '<>', 'CLOSED');
            $branches = $this->dataScope->branches();
            if ($branches !== null) {
                if ($branches === []) {
                    return [];
                }
                $query->whereIn('n.branch_id', $branches);
            }
            foreach ($query->get(['c.id', 'c.code', 'c.name as cname', 'n.name as gname'])->all() as $r) {
                if (SearchMatch::matches(self::both($r->cname).' '.$r->code.' '.self::both($r->gname), $q)) {
                    $hits[] = new SearchHit('CLASS', (string) $r->id, $text($r->cname), "{$r->code} · ".$text($r->gname), "/students?classId={$r->id}",
                        SearchMatch::same((string) $r->code, $q) ? 1.0 : 0.7);
                }
            }
            usort($hits, static fn (SearchHit $a, SearchHit $b): int => [$b->score, explode(' · ', (string) $a->subtitle)[0], $a->id] <=> [$a->score, explode(' · ', (string) $b->subtitle)[0], $b->id]);

            return array_slice($hits, 0, $limit);
        }
        if (! Authz::has('academic:subject:view')) {
            return [];
        }
        foreach (TenantDB::table('academic_subject')->whereNull('deleted_at')->get(['id', 'code', 'name'])->all() as $r) {
            if (SearchMatch::matches(self::both($r->name).' '.$r->code, $q)) {
                $hits[] = new SearchHit('SUBJECT', (string) $r->id, $text($r->name), (string) $r->code, "/library?subjectId={$r->id}", SearchMatch::same((string) $r->code, $q) ? 1.0 : 0.7);
            }
        }
        usort($hits, static fn (SearchHit $a, SearchHit $b): int => [$b->score, (string) $a->subtitle] <=> [$a->score, (string) $b->subtitle]);

        return array_slice($hits, 0, $limit);
    }

    private static function both(mixed $json): string
    {
        return SearchMatch::name(json_decode((string) $json, true));
    }
}
