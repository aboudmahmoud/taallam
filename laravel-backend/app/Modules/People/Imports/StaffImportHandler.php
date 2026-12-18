<?php

declare(strict_types=1);

namespace App\Modules\People\Imports;

use App\Modules\Academic\AcademicApi;
use App\Modules\People\Models\Staff;
use App\Modules\People\Staff\StaffService;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportSession;
use App\Platform\Security\ScopeResolver;

/** STAFF import (Kotlin `StaffImportHandler`): profile plus teachable subjects given as comma-separated subject codes. */
final readonly class StaffImportHandler implements ImportHandler
{
    public function __construct(private StaffService $service, private AcademicApi $academic, private TenancyApi $tenancy, private ScopeResolver $scope) {}

    public function entity(): string
    {
        return 'STAFF';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('branchCode', 'رمز الفرع', 'Branch code', example: 'MAIN'),
            ImportColumn::of('staffCode', 'كود الموظف', 'Staff code'),
            ImportColumn::of('fullNameAr', 'الاسم بالعربية', 'Name (Arabic)', true, 'سارة أحمد'),
            ImportColumn::of('fullNameEn', 'الاسم بالإنجليزية', 'Name (English)'),
            ImportColumn::of('jobTitle', 'الوظيفة', 'Job title', true, 'معلم رياضيات'),
            ImportColumn::of('phone', 'الهاتف', 'Phone', example: '01112345678'),
            ImportColumn::of('email', 'البريد الإلكتروني', 'Email'),
            ImportColumn::of('maxWeeklyPeriods', 'أقصى حصص أسبوعية', 'Max weekly periods', example: '24'),
            ImportColumn::of('subjectCodes', 'أكواد المواد', 'Subject codes', example: 'MATH,SCI'),
        ];
    }

    public function open(array $options): ImportSession
    {
        $branches = new BranchResolver($this->tenancy->branches(), BranchResolver::option($options), $this->scope->branches());

        return new class($this->service, $this->academic, $branches) implements ImportSession
        {
            /** @var array<string, true> */
            private array $seenPhones = [];

            /** @var array<string, true> */
            private array $seenCodes = [];

            public function __construct(private readonly StaffService $service, private readonly AcademicApi $academic, private readonly BranchResolver $branches) {}

            public function validate(ImportRow $row): array
            {
                $errors = ImportChecks::required($row, ['fullNameAr', 'jobTitle']);
                $this->branches->resolve($row, $errors);
                if (($raw = $row->get('phone')) !== null) {
                    $p = ImportChecks::normalizePhone($raw);
                    if ($p === null) {
                        $errors[] = new ImportError('phone', 'invalid-phone', 'Not a valid mobile number');
                    } elseif (isset($this->seenPhones[$p])) {
                        $errors[] = new ImportError('phone', 'duplicate-in-file', 'The phone appears twice in the file');
                    } else {
                        $this->seenPhones[$p] = true;
                        if (Staff::query()->where('phone_e164', $p)->exists()) {
                            $errors[] = new ImportError('phone', 'duplicate', 'A staff member with this phone exists');
                        }
                    }
                }
                if (($c = $row->get('staffCode')) !== null) {
                    if (isset($this->seenCodes[strtoupper($c)])) {
                        $errors[] = new ImportError('staffCode', 'duplicate-in-file', 'The code appears twice in the file');
                    } else {
                        $this->seenCodes[strtoupper($c)] = true;
                        if (Staff::query()->withTrashed()->where('staff_code', $c)->exists()) {
                            $errors[] = new ImportError('staffCode', 'duplicate', "Staff code {$c} exists");
                        }
                    }
                }
                if (($n = $row->get('maxWeeklyPeriods')) !== null) {
                    $v = ImportChecks::parseInt($n);
                    if ($v === null || $v < 0 || $v > 60) {
                        $errors[] = new ImportError('maxWeeklyPeriods', 'invalid-number', 'Use a number 0-60');
                    }
                }
                foreach (self::subjectCodes($row) as $code) {
                    if ($this->academic->subjectByCode($code) === null) {
                        $errors[] = new ImportError('subjectCodes', 'unknown-subject', "Unknown subject {$code}");
                    }
                }

                return $errors;
            }

            public function commit(ImportRow $row): ImportCommitted
            {
                $ignored = [];
                $branch = $this->branches->resolve($row, $ignored) ?? throw new DomainProblem('unknown-branch', 'Branch not found');
                $name = ['ar' => (string) $row->get('fullNameAr')];
                if (($en = $row->get('fullNameEn')) !== null) {
                    $name['en'] = $en;
                }
                $teachables = array_map(fn (string $code): array => [
                    ($this->academic->subjectByCode($code) ?? throw new DomainProblem('unknown-subject', "Unknown subject {$code}"))->id, null,
                ], self::subjectCodes($row));
                $d = $this->service->create([
                    'branchId' => $branch->id, 'fullName' => $name, 'phone' => $row->get('phone'), 'email' => $row->get('email'), 'jobTitle' => (string) $row->get('jobTitle'),
                    'maxWeeklyPeriods' => ImportChecks::parseInt($row->get('maxWeeklyPeriods')), 'teachables' => $teachables, 'qualifications' => null,
                ], $row->get('staffCode'));

                return ImportCommitted::created($d['staff']->id);
            }

            /** @return list<string> */
            private static function subjectCodes(ImportRow $row): array
            {
                $raw = $row->get('subjectCodes');

                return $raw === null ? [] : array_values(array_filter(
                    array_map(static fn (string $c): string => strtoupper(trim($c)), preg_split('/[,،;]/u', $raw) ?: []),
                    static fn (string $c): bool => $c !== '',
                ));
            }
        };
    }
}
