<?php

declare(strict_types=1);

namespace App\Modules\People\Imports;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Academic\Api\YearInfo;
use App\Modules\People\Models\Student;
use App\Modules\People\Students\StudentService;
use App\Modules\People\Support\NationalIds;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ProblemException;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportSession;
use App\Platform\Security\ScopeResolver;
use Carbon\CarbonImmutable;

/** STUDENTS import (AT-2.2, Kotlin `StudentImportHandler`): validates every row, de-duplicates guardians by phone, optionally enrols by class code. */
final readonly class StudentImportHandler implements ImportHandler
{
    public function __construct(
        private StudentService $service,
        private NationalIds $nids,
        private AcademicApi $academic,
        private TenancyApi $tenancy,
        private ScopeResolver $scope,
    ) {}

    public function entity(): string
    {
        return 'STUDENTS';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('branchCode', 'رمز الفرع', 'Branch code', example: 'MAIN'),
            ImportColumn::of('studentCode', 'كود الطالب', 'Student code', example: '26MAIN00001'),
            ImportColumn::of('fullNameAr', 'الاسم بالعربية', 'Name (Arabic)', true, 'أحمد محمد علي'),
            ImportColumn::of('fullNameEn', 'الاسم بالإنجليزية', 'Name (English)', example: 'Ahmed Mohamed Ali'),
            ImportColumn::of('birthDate', 'تاريخ الميلاد', 'Birth date', true, '2015-03-21'),
            ImportColumn::of('gender', 'النوع', 'Gender', true, 'ذكر / أنثى'),
            ImportColumn::of('nationalId', 'الرقم القومي', 'National ID', example: '31503210100011'),
            ImportColumn::of('nationality', 'الجنسية', 'Nationality', example: 'EG'),
            ImportColumn::of('religion', 'الديانة', 'Religion'),
            ImportColumn::of('address', 'العنوان', 'Address'),
            ImportColumn::of('classCode', 'رمز الفصل', 'Class code', example: 'G1-A'),
            ImportColumn::of('guardianName', 'اسم ولي الأمر', 'Guardian name', example: 'محمد علي'),
            ImportColumn::of('guardianPhone', 'هاتف ولي الأمر', 'Guardian phone', example: '01012345678'),
            ImportColumn::of('guardianRelation', 'صلة القرابة', 'Relation', example: 'أب'),
            ImportColumn::of('guardianEmail', 'بريد ولي الأمر', 'Guardian email'),
        ];
    }

    public function open(array $options): ImportSession
    {
        $yearId = Parse::uuidOption($options, 'academicYearId');
        if ($yearId !== null && $this->academic->year($yearId) === null) {
            throw new DomainProblem('invalid-option', "Academic year {$yearId} not found");
        }
        $branches = new BranchResolver($this->tenancy->branches(), BranchResolver::option($options), $this->scope->branches());

        return new class($this->service, $this->nids, $this->academic, $branches, $yearId) implements ImportSession
        {
            /** @var array<string, true> */
            private array $seenCodes = [];

            /** @var array<string, true> */
            private array $seenNids = [];

            /** @var array<string, string|null> active year by branch */
            private array $years = [];

            /** @var array<string, ClassInfo|null> by year and class code: looked up once per file */
            private array $classes = [];

            /** @var array<string, YearInfo|null> */
            private array $yearInfos = [];

            public function __construct(
                private readonly StudentService $service,
                private readonly NationalIds $nids,
                private readonly AcademicApi $academic,
                private readonly BranchResolver $branches,
                private readonly ?string $yearId,
            ) {}

            public function validate(ImportRow $row): array
            {
                $errors = ImportChecks::required($row, ['fullNameAr', 'birthDate', 'gender']);
                $branch = $this->branches->resolve($row, $errors);
                if (($raw = $row->get('birthDate')) !== null) {
                    $d = ImportChecks::parseDate($raw);
                    $today = CarbonImmutable::now('UTC')->startOfDay();
                    if (! $d instanceof CarbonImmutable) {
                        $errors[] = new ImportError('birthDate', 'invalid-date', 'Use YYYY-MM-DD or DD/MM/YYYY');
                    } elseif ($d->isAfter($today) || $d->isBefore($today->subYears(80))) {
                        $errors[] = new ImportError('birthDate', 'implausible-date', 'Birth date is not plausible');
                    }
                }
                if (($g = $row->get('gender')) !== null && Parse::gender($g) === null) {
                    $errors[] = new ImportError('gender', 'invalid-gender', 'Use ذكر/أنثى or M/F');
                }
                if (($raw = $row->get('nationalId')) !== null) {
                    try {
                        $nid = $this->nids->normalize($raw);
                    } catch (ProblemException $e) {
                        $errors[] = new ImportError('nationalId', 'invalid-national-id', $e->getMessage() !== '' ? $e->getMessage() : 'Invalid national ID');
                        $nid = null;
                    }
                    if ($nid !== null) {
                        if (isset($this->seenNids[$nid])) {
                            $errors[] = new ImportError('nationalId', 'duplicate-in-file', 'The national ID appears twice in the file');
                        } else {
                            $this->seenNids[$nid] = true;
                            if (Student::query()->where('national_id_hash', $this->nids->hash($nid))->exists()) {
                                $errors[] = new ImportError('nationalId', 'duplicate', 'A student with this national ID exists');
                            }
                        }
                    }
                }
                if (($code = $row->get('studentCode')) !== null) {
                    if (preg_match('/^[A-Za-z0-9-]{3,32}$/', $code) !== 1) {
                        $errors[] = new ImportError('studentCode', 'invalid-code', '3-32 letters, digits or dashes');
                    } elseif (isset($this->seenCodes[strtoupper($code)])) {
                        $errors[] = new ImportError('studentCode', 'duplicate-in-file', 'The code appears twice in the file');
                    } else {
                        $this->seenCodes[strtoupper($code)] = true;
                        if (Student::query()->withTrashed()->where('student_code', $code)->exists()) {
                            $errors[] = new ImportError('studentCode', 'duplicate', "Student code {$code} exists");
                        }
                    }
                }
                if (($classCode = $row->get('classCode')) !== null && $branch !== null) {
                    $year = $this->yearFor($branch->id);
                    if ($year === null) {
                        $errors[] = new ImportError('classCode', 'no-year', 'Choose an academic year or activate one for the branch');
                    } else {
                        $c = $this->classByCode($year, $classCode);
                        if ($c === null) {
                            $errors[] = new ImportError('classCode', 'unknown-class', "Class {$classCode} not found in the academic year");
                        } elseif ($c->branchId !== $branch->id) {
                            $errors[] = new ImportError('classCode', 'branch-mismatch', 'The class belongs to another branch');
                        }
                    }
                }
                $phone = $row->get('guardianPhone');
                if ($phone !== null && ImportChecks::normalizePhone($phone) === null) {
                    $errors[] = new ImportError('guardianPhone', 'invalid-phone', 'Not a valid mobile number');
                }
                if ($phone !== null && trim($row->get('guardianName') ?? '') === '') {
                    $errors[] = new ImportError('guardianName', 'required', 'Guardian name is required with a phone');
                }
                if ($phone === null && $row->get('guardianName') !== null) {
                    $errors[] = new ImportError('guardianPhone', 'required', 'Guardian phone is required with a name');
                }
                if (($rel = $row->get('guardianRelation')) !== null && Parse::relation($rel) === null) {
                    $errors[] = new ImportError('guardianRelation', 'invalid-relation', "Unknown relation {$rel}");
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
                $s = $this->service->newStudent([
                    'branchId' => $branch->id, 'fullName' => $name, 'birthDate' => ImportChecks::parseDate($row->get('birthDate')) ?? throw new DomainProblem('invalid-date', 'Invalid birth date'),
                    'gender' => Parse::gender($row->get('gender')) ?? 'MALE', 'nationalId' => $row->get('nationalId'), 'nationality' => $row->get('nationality'),
                    'religion' => $row->get('religion'), 'photoFileId' => null, 'address' => $row->get('address'),
                ], $row->get('studentCode'));
                if (($phone = $row->get('guardianPhone')) !== null) {
                    $this->service->link($s->id, [
                        'guardianId' => null,
                        'guardian' => ['fullName' => ['ar' => (string) $row->get('guardianName')], 'phone' => $phone, 'email' => $row->get('guardianEmail'), 'nationalId' => null, 'occupation' => null],
                        'relation' => Parse::relation($row->get('guardianRelation')) ?? 'OTHER', 'isPrimary' => true, 'financiallyResponsible' => true, 'canPickup' => true, 'canView' => true,
                    ]);
                }
                if (($classCode = $row->get('classCode')) !== null) {
                    $yearId = $this->yearFor($branch->id) ?? throw new DomainProblem('no-year', 'No academic year');
                    $year = $this->yearInfo($yearId) ?? throw new DomainProblem('no-year', 'No academic year');
                    $c = $this->classByCode($yearId, $classCode) ?? throw new DomainProblem('unknown-class', "Class {$classCode} not found");
                    $today = CarbonImmutable::now('UTC')->startOfDay();
                    $this->service->enroll($s->id, $yearId, $c->id, $today->isBefore($year->startsOn) || $today->isAfter($year->endsOn) ? $year->startsOn : $today);
                }

                return ImportCommitted::created($s->id);
            }

            private function classByCode(string $yearId, string $code): ?ClassInfo
            {
                $key = $yearId.'|'.$code;
                if (! array_key_exists($key, $this->classes)) {
                    $this->classes[$key] = $this->academic->classByCode($yearId, $code);
                }

                return $this->classes[$key];
            }

            private function yearInfo(string $yearId): ?YearInfo
            {
                if (! array_key_exists($yearId, $this->yearInfos)) {
                    $this->yearInfos[$yearId] = $this->academic->year($yearId);
                }

                return $this->yearInfos[$yearId];
            }

            private function yearFor(string $branchId): ?string
            {
                if ($this->yearId !== null) {
                    return $this->yearId;
                }
                if (! array_key_exists($branchId, $this->years)) {
                    $this->years[$branchId] = $this->academic->activeYear($branchId)?->id;
                }

                return $this->years[$branchId];
            }
        };
    }
}
