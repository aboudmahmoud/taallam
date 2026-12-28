<?php

declare(strict_types=1);

namespace App\Modules\Addons\Library;

use App\Platform\Http\Problems\FeatureDisabledProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportRowOutcome;
use App\Platform\Imports\ImportSession;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\Contracts\FeatureFlags;

/** Import entity LIBRARY_ITEMS (Kotlin `LibraryItemImport`): one row per copy; rows with the same ISBN (or title) are copies of one item. */
final readonly class LibraryItemImport implements ImportHandler
{
    public function __construct(private LibraryService $library, private FeatureFlags $flags) {}

    public function entity(): string
    {
        return 'LIBRARY_ITEMS';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('title', 'العنوان', 'Title', true, 'رياضيات ممتعة'),
            ImportColumn::of('authors', 'المؤلفون', 'Authors', example: 'أحمد علي، منى سمير'),
            ImportColumn::of('isbn', 'الترقيم الدولي', 'ISBN', example: '9789770000000'),
            ImportColumn::of('language', 'اللغة', 'Language', example: 'ar'),
            ImportColumn::of('barcode', 'باركود النسخة', 'Copy barcode', true, 'LIB-0001'),
        ];
    }

    public function open(array $options): ImportSession
    {
        if (! $this->flags->isEnabled('library')) {
            throw new FeatureDisabledProblem('library');
        }
        Authz::require('addons:library:manage');

        return new class($this->library) implements ImportSession
        {
            /** @var array<string, true> */
            private array $seen = [];

            public function __construct(private readonly LibraryService $library) {}

            public function validate(ImportRow $row): array
            {
                $errors = ImportChecks::required($row, ['title', 'barcode']);
                $language = $row->get('language');
                if ($language !== null && ! in_array($language, ['ar', 'en'], true)) {
                    $errors[] = new ImportError('language', 'invalid', 'Language is ar or en');
                }
                $barcode = $row->get('barcode');
                if ($barcode !== null) {
                    if (isset($this->seen[$barcode]) || $this->library->barcodeUsed($barcode)) {
                        $errors[] = new ImportError('barcode', 'duplicate', "Barcode {$barcode} is already used");
                    }
                    $this->seen[$barcode] = true;
                }

                return $errors;
            }

            public function commit(ImportRow $row): ImportCommitted
            {
                $title = (string) $row->get('title');
                $old = $this->library->findByIsbnOrTitle($row->get('isbn'), $title);
                $copies = [...array_column($old['copies'] ?? [], 'barcode'), (string) $row->get('barcode')];
                $item = $old === null
                    ? ['title' => $title, 'authors' => preg_split('/[،,]/u', (string) $row->get('authors'), flags: PREG_SPLIT_NO_EMPTY) ?: [], 'isbn' => $row->get('isbn'),
                        'language' => $row->get('language'), 'copies' => $copies]
                    : ['title' => $old['title'], 'authors' => $old['authors'], 'isbn' => $old['isbn'], 'language' => $old['language'], 'copies' => $copies];
                $saved = $this->library->save($old['id'] ?? null, $item);

                return new ImportCommitted($old === null ? ImportRowOutcome::Created : ImportRowOutcome::Updated, $saved['id']);
            }
        };
    }
}
