<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Modules\Academic\AcademicApi;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Platform\Search\SearchHit;
use App\Platform\Search\SearchMatch;
use App\Platform\Search\SearchProvider;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Database\Query\Builder;
use stdClass;

/** Bank questions in the global search (Kotlin `QuestionSearch`), under the same rule as the question list. */
final readonly class QuestionSearch implements SearchProvider
{
    public function __construct(private AssessmentAccess $access, private AcademicApi $academic, private TenantContext $context) {}

    public function types(): array
    {
        return ['QUESTION'];
    }

    public function search(string $type, string $q, int $limit): array
    {
        if (! Authz::has('questions:question:view')) {
            return [];
        }
        $s = $this->access->scope();
        $subjects = match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES => null,
            AccessScope::DEPARTMENT => $s->subjectIds,
            AccessScope::ASSIGNMENTS => $this->access->teacherSubjects() ?? [],
            default => false,
        };
        if ($subjects === false) {
            return [];
        }
        $me = $this->access->userId();
        $query = SearchMatch::where(TenantDB::table('assessment_question')->whereNull('deleted_at'), 'search_words', $q)
            ->where(static function (Builder $w) use ($me, $subjects, $s): void {
                $w->where('created_by', $me);
                if ($subjects === null) {
                    $w->orWhereRaw('true');
                } elseif ($subjects !== []) {
                    $w->orWhere(static function (Builder $o) use ($subjects, $s): void {
                        $o->whereIn('subject_id', $subjects);
                        if ($s->kind === AccessScope::ASSIGNMENTS) {
                            $o->where('status', 'APPROVED');
                        }
                    });
                }
            });
        $rows = $query->latest('updated_at')->limit($limit)->get(['id', 'subject_id', 'search_text'])->all();
        $names = $this->academic->subjects(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->subject_id, $rows))));
        $en = $this->context->require()->locale === 'en';

        return array_values(array_map(static function (stdClass $r) use ($names, $en): SearchHit {
            $name = ($names[(string) $r->subject_id] ?? null)?->name;
            $subtitle = $name === null ? null : (string) ($en && is_string($name['en'] ?? null) && $name['en'] !== '' ? $name['en'] : ($name['ar'] ?? ''));

            return new SearchHit('QUESTION', (string) $r->id, mb_substr((string) $r->search_text, 0, 120), $subtitle, "/questions?id={$r->id}", 0.4);
        }, $rows));
    }
}
