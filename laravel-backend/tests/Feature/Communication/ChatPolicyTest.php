<?php

declare(strict_types=1);

use App\Modules\Communication\Moderation\ChatSweeps;
use App\Platform\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Communication\ChatSchool;
use Tests\Support\Communication\RecordingRealtimeBus;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| AT-8.2 (Kotlin ChatPolicyIT): the chat policy at work. A student cannot open a private chat with a classmate; a student
| writes to a teacher only inside the allowed hours; the student–teacher chat is supervised and the branch supervisor reads
| it but cannot write in it; strangers cannot see it; profanity is blocked; resends are idempotent; read receipts,
| Arabic-normalized search and reports work.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    $this->bus = RecordingRealtimeBus::install();
});

/** Quiet hours off, and the student → teacher rule limited to [$from, $to). */
function studentTeacherWindow(CarbonImmutable $from, CarbonImmutable $to): Closure
{
    return static function (array $doc) use ($from, $to): array {
        $doc['quietHours'] = null;
        $doc['rules'] = array_map(static fn (array $r): array => $r['senderRole'] === 'student' && $r['recipientRole'] === 'teacher'
            ? [...$r, 'fromTime' => $from->format('H:i'), 'toTime' => $to->format('H:i')] : $r, $doc['rules']);

        return $doc;
    };
}

it('applies the policy, supervision and moderation', function (): void {
    $c = ChatSchool::setup('chatp', 81, $this->otp);
    $now = CarbonImmutable::now('Africa/Cairo');
    [$student, $classmate] = $c['students'];

    // Quiet hours off, and a student–teacher window that excludes now (the test runs at any hour).
    ChatSchool::savePolicy($c, studentTeacherWindow($now->addHours(2), $now->addHours(3)));

    // A student may not open a private chat with a classmate.
    $this->postJson('/api/v1/conversations', ['kind' => 'DIRECT', 'memberIds' => [$c['studentUsers'][1]]], $student)->assertStatus(403)->assertJsonPath('code', 'chat-direct-not-allowed');
    // Outside the allowed hours the student cannot reach the teacher.
    $this->postJson('/api/v1/conversations', ['kind' => 'DIRECT', 'memberIds' => [$c['teacherUser']]], $student)->assertStatus(403)->assertJsonPath('code', 'chat-outside-hours');

    // The student's contacts: the class teacher (not reachable now) and the branch supervisor; never the classmate.
    $contacts = collect($this->getJson('/api/v1/chat/contacts', $student)->assertOk()->json())->keyBy('userId');
    expect($contacts->keys()->all())->toContain($c['teacherUser'], $c['supervisorUser'])->not->toContain($c['studentUsers'][1])
        ->and($contacts[$c['teacherUser']]['allowedNow'])->toBeFalse()->and($contacts[$c['teacherUser']]['reason'])->toBe('chat-outside-hours');
    expect(array_column($this->getJson('/api/v1/chat/contacts?q='.urlencode('مريم'), $c['teacher'])->assertOk()->json(), 'userId'))->toContain($c['studentUsers'][1]);

    // Inside them the chat opens, supervised, with the branch supervisor as observer.
    ChatSchool::savePolicy($c, studentTeacherWindow($now->subHour(), $now->addHour()));
    $conv = $this->postJson('/api/v1/conversations', ['kind' => 'DIRECT', 'memberIds' => [$c['teacherUser']]], $student)->assertCreated()->json();
    expect($conv['supervised'])->toBeTrue()->and(array_column($conv['members'], 'role'))->toContain('OBSERVER');
    $id = $conv['id'];
    // Opening it again returns the same conversation.
    expect($this->postJson('/api/v1/conversations', ['kind' => 'DIRECT', 'memberIds' => [$c['teacherUser']]], $student)->assertCreated()->json('id'))->toBe($id);

    $first = $this->postJson("/api/v1/conversations/{$id}/messages", ['clientMsgId' => 'm-1', 'body' => 'مرحباً يا أستاذة، عندي سؤال في الكسور'], $student)->assertCreated()->json();
    expect($first['seq'])->toBe(1);
    expect($this->postJson("/api/v1/conversations/{$id}/messages", ['clientMsgId' => 'm-1', 'body' => 'مرحباً يا أستاذة، عندي سؤال في الكسور'], $student)->assertCreated()->json('id'))->toBe($first['id']);
    $this->postJson("/api/v1/conversations/{$id}/messages", ['clientMsgId' => 'm-2', 'body' => 'أنت غَبي'], $student)->assertStatus(422)->assertJsonPath('code', 'message-blocked');
    $this->postJson("/api/v1/conversations/{$id}/messages", ['clientMsgId' => 't-1', 'body' => 'أهلاً، تفضل'], $c['teacher'])->assertCreated();

    // The supervisor reads the conversation but cannot write in it.
    $seen = collect($this->getJson('/api/v1/conversations', $c['supervisor'])->assertOk()->json('items'))->firstWhere('id', $id);
    expect($seen['myRole'])->toBe('OBSERVER');
    expect(array_column($this->getJson("/api/v1/conversations/{$id}/messages", $c['supervisor'])->assertOk()->json(), 'seq'))->toBe([1, 2]);
    $this->postJson("/api/v1/conversations/{$id}/messages", ['clientMsgId' => 's-1', 'body' => 'تنبيه'], $c['supervisor'])->assertStatus(403)->assertJsonPath('code', 'observer-read-only');

    // People outside it get 404: the classmate and the parent.
    $this->getJson("/api/v1/conversations/{$id}", $classmate)->assertNotFound();
    $this->getJson("/api/v1/conversations/{$id}/messages", $c['parent'])->assertNotFound();

    // Read receipts: the teacher's reply counts as read up to 2; the student reads it too.
    $this->postJson("/api/v1/conversations/{$id}/read", ['lastReadSeq' => 2], $student)->assertNoContent();
    expect(array_column($this->getJson("/api/v1/conversations/{$id}/messages", $c['teacher'])->assertOk()->json(), 'readCount'))->toBe([1, 1]);
    expect(collect($this->getJson('/api/v1/conversations', $student)->assertOk()->json('items'))->firstWhere('id', $id)['unreadCount'])->toBe(0);

    // Search ignores tashkeel and alef/ta-marbuta variants.
    expect(array_column($this->getJson('/api/v1/chat/search?q='.urlencode('مرحبا الكسور'), $c['teacher'])->assertOk()->json(), 'id'))->toBe([$first['id']]);
    expect($this->getJson('/api/v1/chat/search?q='.urlencode('مرحبا'), $classmate)->assertOk()->json())->toBe([]);

    // A report reaches moderation; actioning it hides the message from members.
    $this->postJson("/api/v1/messages/{$first['id']}/report", ['reason' => 'INAPPROPRIATE', 'note' => 'test'], $c['teacher'])->assertCreated();
    $report = collect($this->getJson('/api/v1/chat/moderation/reports?status=OPEN', $c['owner'])->assertOk()->json())->firstWhere('messageId', $first['id']);
    expect($report['reporterName'])->toBe('المعلمة سارة')->and($report['message']['body'])->toBe('مرحباً يا أستاذة، عندي سؤال في الكسور');
    $this->postJson("/api/v1/chat/moderation/reports/{$report['id']}/decision", ['status' => 'ACTIONED'], $c['owner'])->assertOk()->assertJsonPath('status', 'ACTIONED');
    $hidden = $this->getJson("/api/v1/conversations/{$id}/messages", $student)->assertOk()->json('0');
    expect($hidden['deleted'])->toBeTrue()->and($hidden['body'])->toBeNull();
    $this->postJson("/api/v1/chat/moderation/reports/{$report['id']}/decision", ['status' => 'DISMISSED'], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'report-closed');

    // A stale policy version is refused; an invalid one is explained field by field.
    $this->putJson('/api/v1/chat/policy', ['rules' => []], [...$c['owner'], 'If-Match' => '"1"'])->assertStatus(412);
    $this->putJson('/api/v1/chat/policy', ['retentionDays' => 7, 'rules' => [['senderRole' => '', 'recipientRole' => 'teacher', 'allowed' => true, 'fromTime' => '25:00']]], $c['owner'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid-policy');
    expect($this->putJson('/api/v1/chat/policy', ['retentionDays' => 7, 'rules' => [['senderRole' => '', 'recipientRole' => 'teacher', 'allowed' => true, 'fromTime' => '25:00']]], $c['owner'])->json('errors'))
        ->toBe(['retentionDays' => 'too-short', 'rules[0]' => 'role-required', 'rules[0].fromTime' => 'invalid-time']);

    // Every change went to the realtime bus after commit, ids only.
    expect($this->bus->types($id))->toContain('conversation', 'message', 'read')
        ->and(collect($this->bus->events)->pluck('payload.m')->filter()->all())->toContain($first['id']);
});

it('keeps groups, pins, edits, mutes, blocks and offline pushes in line with the rules', function (): void {
    $c = ChatSchool::setup('chatg', 84, $this->otp);
    ChatSchool::savePolicy($c, static fn (array $doc): array => [...$doc, 'quietHours' => null, 'profanityAction' => 'MASK']);
    $student = $c['students'][0];

    // A class group: the roster's accounts as members, its teachers as admins; created again it is the same group.
    $group = $this->postJson('/api/v1/conversations', ['kind' => 'CLASS', 'contextRef' => $c['s']->classes['G1-A']], $c['teacher'])->assertCreated()->json();
    expect(array_column($group['members'], 'userId'))->toContain($c['teacherUser'], ...$c['studentUsers'])
        ->and($group['title']['ar'])->not->toBe('')->and($group['myRole'])->toBe('OWNER');
    expect($this->postJson('/api/v1/conversations', ['kind' => 'CLASS', 'contextRef' => $c['s']->classes['G1-A']], $c['teacher'])->assertCreated()->json('id'))->toBe($group['id']);
    $this->postJson('/api/v1/conversations', ['kind' => 'CLASS', 'contextRef' => $c['s']->classes['G1-A']], $student)->assertStatus(403)->assertJsonPath('code', 'staff-only');
    // A parents' group holds the guardians' accounts.
    $parents = $this->postJson('/api/v1/conversations', ['kind' => 'PARENTS', 'contextRef' => $c['s']->classes['G1-A']], $c['teacher'])->assertCreated()->json();
    expect(array_column($parents['members'], 'userId'))->toContain(ChatSchool::userOf($c['parent']))->not->toContain($c['studentUsers'][0]);

    // Masking keeps the message with the word starred.
    $m = $this->postJson("/api/v1/conversations/{$group['id']}/messages", ['clientMsgId' => 'g-1', 'body' => 'أنت غبي يا صاحبي', 'mentionIds' => [$c['teacherUser'], $c['studentUsers'][1]]], $student)
        ->assertCreated()->json();
    expect($m['body'])->toBe('أنت *** يا صاحبي')->and($m['mentionIds'])->toBe([$c['teacherUser'], $c['studentUsers'][1]]);

    // Only admins pin in groups; only the sender edits; an edit is checked again.
    $this->patchJson("/api/v1/messages/{$m['id']}", ['pinned' => true], $c['students'][1])->assertStatus(403)->assertJsonPath('code', 'not-conversation-admin');
    $this->patchJson("/api/v1/messages/{$m['id']}", ['pinned' => true], $c['teacher'])->assertOk()->assertJsonPath('pinned', true);
    expect($this->getJson("/api/v1/conversations/{$group['id']}", $student)->assertOk()->json('pinnedMessageIds'))->toBe([$m['id']]);
    $this->patchJson("/api/v1/messages/{$m['id']}", ['body' => 'تعديل'], $c['teacher'])->assertStatus(403)->assertJsonPath('code', 'not-sender');
    $edited = $this->patchJson("/api/v1/messages/{$m['id']}", ['body' => 'سؤال عن الواجب'], $student)->assertOk()->json();
    expect($edited['body'])->toBe('سؤال عن الواجب')->and($edited['editedAt'])->not->toBeNull();
    // Admins delete anyone's message; the tombstone stays without a body and unpinned.
    $this->deleteJson("/api/v1/messages/{$m['id']}", [], $c['teacher'])->assertNoContent();
    $this->patchJson("/api/v1/messages/{$m['id']}", ['body' => 'x'], $student)->assertStatus(409)->assertJsonPath('code', 'message-deleted');
    $after = $this->getJson("/api/v1/conversations/{$group['id']}", $student)->assertOk()->json();
    expect($after['pinnedMessageIds'])->toBe([])->and($after['lastMessage']['deleted'])->toBeTrue();

    // Muting: offline members get a push, except the one who muted the conversation.
    $this->patchJson("/api/v1/conversations/{$group['id']}/settings", ['muted' => true], $c['students'][1])->assertNoContent();
    expect(collect($this->getJson('/api/v1/conversations', $c['students'][1])->assertOk()->json('items'))->firstWhere('id', $group['id'])['muted'])->toBeTrue();
    $this->postJson("/api/v1/conversations/{$group['id']}/messages", ['clientMsgId' => 't-1', 'body' => 'اختبار قصير غدًا'], $c['teacher'])->assertCreated();
    while (resolve(OutboxRelay::class)->relayOnce() > 0);
    $inbox = fn (array $auth): array => array_column(array_filter($this->getJson('/api/v1/notifications', $auth)->assertOk()->json('items'), static fn (array $n): bool => $n['eventKey'] === 'chat.message'), 'body');
    expect($inbox($c['students'][0]))->toContain('اختبار قصير غدًا')->and($inbox($c['students'][1]))->not->toContain('اختبار قصير غدًا');
    // A mention reaches a muted member anyway.
    $this->postJson("/api/v1/conversations/{$group['id']}/messages", ['clientMsgId' => 't-2', 'body' => 'مريم انتبهي', 'mentionIds' => [$c['studentUsers'][1]]], $c['teacher'])->assertCreated();
    while (resolve(OutboxRelay::class)->relayOnce() > 0);
    expect($inbox($c['students'][1]))->toContain('مريم انتبهي');

    // Blocks: the student blocks the teacher; no direct chat either way until unblocked.
    $this->postJson('/api/v1/chat/blocks', ['userId' => $c['teacherUser']], $student)->assertNoContent();
    $this->postJson('/api/v1/conversations', ['kind' => 'DIRECT', 'memberIds' => [$c['studentUsers'][0]]], $c['teacher'])->assertStatus(403)->assertJsonPath('code', 'chat-blocked');
    $this->postJson('/api/v1/chat/blocks', ['userId' => $c['studentUsers'][0]], $student)->assertStatus(422)->assertJsonPath('code', 'cannot-block-self');
    $this->deleteJson("/api/v1/chat/blocks/{$c['teacherUser']}", [], $student)->assertNoContent();
    $this->postJson('/api/v1/conversations', ['kind' => 'DIRECT', 'memberIds' => [$c['studentUsers'][0]]], $c['teacher'])->assertCreated();

    // A staff group is for staff; a group needs a name and members.
    $this->postJson('/api/v1/conversations', ['kind' => 'STAFF', 'title' => ['ar' => 'المعلمون'], 'memberIds' => [$c['studentUsers'][0]]], $c['owner'])
        ->assertStatus(422)->assertJsonPath('code', 'staff-only');
    $this->postJson('/api/v1/conversations', ['kind' => 'GROUP', 'title' => ['ar' => ' '], 'memberIds' => [$c['teacherUser']]], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'title-required');
    $staff = $this->postJson('/api/v1/conversations', ['kind' => 'STAFF', 'title' => ['ar' => 'الإدارة'], 'memberIds' => [$c['teacherUser']]], $c['owner'])->assertCreated()->json();
    $this->postJson("/api/v1/conversations/{$staff['id']}/members", ['userIds' => [$c['supervisorUser']]], $c['teacher'])->assertStatus(403)->assertJsonPath('code', 'not-conversation-admin');
    $this->postJson("/api/v1/conversations/{$staff['id']}/members", ['userIds' => [$c['supervisorUser']]], $c['owner'])->assertNoContent();
    expect($this->getJson("/api/v1/conversations/{$staff['id']}", $c['supervisor'])->assertOk()->json('memberCount'))->toBe(3);

    // An announcement channel is read-only for members.
    $channel = $this->postJson('/api/v1/conversations', ['kind' => 'ANNOUNCEMENT', 'title' => ['ar' => 'أخبار الفصل'], 'contextRef' => $c['s']->classes['G1-A']], $c['owner'])->assertCreated()->json();
    expect($channel['readOnly'])->toBeTrue();
    $this->postJson("/api/v1/conversations/{$channel['id']}/messages", ['clientMsgId' => 'x', 'body' => 'شكراً'], $c['parent'])->assertStatus(403)->assertJsonPath('code', 'conversation-read-only');

    // Paging the list with the offset cursor.
    $page = $this->getJson('/api/v1/conversations?limit=1', $c['owner'])->assertOk()->json();
    expect($page['items'])->toHaveCount(1)->and($page['nextCursor'])->toBe('1');
});

it('exports conversations for an investigation, readable only by the person who asked', function (): void {
    $c = ChatSchool::setup('chatx', 85, $this->otp);
    ChatSchool::savePolicy($c, static fn (array $doc): array => [...$doc, 'quietHours' => null]);
    $group = $this->postJson('/api/v1/conversations', ['kind' => 'CLASS', 'contextRef' => $c['s']->classes['G1-A']], $c['teacher'])->assertCreated()->json('id');
    $m = $this->postJson("/api/v1/conversations/{$group}/messages", ['clientMsgId' => 'a', 'body' => 'رسالة للتحقيق'], $c['students'][0])->assertCreated()->json('id');
    $this->deleteJson("/api/v1/messages/{$m}", [], $c['students'][0])->assertNoContent();

    $this->postJson('/api/v1/chat/moderation/exports', ['conversationIds' => [$group], 'reason' => 'قصير'], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'reason-too-short');
    $this->postJson('/api/v1/chat/moderation/exports', ['reason' => 'شكوى ولي أمر رسمية'], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'criteria-required');
    $job = $this->postJson('/api/v1/chat/moderation/exports', ['conversationIds' => [$group], 'reason' => 'شكوى ولي أمر رسمية'], $c['owner'])->assertStatus(202)->json();
    $done = $this->getJson("/api/v1/jobs/{$job['id']}", $c['owner'])->assertOk()->json();
    expect($done['status'])->toBe('SUCCEEDED')->and($done['result']['conversations'])->toBe(1);
    $file = (string) $done['result']['jsonFileId'];
    $this->getJson("/api/v1/files/{$file}", $c['owner'])->assertOk();
    $this->getJson("/api/v1/files/{$file}", $c['teacher'])->assertNotFound();

    // Retention: messages older than the policy's days go, unless a report on them is open.
    $old = $this->postJson("/api/v1/conversations/{$group}/messages", ['clientMsgId' => 'b', 'body' => 'قديمة'], $c['teacher'])->assertCreated()->json('id');
    $reported = $this->postJson("/api/v1/conversations/{$group}/messages", ['clientMsgId' => 'c', 'body' => 'قديمة ومبلغ عنها'], $c['teacher'])->assertCreated()->json('id');
    $this->postJson("/api/v1/messages/{$reported}/report", ['reason' => 'SPAM'], $c['students'][0])->assertCreated();
    GradingClass::asSystem($c['tenantId'], static fn (): int => DB::table('communication_message')->whereIn('id', [$old, $reported])->update(['sent_at' => now('UTC')->subDays(400)]));
    expect(resolve(ChatSweeps::class)->retention())->toBe(1);
    expect(array_column($this->getJson("/api/v1/conversations/{$group}/messages", $c['teacher'])->assertOk()->json(), 'id'))->toContain($reported)->not->toContain($old);
});
