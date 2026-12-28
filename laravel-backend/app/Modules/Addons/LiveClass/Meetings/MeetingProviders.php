<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass\Meetings;

/** The providers configured on this server (Kotlin `MeetingProviders`): extra (tagged) ones first, then Jitsi and Zoom when their settings are there. */
final readonly class MeetingProviders
{
    public const string TAG = 'liveclass.meeting-providers';

    /** @param  list<MeetingProvider>  $list */
    public function __construct(private array $list) {}

    /** @param  iterable<MeetingProvider>  $extra */
    public static function fromConfig(iterable $extra): self
    {
        $list = [...$extra];
        $jitsi = (string) config('taallam.liveclass.jitsi.base_url', '');
        if (trim($jitsi) !== '') {
            $list[] = new JitsiProvider($jitsi);
        }
        $account = (string) config('taallam.liveclass.zoom.account_id', '');
        $client = (string) config('taallam.liveclass.zoom.client_id', '');
        $secret = (string) config('taallam.liveclass.zoom.client_secret', '');
        if (trim($account) !== '' && trim($client) !== '' && trim($secret) !== '') {
            $list[] = new ZoomProvider($account, $client, $secret);
        }

        return new self(array_values($list));
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(static fn (MeetingProvider $p): string => $p->key(), $this->list);
    }

    public function get(string $key): ?MeetingProvider
    {
        foreach ($this->list as $p) {
            if ($p->key() === $key) {
                return $p;
            }
        }

        return null;
    }
}
