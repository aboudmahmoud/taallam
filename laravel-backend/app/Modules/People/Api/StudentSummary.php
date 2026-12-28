<?php

declare(strict_types=1);

namespace App\Modules\People\Api;

use JsonSerializable;

/** Contract schema StudentSummary (Kotlin `StudentSummary`). */
final readonly class StudentSummary implements JsonSerializable
{
    /**
     * @param  array<string, string>  $fullName  stored LocalizedText
     * @param  array<string, string>|null  $className  stored LocalizedText
     */
    public function __construct(
        public string $id,
        public string $studentCode,
        public array $fullName,
        public ?string $photoUrl,
        public ?string $classId,
        public ?array $className,
        public string $status,
        public bool $hasMedicalAlert,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'studentCode' => $this->studentCode,
            'fullName' => ['ar' => $this->fullName['ar'] ?? '', 'en' => $this->fullName['en'] ?? null],
            'photoUrl' => $this->photoUrl,
            'classId' => $this->classId,
            'className' => $this->className === null ? null : ['ar' => $this->className['ar'] ?? '', 'en' => $this->className['en'] ?? null],
            'status' => $this->status,
            'hasMedicalAlert' => $this->hasMedicalAlert,
        ];
    }
}
