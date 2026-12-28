<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass\Meetings;

/** Jitsi Meet (Kotlin `JitsiProvider`): a room exists as soon as someone opens its address, so a long random name is what keeps strangers out. */
final readonly class JitsiProvider implements MeetingProvider
{
    public function __construct(private string $baseUrl) {}

    public function key(): string
    {
        return 'JITSI';
    }

    public function create(MeetingRequest $request): Meeting
    {
        $room = 'taallam-'.rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $url = rtrim($this->baseUrl, '/').'/'.$room;

        return new Meeting(null, $url, $url);
    }

    public function cancel(string $ref): void {}
}
