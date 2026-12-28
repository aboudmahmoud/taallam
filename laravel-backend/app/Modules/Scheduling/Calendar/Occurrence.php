<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Calendar;

use App\Platform\Http\Binding;
use App\Platform\Time\Instant;
use DateTimeImmutable;

/** Contract schema CalendarOccurrence (Kotlin `OccurrenceDto`); allDay is additive (holidays, events). */
final readonly class Occurrence
{
    public const array KINDS = ['LESSON', 'SUBSTITUTION', 'EVENT', 'HOLIDAY', 'EXAM', 'TUTORING', 'LIVE_CLASS'];

    /** @param array<string, string> $title */
    public function __construct(
        public string $kind,
        public array $title,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public ?string $subjectId = null,
        public ?string $teacherId = null,
        public ?string $roomId = null,
        public ?string $classSectionId = null,
        public ?string $refId = null,
        public ?string $onlineUrl = null,
        public bool $allDay = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind, 'title' => Binding::show($this->title), 'startsAt' => Instant::toJson($this->startsAt), 'endsAt' => Instant::toJson($this->endsAt),
            'subjectId' => $this->subjectId, 'teacherId' => $this->teacherId, 'roomId' => $this->roomId, 'classSectionId' => $this->classSectionId,
            'refId' => $this->refId, 'onlineUrl' => $this->onlineUrl, 'allDay' => $this->allDay,
        ];
    }
}
