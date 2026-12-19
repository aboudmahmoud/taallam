<?php

declare(strict_types=1);

namespace Tests\Support\Addons;

use App\Modules\Addons\LiveClass\Meetings\Meeting;
use App\Modules\Addons\LiveClass\Meetings\MeetingProvider;
use App\Modules\Addons\LiveClass\Meetings\MeetingProviders;
use App\Modules\Addons\LiveClass\Meetings\MeetingRequest;

/** Stands in for Zoom (Kotlin `FakeMeetings`): records what was opened and cancelled. */
final class FakeMeetings implements MeetingProvider
{
    /** @var list<MeetingRequest> */
    public array $created = [];

    /** @var list<string> */
    public array $cancelled = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(MeetingProviders::class, new MeetingProviders([$fake]));

        return $fake;
    }

    public function key(): string
    {
        return 'ZOOM';
    }

    public function create(MeetingRequest $request): Meeting
    {
        $this->created[] = $request;
        $n = count($this->created);

        return new Meeting("m{$n}", "https://zoom.test/j/{$n}", "https://zoom.test/s/{$n}");
    }

    public function cancel(string $ref): void
    {
        $this->cancelled[] = $ref;
    }
}
