<?php

declare(strict_types=1);

namespace App\Modules\People\Imports;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\People\Students\StudentService;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportRowOutcome;
use App\Platform\Imports\ImportSession;

/** GUARDIANS import (Kotlin `GuardianImportHandler`): creates guardians (de-duplicated by phone) and optionally links them to a student by code. */
final readonly class GuardianImportHandler implements ImportHandler, ImportSession
{
    public function __construct(private StudentService $service) {}

    public function entity(): string
    {
        return 'GUARDIANS';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('fullNameAr', 'الاسم بالعربية', 'Name (Arabic)', true, 'محمد علي'),
            ImportColumn::of('fullNameEn', 'الاسم بالإنجليزية', 'Name (English)'),
            ImportColumn::of('phone', 'الهاتف', 'Phone', true, '01012345678'),
            ImportColumn::of('email', 'البريد الإلكتروني', 'Email'),
            ImportColumn::of('occupation', 'المهنة', 'Occupation'),
            ImportColumn::of('studentCode', 'كود الطالب', 'Student code'),
            ImportColumn::of('relation', 'صلة القرابة', 'Relation', example: 'أم'),
        ];
    }

    /** No per-run state: the handler is its own session. */
    public function open(array $options): ImportSession
    {
        return $this;
    }

    public function validate(ImportRow $row): array
    {
        $errors = ImportChecks::required($row, ['fullNameAr', 'phone']);
        if (($phone = $row->get('phone')) !== null && ImportChecks::normalizePhone($phone) === null) {
            $errors[] = new ImportError('phone', 'invalid-phone', 'Not a valid mobile number');
        }
        if (($email = $row->get('email')) !== null && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email) !== 1) {
            $errors[] = new ImportError('email', 'invalid-email', 'Invalid email');
        }
        if (($code = $row->get('studentCode')) !== null && ! Student::query()->where('student_code', $code)->exists()) {
            $errors[] = new ImportError('studentCode', 'unknown-student', "Student {$code} not found");
        }
        if ($row->get('studentCode') !== null && Parse::relation($row->get('relation')) === null) {
            $errors[] = new ImportError('relation', 'invalid-relation', 'A valid relation is required with a student code');
        }

        return $errors;
    }

    public function commit(ImportRow $row): ImportCommitted
    {
        $existed = Guardian::query()->where('phone_e164', ImportChecks::normalizePhone($row->get('phone')))->exists();
        $name = ['ar' => (string) $row->get('fullNameAr')];
        if (($en = $row->get('fullNameEn')) !== null) {
            $name['en'] = $en;
        }
        $g = $this->service->findOrCreateGuardian([
            'fullName' => $name, 'phone' => (string) $row->get('phone'), 'email' => $row->get('email'), 'nationalId' => null, 'occupation' => $row->get('occupation'),
        ]);
        if (($code = $row->get('studentCode')) !== null) {
            $s = Student::query()->where('student_code', $code)->first() ?? throw new DomainProblem('unknown-student', "Student {$code} not found");
            $this->service->link($s->id, [
                'guardianId' => $g->id, 'guardian' => null, 'relation' => Parse::relation($row->get('relation')) ?? 'OTHER',
                'isPrimary' => null, 'financiallyResponsible' => null, 'canPickup' => null, 'canView' => true,
            ]);
        }

        return new ImportCommitted($existed ? ImportRowOutcome::Updated : ImportRowOutcome::Created, $g->id);
    }
}
