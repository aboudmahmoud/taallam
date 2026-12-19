<?php

declare(strict_types=1);

use App\Modules\Support\Privacy\PrivacyService;
use App\Modules\Support\Tickets\SupportSweeps;
use App\Platform\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Communication\ChatSchool;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| M10 (Kotlin SupportIT and the privacy part of AnnouncementsPrivacyIT): a parent's complaint worked by the office and a
| teacher under an SLA, with internal notes hidden from the parent, a rating and the overdue reminder; a student's
| question on a lesson answered by the teacher (classmates read the thread without names); an improvement plan the
| parent sees only once it is marked visible; data-subject requests answered by the office.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @param array<string, string> $auth */
function notified(array $auth, string $event): bool
{
    while (resolve(OutboxRelay::class)->relayOnce() > 0);

    return in_array($event, array_column(test()->getJson('/api/v1/notifications?limit=100', $auth)->assertOk()->json('items'), 'eventKey'), true);
}

/**
 * @param  array<string, mixed>  $node
 * @return array<string, string>
 */
function ifMatch(array $node): array
{
    return ['If-Match' => '"'.$node['version'].'"'];
}

it('works tickets under an SLA, answers lesson questions and keeps improvement plans', function (): void {
    $c = ChatSchool::setup('supp', 83, $this->otp);

    // ── a complaint from the parent ──
    $t = $this->postJson('/api/v1/tickets', ['kind' => 'COMPLAINT', 'category' => 'TRANSPORT', 'subject' => 'تأخر الباص', 'body' => 'الباص يتأخر كل يوم نصف ساعة'], $c['parent'])
        ->assertCreated()->json();
    $id = $t['id'];
    expect($t['number'])->toMatch('/^T-\d{4}-000001$/')->and($t['studentName'])->toBe('أحمد محمود')
        ->and(CarbonImmutable::parse($t['createdAt'])->diffInHours(CarbonImmutable::parse($t['slaDueAt'])))->toEqual(72.0);
    $this->getJson("/api/v1/tickets/{$id}", $c['students'][1])->assertNotFound();
    expect(array_column($this->getJson('/api/v1/tickets', $c['owner'])->assertOk()->json('items'), 'id'))->toContain($id);

    // The parent cannot set the priority; the office assigns it to the teacher as urgent.
    $this->patchJson("/api/v1/tickets/{$id}", ['priority' => 'URGENT'], $c['parent'])->assertForbidden();
    $urgent = $this->patchJson("/api/v1/tickets/{$id}", ['priority' => 'URGENT', 'assigneeId' => $c['teacherUser']], [...$c['owner'], ...ifMatch($t)])->assertOk()->json();
    expect(CarbonImmutable::parse($t['createdAt'])->diffInHours(CarbonImmutable::parse($urgent['slaDueAt'])))->toEqual(4.0)
        ->and($urgent['assigneeName'])->toBe('المعلمة سارة');
    $this->patchJson("/api/v1/tickets/{$id}", ['status' => 'WAITING'], [...$c['owner'], ...ifMatch($t)])->assertStatus(412);
    expect(notified($c['teacher'], 'support.ticket-assigned'))->toBeTrue();

    // The teacher answers (first response) and adds an internal note the parent never sees.
    $this->postJson("/api/v1/tickets/{$id}/comments", ['body' => 'سنتابع مع مسؤول النقل اليوم'], $c['teacher'])->assertCreated();
    $this->postJson("/api/v1/tickets/{$id}/comments", ['body' => 'السائق تغيّر الأسبوع الماضي', 'internal' => true], $c['teacher'])->assertCreated();
    $this->postJson("/api/v1/tickets/{$id}/comments", ['body' => 'x', 'internal' => true], $c['parent'])->assertForbidden();
    $parentView = $this->getJson("/api/v1/tickets/{$id}", $c['parent'])->assertOk()->json();
    expect(array_column($parentView['comments'], 'body'))->toBe(['سنتابع مع مسؤول النقل اليوم'])
        ->and($parentView['status'])->toBe('IN_PROGRESS')->and($parentView['firstResponseAt'])->not->toBeNull()
        ->and($this->getJson("/api/v1/tickets/{$id}", $c['teacher'])->assertOk()->json('comments'))->toHaveCount(2)
        ->and(notified($c['parent'], 'support.ticket-updated'))->toBeTrue();

    // Resolved by the teacher; the parent rates and closes it.
    $this->patchJson("/api/v1/tickets/{$id}", ['satisfaction' => 5], $c['parent'])->assertStatus(422);
    $this->patchJson("/api/v1/tickets/{$id}", ['status' => 'RESOLVED'], $c['teacher'])->assertOk();
    $closed = $this->patchJson("/api/v1/tickets/{$id}", ['status' => 'CLOSED', 'satisfaction' => 5], $c['parent'])->assertOk()->json();
    expect($closed['satisfaction'])->toBe(5)->and($closed['resolvedAt'])->not->toBeNull();

    // An overdue ticket is announced once to its assignee.
    $late = (string) $this->postJson('/api/v1/tickets', ['kind' => 'REQUEST', 'subject' => 'شهادة قيد', 'body' => 'أحتاج شهادة قيد للنادي'], $c['parent'])->assertCreated()->json('id');
    $this->patchJson("/api/v1/tickets/{$late}", ['assigneeId' => $c['teacherUser']], $c['owner'])->assertOk();
    GradingClass::asSystem($c['tenantId'], static fn (): int => DB::table('support_ticket')->where('id', $late)->update(['sla_due_at' => now('UTC')->subHour()]));
    $sweeps = resolve(SupportSweeps::class);
    expect(GradingClass::asSystem($c['tenantId'], $sweeps->overdueTickets(...)))->toBe(1)
        ->and(GradingClass::asSystem($c['tenantId'], $sweeps->overdueTickets(...)))->toBe(0)
        ->and(notified($c['teacher'], 'support.ticket-overdue'))->toBeTrue()
        ->and($this->getJson("/api/v1/tickets/{$late}", $c['owner'])->assertOk()->json('overdue'))->toBeTrue();

    // ── a question on a lesson ──
    $syllabus = $this->postJson('/api/v1/syllabi', [
        'subjectId' => $c['s']->subjects['MATH'], 'gradeNodeId' => $c['s']->grades['G1'], 'academicYearId' => $c['s']->yearId,
        'units' => [['code' => 'U1', 'title' => ['ar' => 'الكسور'], 'lessons' => [['code' => 'U1-L1', 'title' => ['ar' => 'جمع الكسور'], 'plannedPeriods' => 2]]]],
    ], $c['owner'])->assertCreated()->json();
    $lesson = $syllabus['units'][0]['lessons'][0]['id'];
    $q = $this->postJson("/api/v1/lessons/{$lesson}/questions", ['body' => 'كيف نجمع كسرين مختلفي المقام؟'], $c['students'][0])->assertCreated()->json();
    expect($q['mine'])->toBeTrue();
    $this->postJson("/api/v1/lessons/{$lesson}/questions", ['body' => 'سؤال'], $c['teacher'])->assertForbidden();
    expect(notified($c['teacher'], 'support.lesson-question'))->toBeTrue();
    // The classmate reads the thread without the asker's name.
    $seen = $this->getJson("/api/v1/lessons/{$lesson}/questions", $c['students'][1])->assertOk()->json();
    expect($seen)->toHaveCount(1)->and($seen[0]['askedByName'])->toBeNull()->and($seen[0]['mine'])->toBeFalse()->and($seen[0]['lessonTitle']['ar'])->toBe('جمع الكسور');
    $this->postJson("/api/v1/lesson-questions/{$q['id']}/answers", ['body' => 'نوحّد المقامات'], $c['parent'])->assertForbidden();
    $answered = $this->postJson("/api/v1/lesson-questions/{$q['id']}/answers", ['body' => 'نوحّد المقامات أولًا ثم نجمع البسطين'], $c['teacher'])->assertCreated()->json();
    expect($answered['status'])->toBe('ANSWERED')->and($answered['answers'][0]['authorName'])->toBe('المعلمة سارة')
        ->and(notified($c['students'][0], 'support.lesson-answered'))->toBeTrue()
        ->and($this->getJson("/api/v1/lessons/{$lesson}/questions", $c['parent'])->assertOk()->json('0.answers'))->toHaveCount(1)
        ->and($this->getJson("/api/v1/lessons/{$lesson}/questions", $c['parent'])->json('0.askedByName'))->toBe('أحمد محمود');

    // ── an improvement plan ──
    $student = $c['studentIds'][0];
    $today = CarbonImmutable::now('Africa/Cairo');
    $plan = $this->postJson('/api/v1/improvement-plans', [
        'studentId' => $student, 'startsOn' => $today->toDateString(), 'reviewsOn' => $today->addDays(30)->toDateString(), 'parentVisible' => false,
        'goals' => [['description' => ['ar' => 'إتقان جمع الكسور'], 'measure' => '٨ من ١٠ في الاختبار القصير', 'followUps' => [['dueOn' => $today->addDays(14)->toDateString()]]]],
    ], $c['teacher'])->assertCreated()->json();
    expect($plan['goals'][0]['id'])->not->toBeNull()->and($plan['ownerName'])->toBe('المعلمة سارة')->and($plan['studentName'])->toBe('أحمد محمود')
        ->and($this->getJson("/api/v1/improvement-plans?studentId={$student}", $c['parent'])->assertOk()->json())->toBe([]);
    $this->postJson('/api/v1/improvement-plans', ['studentId' => $student, 'startsOn' => $today->toDateString(), 'reviewsOn' => $today->toDateString(), 'goals' => []], $c['parent'])
        ->assertForbidden();
    $this->postJson('/api/v1/improvement-plans', ['studentId' => $student, 'startsOn' => $today->toDateString(), 'reviewsOn' => $today->toDateString(), 'goals' => []], $c['teacher'])
        ->assertStatus(422)->assertJsonPath('code', 'goals-required');
    $visible = $this->putJson("/api/v1/improvement-plans/{$plan['id']}", [...$plan, 'parentVisible' => true, 'reviewsOn' => $today->toDateString()], [...$c['teacher'], ...ifMatch($plan)])
        ->assertOk()->json();
    expect($visible['version'])->toBe($plan['version'] + 1)
        ->and($this->getJson("/api/v1/improvement-plans?studentId={$student}", $c['parent'])->assertOk()->json())->toHaveCount(1)
        ->and(notified($c['parent'], 'support.plan-updated'))->toBeTrue()
        ->and(GradingClass::asSystem($c['tenantId'], $sweeps->reviewsDue(...)))->toBe(1)
        ->and(GradingClass::asSystem($c['tenantId'], $sweeps->reviewsDue(...)))->toBe(0)
        ->and(notified($c['teacher'], 'support.plan-review-due'))->toBeTrue();
    $this->putJson("/api/v1/improvement-plans/{$plan['id']}", [...$plan, 'parentVisible' => true], [...$c['teacher'], ...ifMatch($plan)])->assertStatus(412);

    // ── homework reaches the student and the parent ──
    $assignment = $this->getJson('/api/v1/teaching-assignments', $c['owner'])->assertOk()->json('0.id');
    $this->postJson('/api/v1/homework', [
        'teachingAssignmentId' => $assignment, 'title' => ['ar' => 'تمارين الكسور'], 'dueAt' => CarbonImmutable::now('UTC')->addDays(2)->toIso8601ZuluString(), 'maxMarks' => 10,
    ], $c['teacher'])->assertCreated();
    expect(notified($c['parent'], 'content.homework-assigned'))->toBeTrue()->and(notified($c['students'][0], 'content.homework-assigned'))->toBeTrue();
});

it('lets people ask about their data and the office answer', function (): void {
    $c = ChatSchool::setup('priv', 86, $this->otp);
    $ask = fn (array $auth, string $subject, string $kind = 'ACCESS', ?string $details = null) => $this->postJson('/api/v1/privacy/requests', ['kind' => $kind, 'subjectUserId' => $subject, 'details' => $details], $auth);

    // A parent asks for their child; not for someone else's, and not twice.
    $r = $ask($c['parent'], $c['studentUsers'][0])->assertCreated()->json();
    expect($r['status'])->toBe('RECEIVED')->and(CarbonImmutable::parse($r['dueAt'])->gt(CarbonImmutable::now()->addDays(5)))->toBeTrue();
    $ask($c['parent'], $c['studentUsers'][1])->assertNotFound();
    $ask($c['parent'], $c['studentUsers'][0])->assertStatus(409);
    $ask($c['parent'], $c['studentUsers'][0], 'CORRECTION')->assertStatus(422)->assertJsonPath('code', 'details-required');
    $ask($c['students'][1], $c['studentUsers'][1], 'DELETION')->assertCreated();

    // Each sees their own, the office all.
    expect($this->getJson('/api/v1/privacy/requests', $c['parent'])->assertOk()->json())->toHaveCount(1)
        ->and($this->getJson('/api/v1/privacy/requests', $c['teacher'])->assertOk()->json())->toBe([])
        ->and($this->getJson('/api/v1/privacy/requests', $c['owner'])->assertOk()->json())->toHaveCount(2);

    $path = "/api/v1/privacy/requests/{$r['id']}";
    foreach ([$c['parent'], $c['teacher'], $c['supervisor']] as $auth) {
        $this->patchJson($path, ['status' => 'COMPLETED', 'response' => 'تم'], $auth)->assertForbidden();
    }
    $this->patchJson($path, ['status' => 'COMPLETED'], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'response-required');
    $this->patchJson($path, ['status' => 'IN_PROGRESS'], [...$c['owner'], 'If-Match' => '"0"'])->assertOk();
    $this->patchJson($path, ['status' => 'VERIFYING'], [...$c['owner'], 'If-Match' => '"0"'])->assertStatus(409);
    $this->patchJson($path, ['status' => 'COMPLETED', 'response' => 'النسخة جاهزة في شؤون الطلاب'], $c['owner'])->assertOk();
    $this->patchJson($path, ['status' => 'REJECTED', 'response' => 'لا'], $c['owner'])->assertStatus(409);
    expect($this->getJson('/api/v1/privacy/requests', $c['parent'])->assertOk()->json('0.response'))->toBe('النسخة جاهزة في شؤون الطلاب')
        ->and(notified($c['parent'], 'privacy.request-answered'))->toBeTrue()
        ->and(notified($c['owner'], 'privacy.request-created'))->toBeTrue();
    $ask($c['parent'], $c['studentUsers'][0])->assertCreated(); // a new one after the answer

    // An answer is due within six working days: Thursday → Sunday week.
    expect(PrivacyService::dueBy(CarbonImmutable::parse('2026-12-10'))->toDateString())->toBe('2026-12-20');
});
