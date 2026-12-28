<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Levels;

use Carbon\CarbonImmutable;

/** The columns of a level table: whole school weeks (Saturday to Friday) or calendar months. */
final readonly class LevelPeriods
{
    /** @var list<array{key: string, startsOn: string, endsOn: string}> */
    private array $all;

    public function __construct(public string $unit, CarbonImmutable $from, CarbonImmutable $to)
    {
        $all = [];
        for ($start = $this->startOf($from); $start <= $to; $start = $next) {
            $next = $unit === 'WEEK' ? $start->addWeek() : $start->addMonth();
            $all[] = ['key' => $start->toDateString(), 'startsOn' => $start->toDateString(), 'endsOn' => $next->subDay()->toDateString()];
        }
        $this->all = $all;
    }

    /** @return list<array{key: string, startsOn: string, endsOn: string}> */
    public function all(): array
    {
        return $this->all;
    }

    /** @return array{0: string, 1: string} first and last day */
    public function range(): array
    {
        return [$this->all[0]['startsOn'], $this->all[count($this->all) - 1]['endsOn']];
    }

    public function keyOf(string $day): string
    {
        return $this->startOf(CarbonImmutable::parse($day))->toDateString();
    }

    private function startOf(CarbonImmutable $day): CarbonImmutable
    {
        return $this->unit === 'WEEK' ? $day->subDays(($day->dayOfWeekIso - 6 + 7) % 7) : $day->startOfMonth();
    }
}
