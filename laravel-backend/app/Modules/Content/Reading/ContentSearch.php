<?php

declare(strict_types=1);

namespace App\Modules\Content\Reading;

use App\Modules\Academic\AcademicApi;
use App\Modules\Content\Library\ContentService;
use App\Platform\Search\SearchHit;
use App\Platform\Search\SearchProvider;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\TenantContext;

/** Teaching content in the global search (Kotlin `ContentSearch`). The library decides what the caller sees; titles are matched there. */
final readonly class ContentSearch implements SearchProvider
{
    public function __construct(private ContentService $content, private AcademicApi $academic, private TenantContext $context) {}

    public function types(): array
    {
        return ['CONTENT'];
    }

    public function search(string $type, string $q, int $limit): array
    {
        if (! Authz::has('content:item:view')) {
            return [];
        }
        /** @var list<array<string, mixed>> $items */
        $items = $this->content->list(null, null, $q, null, $limit)->items;
        $subjects = $this->academic->subjects(array_values(array_unique(array_map(static fn (array $i): string => (string) $i['subjectId'], $items))));
        $en = $this->context->require()->locale === 'en';
        $pick = static function (mixed $t) use ($en): ?string {
            if (! is_array($t)) {
                return null;
            }
            $e = $t['en'] ?? null;

            return (string) ($en && is_string($e) && $e !== '' ? $e : ($t['ar'] ?? ''));
        };

        return array_map(static fn (array $i): SearchHit => new SearchHit('CONTENT', (string) $i['id'], (string) $pick($i['title']),
            $pick(($subjects[(string) $i['subjectId']] ?? null)?->name), "/library?item={$i['id']}", 0.5), $items);
    }
}
