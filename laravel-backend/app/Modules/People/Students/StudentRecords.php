<?php

declare(strict_types=1);

namespace App\Modules\People\Students;

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\People\Models\MedicalProfile;
use App\Modules\People\Models\PersonDocument;
use App\Modules\People\Models\Student;
use App\Modules\People\Support\Phones;
use App\Platform\Audit\AuditTrail;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Security\PermissionMatcher;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/**
 * A student's documents and encrypted medical file (the R2.3/R2.5 part of Kotlin
 * `StudentService`). Medical notes of minors (Law 151/2020) are AES-GCM encrypted; only the
 * short alert summary is clear text. Reading the medical file is audited.
 */
final readonly class StudentRecords
{
    public const array DOC_TYPES = [
        'BIRTH_CERTIFICATE', 'NATIONAL_ID', 'PASSPORT', 'PHOTO', 'VACCINATION', 'PREVIOUS_TRANSCRIPT', 'TRANSFER_LETTER', 'CONTRACT', 'CERTIFICATE', 'OTHER',
    ];

    public const array BLOOD_TYPES = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    public function __construct(
        private StudentService $students,
        private StudentScopes $scopes,
        private FilesApi $files,
        private FieldEncryptor $enc,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    // ---- documents ----

    /** @return list<PersonDocument> oldest first */
    public function documentsOf(string $studentId): array
    {
        $this->students->visible($studentId);

        return array_values(PersonDocument::query()->where('owner_id', $studentId)->oldest()->orderBy('id')->get()->all());
    }

    public function addDocument(string $studentId, string $type, string $fileId, ?CarbonImmutable $expiresOn): PersonDocument
    {
        return TenantDB::transaction(function () use ($studentId, $type, $fileId, $expiresOn): PersonDocument {
            $this->students->visible($studentId);
            $this->files->requireOwnReadyFile($fileId, FilePurpose::Document);
            $d = $this->attach($studentId, $type, $fileId, $expiresOn);
            $this->audit->record('people.document.add', 'Student', $studentId, after: ['docType' => $type, 'fileId' => $fileId]);

            return $d;
        });
    }

    /** Attaches a file already validated elsewhere (admission documents uploaded by the registrar). */
    public function attach(string $studentId, string $type, string $fileId, ?CarbonImmutable $expiresOn = null): PersonDocument
    {
        return PersonDocument::query()->create([
            'owner_id' => $studentId, 'owner_type' => 'STUDENT', 'doc_type' => $type, 'file_id' => $fileId, 'expires_on' => $expiresOn, 'verification' => 'PENDING',
        ]);
    }

    /** Used by the files module to authorize downloads of documents attached to students; null when the file is not one. */
    public function canReadFile(string $fileId): ?bool
    {
        $docs = PersonDocument::query()->where('file_id', $fileId)->get();
        if ($docs->isEmpty()) {
            return null;
        }
        if (! PermissionMatcher::anyMatches($this->context->require()->permissions, 'people:document:view')) {
            return false;
        }
        $scope = $this->scopes->current();
        foreach ($docs as $d) {
            $s = Student::query()->find($d->owner_id);
            if ($s instanceof Student && $scope->allows($s, $this->students->currentClasses([$s->id])[$s->id] ?? null)) {
                return true;
            }
        }

        return false;
    }

    // ---- medical (encrypted) ----

    /** @return array{bloodType: string|null, allergies: string|null, conditions: string|null, medications: string|null, alertSummary: string|null, emergencyContacts: list<array{name: string|null, phone: string|null, relation: string|null}>} */
    public function medicalOf(string $studentId): array
    {
        return TenantDB::transaction(function () use ($studentId): array {
            $this->students->visible($studentId);
            $m = MedicalProfile::query()->where('student_id', $studentId)->first();
            if ($m === null) {
                return ['bloodType' => null, 'allergies' => null, 'conditions' => null, 'medications' => null, 'alertSummary' => null, 'emergencyContacts' => []];
            }
            $this->audit->record('people.medical.view', 'Student', $studentId);
            $contacts = $this->enc->decrypt($m->emergency_contacts_enc);

            return [
                'bloodType' => $m->blood_type, 'allergies' => $this->enc->decrypt($m->allergies_enc), 'conditions' => $this->enc->decrypt($m->conditions_enc),
                'medications' => $this->enc->decrypt($m->medications_enc), 'alertSummary' => $m->alert_summary,
                'emergencyContacts' => $contacts === null ? [] : self::contacts(json_decode($contacts, true, flags: JSON_THROW_ON_ERROR)),
            ];
        });
    }

    /**
     * @param  array{bloodType: string|null, allergies: string|null, conditions: string|null, medications: string|null, alertSummary: string|null, emergencyContacts: list<array{name: string|null, phone: string|null, relation: string|null}>|null}  $data
     * @return array{bloodType: string|null, allergies: string|null, conditions: string|null, medications: string|null, alertSummary: string|null, emergencyContacts: list<array{name: string|null, phone: string|null, relation: string|null}>}
     */
    public function updateMedical(string $studentId, array $data): array
    {
        return TenantDB::transaction(function () use ($studentId, $data): array {
            $this->students->visible($studentId);
            $blood = $data['bloodType'];
            if ($blood !== null && trim($blood) !== '' && ! in_array($blood, self::BLOOD_TYPES, true)) {
                throw new DomainProblem('invalid-blood-type', "Unknown blood type {$blood}");
            }
            if (mb_strlen($data['alertSummary'] ?? '') > 200) {
                throw new DomainProblem('alert-too-long', 'alertSummary must be at most 200 characters');
            }
            $contacts = array_map(static fn (array $c): array => [
                'name' => $c['name'] === null ? null : trim($c['name']),
                'phone' => Phones::require($c['phone'], 'emergency contact phone'),
                'relation' => $c['relation'] === null ? null : trim($c['relation']),
            ], $data['emergencyContacts'] ?? []);
            $m = MedicalProfile::query()->where('student_id', $studentId)->first() ?? new MedicalProfile(['student_id' => $studentId]);
            $m->blood_type = self::blank($blood) ? null : $blood;
            $m->allergies_enc = $this->enc->encrypt(self::blank($data['allergies']) ? null : $data['allergies']);
            $m->conditions_enc = $this->enc->encrypt(self::blank($data['conditions']) ? null : $data['conditions']);
            $m->medications_enc = $this->enc->encrypt(self::blank($data['medications']) ? null : $data['medications']);
            $alert = $data['alertSummary'] === null ? '' : trim($data['alertSummary']);
            $m->alert_summary = $alert === '' ? null : $alert;
            // Jackson's compact form: unescaped slashes and unicode.
            $m->emergency_contacts_enc = $this->enc->encrypt(json_encode($contacts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $m->save();
            $this->audit->record('people.medical.update', 'Student', $studentId);

            return [
                'bloodType' => $m->blood_type, 'allergies' => $data['allergies'], 'conditions' => $data['conditions'], 'medications' => $data['medications'],
                'alertSummary' => $m->alert_summary, 'emergencyContacts' => $contacts,
            ];
        });
    }

    /**
     * Allergies in the student's medical file, one per entry, for the canteen's safety check.
     *
     * @return list<string>
     */
    public function allergies(string $studentId): array
    {
        $raw = $this->enc->decrypt(MedicalProfile::query()->where('student_id', $studentId)->value('allergies_enc')) ?? '';
        $parts = array_map(trim(...), preg_split('/[,،;؛\n\/]/u', $raw) ?: []);

        return array_values(array_unique(array_filter($parts, static fn (string $p): bool => $p !== '')));
    }

    private static function blank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }

    /** @return list<array{name: string|null, phone: string|null, relation: string|null}> */
    private static function contacts(mixed $decoded): array
    {
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $c) {
            if (is_array($c)) {
                $out[] = [
                    'name' => isset($c['name']) && is_string($c['name']) ? $c['name'] : null,
                    'phone' => isset($c['phone']) && is_string($c['phone']) ? $c['phone'] : null,
                    'relation' => isset($c['relation']) && is_string($c['relation']) ? $c['relation'] : null,
                ];
            }
        }

        return $out;
    }
}
