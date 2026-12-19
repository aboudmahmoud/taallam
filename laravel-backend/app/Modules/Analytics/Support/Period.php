<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Support;

use Carbon\CarbonImmutable;

/** The period a query covers (contract PeriodFilter): one assessment, a grading period's dates, or a date range. */
final readonly class Period
{
    public function __construct(public string $kind, public ?string $assessmentId, public CarbonImmutable $from, public CarbonImmutable $to) {}

    public static function range(CarbonImmutable $from, CarbonImmutable $to): self
    {
        return new self('RANGE', null, $from, $to);
    }

    /** @return array{periodKind: string, periodRef: string|null, from: string|null, to: string|null} */
    public function json(): array
    {
        return [
            'periodKind' => $this->kind, 'periodRef' => $this->assessmentId,
            'from' => $this->assessmentId === null ? $this->from->toDateString() : null, 'to' => $this->assessmentId === null ? $this->to->toDateString() : null,
        ];
    }
}
