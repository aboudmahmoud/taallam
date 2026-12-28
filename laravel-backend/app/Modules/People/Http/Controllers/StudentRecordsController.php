<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Controllers;

use App\Modules\People\Models\PersonDocument;
use App\Modules\People\Students\StudentRecords;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A student's documents and medical file (part of Kotlin `StudentsController`). */
final readonly class StudentRecordsController
{
    public function __construct(private StudentRecords $records) {}

    /** @return list<array<string, mixed>> */
    public function documents(string $id): array
    {
        return array_map(self::document(...), $this->records->documentsOf(strtolower($id)));
    }

    public function addDocument(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        if (($b['verification'] ?? null) !== null) {
            Binding::enum($b['verification'], ['PENDING', 'VERIFIED', 'REJECTED']);
        }
        $d = $this->records->addDocument(
            strtolower($id), Binding::enum($b['docType'] ?? null, StudentRecords::DOC_TYPES), Binding::uuid($b['fileId'] ?? null), Binding::optionalDate($b['expiresOn'] ?? null),
        );

        return response()->json(self::document($d), 201);
    }

    /** @return array<string, mixed> */
    public function medical(string $id): array
    {
        return $this->records->medicalOf(strtolower($id));
    }

    /** @return array<string, mixed> */
    public function updateMedical(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());
        $contacts = ($b['emergencyContacts'] ?? null) === null ? null : array_map(static function (mixed $c): array {
            $c = Binding::object($c);

            return ['name' => Binding::optionalString($c['name'] ?? null), 'phone' => Binding::optionalString($c['phone'] ?? null), 'relation' => Binding::optionalString($c['relation'] ?? null)];
        }, Binding::list($b['emergencyContacts']));

        return $this->records->updateMedical(strtolower($id), [
            'bloodType' => Binding::optionalString($b['bloodType'] ?? null), 'allergies' => Binding::optionalString($b['allergies'] ?? null),
            'conditions' => Binding::optionalString($b['conditions'] ?? null), 'medications' => Binding::optionalString($b['medications'] ?? null),
            'alertSummary' => Binding::optionalString($b['alertSummary'] ?? null), 'emergencyContacts' => $contacts,
        ]);
    }

    /** @return array<string, mixed> contract `PersonDocument` */
    public static function document(PersonDocument $d): array
    {
        return ['id' => $d->id, 'docType' => $d->doc_type, 'fileId' => $d->file_id, 'expiresOn' => $d->expires_on?->toDateString(), 'verification' => $d->verification];
    }
}
