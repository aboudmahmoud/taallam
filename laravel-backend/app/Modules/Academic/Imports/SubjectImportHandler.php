<?php

declare(strict_types=1);

namespace App\Modules\Academic\Imports;

use App\Modules\Academic\AcademicStructure;
use App\Modules\Academic\Models\Subject;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportSession;

/** SUBJECTS import (Kotlin `SubjectImportHandler`). */
final readonly class SubjectImportHandler implements ImportHandler
{
    public function __construct(private AcademicStructure $structure) {}

    public function entity(): string
    {
        return 'SUBJECTS';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('code', 'رمز المادة', 'Subject code', true, 'MATH'),
            ImportColumn::of('nameAr', 'الاسم بالعربية', 'Name (Arabic)', true, 'الرياضيات'),
            ImportColumn::of('nameEn', 'الاسم بالإنجليزية', 'Name (English)', example: 'Mathematics'),
            ImportColumn::of('category', 'التصنيف', 'Category', true, 'أساسية / اختيارية / نشاط'),
            ImportColumn::of('creditHours', 'الساعات المعتمدة', 'Credit hours'),
            ImportColumn::of('color', 'اللون', 'Color', example: '#1E88E5'),
        ];
    }

    public static function category(?string $raw): ?string
    {
        return match (mb_strtoupper(trim($raw ?? ''))) {
            'CORE', 'أساسية', 'اساسية', 'أساسي' => 'CORE',
            'ELECTIVE', 'اختيارية', 'اختياري' => 'ELECTIVE',
            'ACTIVITY', 'نشاط' => 'ACTIVITY',
            default => null,
        };
    }

    public function open(array $options): ImportSession
    {
        return new class($this->structure) implements ImportSession
        {
            /** @var array<string, true> */
            private array $seen = [];

            public function __construct(private readonly AcademicStructure $structure) {}

            public function validate(ImportRow $row): array
            {
                $errors = ImportChecks::required($row, ['code', 'nameAr', 'category']);
                if (($raw = $row->get('code')) !== null) {
                    $c = strtoupper(trim($raw));
                    if (preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/', $c) !== 1) {
                        $errors[] = new ImportError('code', 'invalid-code', 'Use letters, digits, - or _');
                    } elseif (isset($this->seen[$c])) {
                        $errors[] = new ImportError('code', 'duplicate-in-file', 'The code appears twice in the file');
                    } else {
                        $this->seen[$c] = true;
                        if (Subject::query()->where('code', $c)->exists()) {
                            $errors[] = new ImportError('code', 'duplicate', "Subject {$c} exists");
                        }
                    }
                }
                if (($cat = $row->get('category')) !== null && SubjectImportHandler::category($cat) === null) {
                    $errors[] = new ImportError('category', 'invalid-category', 'Use CORE, ELECTIVE or ACTIVITY');
                }
                if (($h = $row->get('creditHours')) !== null && preg_match('/^\+?\d+(\.\d+)?$/', ImportChecks::latinDigits(trim($h))) !== 1) {
                    $errors[] = new ImportError('creditHours', 'invalid-number', 'Not a number');
                }
                if (($color = $row->get('color')) !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $color) !== 1) {
                    $errors[] = new ImportError('color', 'invalid-color', 'Use #RRGGBB');
                }

                return $errors;
            }

            public function commit(ImportRow $row): ImportCommitted
            {
                $name = ['ar' => (string) $row->get('nameAr')];
                if (($en = $row->get('nameEn')) !== null) {
                    $name['en'] = $en;
                }
                $s = $this->structure->createSubject([
                    'code' => (string) $row->get('code'), 'name' => $name,
                    'category' => SubjectImportHandler::category($row->get('category')) ?? throw new DomainProblem('invalid-category', 'Use CORE, ELECTIVE or ACTIVITY'),
                    'creditHours' => ($h = $row->get('creditHours')) === null ? null : ltrim(ImportChecks::latinDigits(trim($h)), '+'), 'color' => $row->get('color'), 'language' => null,
                ]);

                return ImportCommitted::created($s->id);
            }
        };
    }
}
