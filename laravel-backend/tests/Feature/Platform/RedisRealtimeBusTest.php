<?php

declare(strict_types=1);

use App\Platform\Realtime\Drivers\RedisRealtimeBus;
use App\Platform\Realtime\Drivers\RedisRealtimeFeed;
use Illuminate\Support\Sleep;

/*
| The Redis bus (P09-T06) against a stand-in Redis that speaks RESP2 on a local socket: the feed authenticates,
| subscribes, reads push messages split across reads, and opens its connection again after Redis went away.
*/

it('subscribes, reads what is published and comes back after Redis went away', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    [, $port] = explode(':', (string) stream_socket_get_name($server, false));
    $published = [];
    $bus = new RedisRealtimeBus(static function (string $channel, string $message) use (&$published): int {
        $published[] = [$channel, $message];

        return 1;
    }, '127.0.0.1', (int) $port, null, 'secret');

    $feed = $bus->subscribe(['taallam_chat']);
    $client = stream_socket_accept($server, 2);
    $hello = '';
    while (! str_contains($hello, 'taallam_chat')) {
        $hello .= fread($client, 1024);
    }
    expect($hello)->toBe(RedisRealtimeFeed::command(['AUTH', 'secret']).RedisRealtimeFeed::command(['SUBSCRIBE', 'taallam_chat']))
        ->and($feed->stream())->toBeResource();

    $message = static fn (string $payload): string => "*3\r\n\$7\r\nmessage\r\n\$12\r\ntaallam_chat\r\n\$".strlen($payload)."\r\n{$payload}\r\n";
    fwrite($client, "+OK\r\n*3\r\n\$9\r\nsubscribe\r\n\$12\r\ntaallam_chat\r\n:1\r\n");
    $event = $message('{"t":"x","type":"message","c":"عربي"}');
    fwrite($client, $message('{"type":"typing"}').substr($event, 0, 20));
    Sleep::usleep(50_000);
    expect($feed->poll())->toBe([['channel' => 'taallam_chat', 'payload' => ['type' => 'typing']]]);
    fwrite($client, substr($event, 20));
    Sleep::usleep(50_000);
    expect($feed->poll())->toBe([['channel' => 'taallam_chat', 'payload' => ['t' => 'x', 'type' => 'message', 'c' => 'عربي']]]);

    $bus->publish('taallam_chat', ['c' => 'عربي']);
    expect($published)->toBe([['taallam_chat', '{"c":"عربي"}']]);

    // Redis restarts: the feed notices and subscribes again.
    fclose($client);
    Sleep::usleep(50_000);
    expect($feed->poll())->toBe([])->and($feed->stream())->toBeNull();
    Sleep::usleep(1_050_000);
    $feed->poll();
    $again = stream_socket_accept($server, 2);
    $hello = '';
    while (! str_contains($hello, 'taallam_chat')) {
        $hello .= fread($again, 1024);
    }
    expect($hello)->toContain('SUBSCRIBE');
    $feed->close();
    fclose($server);
});

it('reads RESP2 replies piece by piece', function (): void {
    $buffer = "*2\r\n\$3\r\nabc\r\n\$-1\r\n:42\r\n-ERR wrong\r\n*1\r\n\$5\r\nhel";
    expect(RedisRealtimeFeed::parse($buffer))->toBe(['abc', null])
        ->and(RedisRealtimeFeed::parse($buffer))->toBe(42)
        ->and(RedisRealtimeFeed::parse($buffer))->toBe(['-', 'ERR wrong'])
        ->and(RedisRealtimeFeed::parse($buffer))->toBeNull()
        ->and($buffer)->toBe("*1\r\n\$5\r\nhel");
});
