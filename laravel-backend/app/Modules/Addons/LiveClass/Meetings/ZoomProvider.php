<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass\Meetings;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Zoom with a server-to-server OAuth app of the institution's Zoom account (Kotlin `ZoomProvider`). */
final readonly class ZoomProvider implements MeetingProvider
{
    public function __construct(
        private string $accountId,
        private string $clientId,
        private string $clientSecret,
        private string $oauthUrl = 'https://zoom.us',
        private string $apiUrl = 'https://api.zoom.us/v2',
    ) {}

    public function key(): string
    {
        return 'ZOOM';
    }

    public function create(MeetingRequest $request): Meeting
    {
        $r = $this->send(fn () => Http::timeout(20)->connectTimeout(10)->withToken($this->token())->asJson()->post("{$this->apiUrl}/users/me/meetings", [
            'topic' => mb_substr($request->title, 0, 200), 'type' => 2, 'start_time' => $request->startsAt->utc()->format('Y-m-d\TH:i:s\Z'), 'duration' => $request->durationMinutes,
            'timezone' => $request->timeZone,
            // Students wait until the teacher lets them in, and nothing is recorded to Zoom's cloud.
            'settings' => ['waiting_room' => true, 'join_before_host' => false, 'auto_recording' => 'none'],
        ]));
        if ($r->status() !== 201) {
            throw new MeetingProviderException("Zoom did not create the meeting ({$r->status()})");
        }
        $id = $r->json('id');
        $join = $r->json('join_url');
        $start = $r->json('start_url');
        if (! is_scalar($id) || ! is_string($join) || ! is_string($start)) {
            throw new MeetingProviderException('Zoom answered without the meeting links');
        }

        return new Meeting((string) $id, $join, $start);
    }

    public function cancel(string $ref): void
    {
        $r = $this->send(fn () => Http::timeout(20)->connectTimeout(10)->withToken($this->token())->delete("{$this->apiUrl}/meetings/".rawurlencode($ref)));
        if (! in_array($r->status(), [204, 404], true)) {
            throw new MeetingProviderException("Zoom did not delete the meeting ({$r->status()})");
        }
    }

    private function token(): string
    {
        $r = $this->send(fn () => Http::timeout(20)->connectTimeout(10)->withBasicAuth($this->clientId, $this->clientSecret)
            ->post("{$this->oauthUrl}/oauth/token?grant_type=account_credentials&account_id=".rawurlencode($this->accountId)));
        $token = $r->json('access_token');
        if ($r->status() !== 200 || ! is_string($token)) {
            throw new MeetingProviderException("Zoom refused the credentials ({$r->status()})");
        }

        return $token;
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException $e) {
            throw new MeetingProviderException('Zoom cannot be reached', previous: $e);
        }
    }
}
