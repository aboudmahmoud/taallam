<?php

declare(strict_types=1);

use App\Platform\Outbox\OutboxRelay;
use App\Platform\Realtime\Drivers\DatabaseRealtimeBus;
use App\Platform\Realtime\Gateway\StompGateway;
use App\Platform\Realtime\RealtimeBus;
use App\Platform\Realtime\Stomp\Frame;
use App\Platform\Realtime\Stomp\WebSocket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Communication\ChatSchool;
use Tests\Support\Communication\StompClient;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| Chat in real time (R23.3, Kotlin ChatRealtimeIT): STOMP over a WebSocket at /ws, as the web and mobile apps speak it.
| The gateways run in this process on the test's database connection and hand events to each other through the
| database bus, as two gateway processes would.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    app()->instance(RealtimeBus::class, new DatabaseRealtimeBus);
    $this->gateways = [];
});

afterEach(function (): void {
    foreach ($this->gateways as $g) {
        $g->close();
    }
});

/** @return array{0: StompGateway, 1: string} */
function gateway(): array
{
    $g = resolve(StompGateway::class);
    $address = $g->listen('127.0.0.1', 0);
    $t = test();
    $t->gateways = [...$t->gateways, $g];

    return [$g, $address];
}

/** @param array<string, string> $auth */
function tokenOf(array $auth): string
{
    return substr($auth['Authorization'], 7);
}

it('delivers the same conversation in the same order through two gateways', function (): void {
    $c = ChatSchool::setup('chatrt', 82, $this->otp);
    ChatSchool::savePolicy($c, static fn (array $doc): array => [...$doc, 'quietHours' => null]);
    [, $a] = gateway();
    [, $b] = gateway();
    $teacher = StompClient::connect($this->gateways, $a, tokenOf($c['teacher']));
    $student = StompClient::connect($this->gateways, $b, tokenOf($c['students'][0]));

    $conv = $this->postJson('/api/v1/conversations', ['kind' => 'CLASS', 'contextRef' => $c['s']->classes['G1-A']], $c['teacher'])->assertCreated()->json();
    $id = $conv['id'];
    expect(array_column($conv['members'], 'userId'))->toContain($c['teacherUser'], ...$c['studentUsers']);
    $student->until(static fn (): bool => in_array(['conversation', $id], array_map(static fn (array $e): array => [$e['type'], $e['conversationId']], $student->chat), true));

    // STOMP sends on gateway B interleaved with REST sends.
    for ($i = 1; $i <= 3; $i++) {
        $student->send('/app/chat.send', ['conversationId' => $id, 'clientMsgId' => "s-{$i}", 'body' => "سؤال رقم {$i}"]);
        $student->until(static fn (): bool => count($student->acks) === $i);
        $this->postJson("/api/v1/conversations/{$id}/messages", ['clientMsgId' => "t-{$i}", 'body' => "إجابة رقم {$i}"], $c['teacher'])->assertCreated();
    }
    $teacher->until(static fn (): bool => count($teacher->messages()) === 6 && count($student->messages()) === 6);
    expect(array_column($teacher->messages(), 'seq'))->toBe([1, 2, 3, 4, 5, 6])
        ->and(array_column($student->messages(), 'id'))->toBe(array_column($teacher->messages(), 'id'))
        ->and(array_column($student->acks, 'clientMsgId'))->toBe(['s-1', 's-2', 's-3'])
        ->and(array_column($student->acks, 'seq'))->toBe([1, 3, 5])
        ->and($student->acks[0]['conversationId'])->toBe($id)->and($student->acks[0]['id'])->toBe($student->messages()[0]['id']);

    // A resend after a lost acknowledgement does not create a second message.
    $student->send('/app/chat.send', ['conversationId' => $id, 'clientMsgId' => 's-1', 'body' => 'سؤال رقم 1']);
    $student->until(static fn (): bool => count($student->acks) === 4);
    expect($student->acks[3]['seq'])->toBe(1)->and($this->getJson("/api/v1/conversations/{$id}/messages", $c['teacher'])->assertOk()->json())->toHaveCount(6);

    // Read receipts cross gateways; typing goes to everyone but the typist.
    $this->postJson("/api/v1/conversations/{$id}/messages", ['clientMsgId' => 't-4', 'body' => 'إجابة أخيرة'], $c['teacher'])->assertCreated();
    $student->until(static fn (): bool => count($student->messages()) === 7);
    $student->send('/app/chat.read', ['conversationId' => $id, 'lastReadSeq' => 7]);
    $teacher->until(static fn (): bool => array_filter($teacher->chat, static fn (array $e): bool => $e['type'] === 'read' && $e['userId'] === $c['studentUsers'][0] && $e['seq'] === 7) !== []);
    $student->send('/app/chat.typing', ['conversationId' => $id]);
    $teacher->until(static fn (): bool => array_filter($teacher->chat, static fn (array $e): bool => $e['type'] === 'typing' && $e['displayName'] === 'أحمد محمود') !== []);
    $teacher->send('/app/chat.typing', ['conversationId' => $id]);
    $student->until(static fn (): bool => array_filter($student->chat, static fn (array $e): bool => $e['type'] === 'typing' && $e['userId'] === $c['teacherUser']) !== []);
    expect(array_filter($student->chat, static fn (array $e): bool => $e['type'] === 'typing' && $e['userId'] === $c['studentUsers'][0]))->toBe([]);

    // Problems go to the sender's error queue with the clientMsgId; the session stays.
    $student->send('/app/chat.send', ['conversationId' => $id, 'clientMsgId' => 's-bad', 'body' => 'يا غبي']);
    $student->until(static fn (): bool => $student->errors !== []);
    expect($student->errors[0])->toMatchArray(['clientMsgId' => 's-bad', 'conversationId' => $id, 'code' => 'message-blocked', 'id' => null])
        ->and($teacher->errors)->toBe([]);
    $student->send('/app/chat.send', ['clientMsgId' => 's-none', 'body' => 'بدون محادثة']);
    $student->until(static fn (): bool => count($student->errors) === 2);
    expect($student->errors[1]['code'])->toBe('conversation-required')->and($student->closed)->toBeFalse();

    // An edit made over REST shows on both.
    $first = $student->messages()[0]['id'];
    $this->patchJson("/api/v1/messages/{$first}", ['pinned' => true], $c['teacher'])->assertOk();
    $student->until(static fn (): bool => array_filter($student->chat, static fn (array $e): bool => $e['type'] === 'update' && $e['message']['pinned'] === true) !== []);

    // The classmate is not connected: an in-app notification instead; the connected student got none.
    while (resolve(OutboxRelay::class)->relayOnce() > 0);
    $chatNotes = fn (array $auth): array => array_filter($this->getJson('/api/v1/notifications', $auth)->assertOk()->json('items'), static fn (array $n): bool => $n['eventKey'] === 'chat.message');
    expect($chatNotes($c['students'][1]))->not->toBe([])->and($chatNotes($c['students'][0]))->toBe([]);

    $teacher->disconnect();
    $student->disconnect();
    $student->pump();
});

it('lets every pair of roles talk live, and nobody hears a conversation of others', function (): void {
    $c = ChatSchool::setup('chatpairs', 83, $this->otp);
    ChatSchool::savePolicy($c, static function (array $doc): array {
        $doc['quietHours'] = null;
        $doc['rules'] = array_map(static fn (array $r): array => $r['senderRole'] === 'student' && $r['recipientRole'] === 'teacher'
            ? [...$r, 'fromTime' => '00:00', 'toTime' => '23:59'] : $r, $doc['rules']);

        return $doc;
    });
    [, $a] = gateway();
    $connect = fn (array $auth): StompClient => StompClient::connect($this->gateways, $a, tokenOf($auth));
    $owner = $connect($c['owner']);
    $teacher = $connect($c['teacher']);
    $supervisor = $connect($c['supervisor']);
    $parent = $connect($c['parent']);
    $students = array_map($connect, $c['students']);
    $parentUser = ChatSchool::userOf($c['parent']);

    $direct = fn (array $auth, string $other): string => (string) $this->postJson('/api/v1/conversations', ['kind' => 'DIRECT', 'memberIds' => [$other]], $auth)->assertCreated()->json('id');
    $exchange = static function (string $conversation, StompClient $from, StompClient $to, string $body): void {
        $from->send('/app/chat.send', ['conversationId' => $conversation, 'clientMsgId' => "{$conversation}-{$body}", 'body' => $body]);
        $to->until(static fn (): bool => array_filter($to->messages(), static fn (array $m): bool => $m['conversationId'] === $conversation && $m['body'] === $body) !== []);
    };

    $ownerTeacher = $direct($c['owner'], $c['teacherUser']);
    $exchange($ownerTeacher, $owner, $teacher, 'اجتماع الساعة العاشرة');
    $exchange($ownerTeacher, $teacher, $owner, 'تمام');

    $studentTeacher = $direct($c['students'][0], $c['teacherUser']);
    $exchange($studentTeacher, $students[0], $teacher, 'سؤال عن الواجب');
    $exchange($studentTeacher, $teacher, $students[0], 'راجع الدرس الثالث');
    // Supervised: the branch supervisor follows it live.
    $supervisor->until(static fn (): bool => count(array_filter($supervisor->messages(), static fn (array $m): bool => $m['conversationId'] === $studentTeacher)) === 2);

    $ownerParent = $direct($c['owner'], $parentUser);
    $exchange($ownerParent, $owner, $parent, 'موعد مجلس الآباء');
    $exchange($ownerParent, $parent, $owner, 'سأحضر');

    $group = (string) $this->postJson('/api/v1/conversations', ['kind' => 'CLASS', 'contextRef' => $c['s']->classes['G1-A']], $c['teacher'])->assertCreated()->json('id');
    $teacher->send('/app/chat.send', ['conversationId' => $group, 'clientMsgId' => 'g-1', 'body' => 'اختبار قصير غدًا']);
    foreach ($students as $s) {
        $s->until(static fn (): bool => array_filter($s->messages(), static fn (array $m): bool => $m['conversationId'] === $group) !== []);
    }
    $exchange($group, $students[1], $teacher, 'حاضر');
    $students[0]->until(static fn (): bool => array_filter($students[0]->messages(), static fn (array $m): bool => $m['conversationId'] === $group && $m['body'] === 'حاضر') !== []);

    expect(array_values(array_unique(array_column($parent->messages(), 'conversationId'))))->toBe([$ownerParent])
        ->and(array_values(array_unique(array_column($students[1]->messages(), 'conversationId'))))->toBe([$group]);

    // A student may not message another student directly: the error says why.
    $students[0]->send('/app/chat.send', ['conversationId' => $ownerTeacher, 'clientMsgId' => 'x', 'body' => 'تجسس']);
    $students[0]->until(static fn (): bool => $students[0]->errors !== []);
    expect($students[0]->errors[0]['code'])->toBe('not-found')->and($teacher->messages())->not->toContain('تجسس');
});

it('speaks STOMP and refuses what it must', function (): void {
    $c = ChatSchool::setup('chatproto', 84, $this->otp);
    [$g, $a] = gateway();

    // No connection without a valid token, and nothing before CONNECT.
    $forged = StompClient::open($this->gateways, $a);
    $forged->frame(new Frame('CONNECT', ['accept-version' => '1.2', 'Authorization' => 'Bearer forged']));
    $forged->until(static fn (): bool => $forged->closed);
    expect($forged->last('ERROR')?->header('message'))->toBe('unauthenticated')->and($forged->last('CONNECTED'))->toBeNull();
    $early = StompClient::open($this->gateways, $a);
    $early->frame(new Frame('SUBSCRIBE', ['id' => '0', 'destination' => '/user/queue/chat']));
    $early->until(static fn (): bool => $early->closed);
    expect($early->last('ERROR')?->header('message'))->toBe('unauthenticated');

    // Only one's own queues.
    $teacher = StompClient::connect($this->gateways, $a, tokenOf($c['teacher']));
    $connected = $teacher->last('CONNECTED');
    expect($connected?->header('version'))->toBe('1.2')->and($connected?->header('heart-beat'))->toBe('10000,10000')
        ->and($connected?->header('user-name'))->toBe($c['teacherUser'])->and($g->online($c['teacherUser']))->toBe(3);
    $snoop = StompClient::connect($this->gateways, $a, tokenOf($c['students'][0]));
    $snoop->subscribe('/topic/conversations');
    $snoop->until(static fn (): bool => $snoop->closed);
    expect($snoop->last('ERROR')?->header('message'))->toBe('forbidden-destination')->and($g->online($c['studentUsers'][0]))->toBe(0);

    // Presence follows the sessions.
    expect(GradingClass::asSystem($c['tenantId'], static fn () => DB::table('communication_presence')->pluck('user_id')->all()))
        ->toBe([$c['teacherUser']]);

    // Pings get pongs; a frame split over WebSocket fragments and TCP reads is put back together.
    $teacher->raw(WebSocket::clientFrame('hi', WebSocket::PING));
    $send = (new Frame('SEND', ['destination' => '/app/none', 'receipt' => 'split']))->encode();
    $teacher->raw(substr(WebSocket::clientFrame(substr($send, 0, 10), WebSocket::TEXT), 0, 0));
    $first = WebSocket::clientFrame(substr($send, 0, 10), WebSocket::TEXT);
    $first[0] = chr(ord($first[0]) & 0x7F);
    $teacher->raw(substr($first, 0, 5));
    $teacher->pump();
    $teacher->raw(substr($first, 5).WebSocket::clientFrame(substr($send, 10), 0x0));
    $teacher->until(static fn (): bool => $teacher->receipt('split'));

    // The token runs out: the next frame ends the session.
    $this->travelTo(CarbonImmutable::now()->addDay());
    $teacher->send('/app/chat.typing', ['conversationId' => '00000000-0000-0000-0000-000000000000']);
    $teacher->until(static fn (): bool => $teacher->closed);
    expect($teacher->last('ERROR')?->header('message'))->toBe('token-expired');
    $this->travelBack();

    // Not the endpoint, or a page from another site.
    expect(StompClient::open($this->gateways, $a, path: '/other')->handshakeStatus())->toBe(404)
        ->and(StompClient::open($this->gateways, $a, ['Origin' => 'https://evil.example'])->handshakeStatus())->toBe(403)
        ->and(StompClient::open($this->gateways, $a, ['Origin' => 'http://localhost:5173'])->handshakeStatus())->toBe(101);
});
