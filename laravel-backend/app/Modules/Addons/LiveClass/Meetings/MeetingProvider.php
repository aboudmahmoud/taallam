<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass\Meetings;

/** A video meeting provider (Kotlin `MeetingProvider`, M34). Each is available only when its settings are configured on the server. */
interface MeetingProvider
{
    public function key(): string;

    /** @throws MeetingProviderException */
    public function create(MeetingRequest $request): Meeting;

    /**
     * Removes a meeting made by {@see create()}.
     *
     * @throws MeetingProviderException
     */
    public function cancel(string $ref): void;
}
