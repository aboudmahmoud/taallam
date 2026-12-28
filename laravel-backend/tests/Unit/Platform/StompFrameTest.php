<?php

declare(strict_types=1);

use App\Platform\Realtime\Stomp\Frame;
use App\Platform\Realtime\Stomp\FrameException;
use App\Platform\Realtime\Stomp\WebSocket;

/* STOMP 1.2 frames and the WebSocket framing under them (P09-T04). */

it('reads frames off a stream, heart-beats and partial frames included', function (): void {
    $buffer = "\n\r\nSEND\ndestination:/app/chat.send\ncontent-type:application/json\n\n{\"a\":1}\0SUBSCRIBE\r\nid:0\r\ndestination:/user/queue/chat\r\n\r\n\0MESS";
    $frames = [];
    while (($f = Frame::parse($buffer)) !== null) {
        $frames[] = $f;
    }
    expect(array_map(static fn (Frame $f): string => $f->command, $frames))->toBe(['', '', 'SEND', 'SUBSCRIBE'])
        ->and($frames[2]->header('destination'))->toBe('/app/chat.send')->and($frames[2]->body)->toBe('{"a":1}')
        ->and($frames[3]->header('id'))->toBe('0')->and($buffer)->toBe('MESS');
});

it('honours content-length, escapes and the first of repeated headers', function (): void {
    $body = "a\0b";
    $buffer = "SEND\ndestination:/x\ncontent-length:3\nfoo:a\\cb\\nc\\\\\nfoo:second\n\n{$body}\0";
    $f = Frame::parse($buffer);
    expect($f?->body)->toBe($body)->and($f?->header('foo'))->toBe("a:b\nc\\")->and($buffer)->toBe('');

    $round = (new Frame('MESSAGE', ['destination' => '/user/queue/chat', 'x' => "1:2\n"], '{"ü":"عربي"}'))->encode();
    $again = Frame::parse($round);
    expect($again?->header('x'))->toBe("1:2\n")->and($again?->body)->toBe('{"ü":"عربي"}')->and($again?->header('content-length'))->toBe((string) strlen('{"ü":"عربي"}'));

    // CONNECT headers are not escaped (STOMP 1.2 §Value Encoding).
    $connect = "CONNECT\nAuthorization:Bearer a\\b\n\n\0";
    expect(Frame::parse($connect)?->header('Authorization'))->toBe('Bearer a\\b');
});

it('refuses what is not STOMP', function (): void {
    $cases = [
        "send\n\n\0" => 'malformed-frame', // lower-case command
        "SEND\nnocolon\n\n\0" => 'malformed-frame',
        "SEND\na:\\t\n\n\0" => 'malformed-frame', // unknown escape
        "SEND\ncontent-length:1\n\nab\0" => 'malformed-frame', // body longer than its length
        "SEND\n\n".str_repeat('x', Frame::MAX_BYTES + 1) => 'frame-too-large',
    ];
    foreach ($cases as $bytes => $code) {
        $buffer = $bytes;
        expect(static function () use ($buffer): void {
            Frame::parse($buffer);
        })->toThrow(FrameException::class, $code);
    }
});

it('frames WebSocket messages both ways', function (): void {
    foreach ([0, 125, 126, 70_000] as $size) {
        $payload = str_repeat('م', intdiv($size, 2)).str_repeat('x', $size % 2);
        $buffer = WebSocket::clientFrame($payload).'rest';
        $frame = WebSocket::decode($buffer, 1_000_000);
        expect($frame)->toBe(['fin' => true, 'opcode' => WebSocket::TEXT, 'payload' => $payload])->and($buffer)->toBe('rest');
    }
    $half = substr(WebSocket::clientFrame('hello'), 0, 4);
    expect(WebSocket::decode($half, 100))->toBeNull()
        ->and(bin2hex(WebSocket::encode('hi')))->toBe('8102'.bin2hex('hi'))
        ->and(static function (): void {
            $unmasked = WebSocket::encode('hi');
            WebSocket::decode($unmasked, 100);
        })->toThrow(FrameException::class, 'unmasked-frame');
});

it('answers the opening handshake', function (): void {
    $request = "GET /ws HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: keep-alive, Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
        ."Sec-WebSocket-Version: 13\r\nSec-WebSocket-Protocol: v10.stomp, v12.stomp\r\nOrigin: https://app.taallam.example\r\n\r\n";
    $buffer = $request;
    $shake = WebSocket::handshake($buffer, '/ws', ['https://*.taallam.example']);
    // RFC 6455 §1.3's example key.
    expect($shake['open'] ?? null)->toBeTrue()->and($shake['response'] ?? '')->toContain('Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=')
        ->toContain('Sec-WebSocket-Protocol: v12.stomp')->and($buffer)->toBe('');
    $partial = substr($request, 0, 20);
    expect(WebSocket::handshake($partial, '/ws', []))->toBeNull();
    $foreign = str_replace('https://app.taallam.example', 'https://evil.example', $request);
    expect(WebSocket::handshake($foreign, '/ws', ['https://*.taallam.example']))->toBe(['response' => "HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n", 'open' => false]);
});
