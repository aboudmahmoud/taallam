<?php

declare(strict_types=1);

use App\Modules\Addons\LiveClass\Meetings\Meeting;
use App\Modules\Addons\LiveClass\Meetings\MeetingProviderException;
use App\Modules\Addons\LiveClass\Meetings\MeetingProviders;
use App\Modules\Addons\LiveClass\Meetings\MeetingRequest;
use App\Modules\Addons\LiveClass\Meetings\ZoomProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

it('offers a provider only once its settings are there', function (): void {
    config(['taallam.liveclass.jitsi.base_url' => '', 'taallam.liveclass.zoom.account_id' => 'a', 'taallam.liveclass.zoom.client_id' => 'c', 'taallam.liveclass.zoom.client_secret' => '']);
    expect(MeetingProviders::fromConfig([])->keys())->toBe([]);
    config(['taallam.liveclass.jitsi.base_url' => 'https://meet.example.test/', 'taallam.liveclass.zoom.client_secret' => 's']);
    $p = MeetingProviders::fromConfig([]);
    expect($p->keys())->toBe(['JITSI', 'ZOOM']);
    $room = $p->get('JITSI')?->create(new MeetingRequest('x', CarbonImmutable::now(), 45, 'Africa/Cairo'));
    expect($room?->joinUrl)->toMatch('#^https://meet\.example\.test/taallam-[A-Za-z0-9_-]{24}$#')->and($room?->hostUrl)->toBe($room?->joinUrl);
});

it('opens and removes a Zoom meeting with the account credentials', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'zoom.test/oauth/token*' => Http::response(['access_token' => 'tok']),
        'api.zoom.test/v2/users/me/meetings' => Http::response(['id' => 123, 'join_url' => 'https://zoom.test/j/123', 'start_url' => 'https://zoom.test/s/123'], 201),
        'api.zoom.test/v2/meetings/123' => Http::response(null, 204),
    ]);
    $zoom = new ZoomProvider('acc', 'cid', 'sec', 'https://zoom.test', 'https://api.zoom.test/v2');
    $m = $zoom->create(new MeetingRequest('حصة', CarbonImmutable::parse('2026-03-01T06:00:00Z'), 45, 'Africa/Cairo'));
    expect($m->ref)->toBe('123')->and($m->hostUrl)->toBe('https://zoom.test/s/123');
    $zoom->cancel('123');
    Http::assertSent(static fn ($r): bool => str_contains($r->url(), 'users/me/meetings') && $r['settings']['waiting_room'] === true && $r['start_time'] === '2026-03-01T06:00:00Z'
        && $r->hasHeader('Authorization', 'Bearer tok'));
    Http::assertSent(static fn ($r): bool => str_contains($r->url(), 'oauth/token') && $r->hasHeader('Authorization', 'Basic '.base64_encode('cid:sec')));
});

it('reports a refusal as a provider failure', function (): void {
    Http::preventStrayRequests();
    Http::fake(['zoom.test/oauth/token*' => Http::response(['reason' => 'bad'], 401)]);
    expect(fn (): Meeting => (new ZoomProvider('acc', 'cid', 'sec', 'https://zoom.test', 'https://api.zoom.test/v2'))->create(new MeetingRequest('x', CarbonImmutable::now(), 45, 'UTC')))
        ->toThrow(MeetingProviderException::class);
});
