<?php

declare(strict_types=1);

/* Port of LeavePayrollIT (AT-12.x): nobody approves their own leave, the yearly balance holds, payroll deducts unpaid leave only. */

use Carbon\CarbonImmutable;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('takes approved leave to payroll', function (): void {
    $a = AddonSchool::make('ad-hr', 1204, CapturingOtpSender::install(), 'hr');
    [$teacher, $teacherToken] = $a->staffWith('+201012040009', 'أ. منى', 'teacher', 'ASSIGNMENTS');
    [, $manager] = $a->staffWith('+201012040008', 'مدير الفرع', 'branch-manager');
    $this->postJson("/api/v1/staff/{$teacher}/contracts", [
        'kind' => 'FULL_TIME', 'startsOn' => $a->today->subMonthsNoOverflow(3)->toDateString(), 'payBasis' => 'MONTHLY', 'monthlySalary' => FeeSchool::money(900_000),
    ], $a->owner)->assertCreated();
    $ask = fn (string $kind, CarbonImmutable $from, CarbonImmutable $to, ?array $token = null) => $this->postJson('/api/v1/addons/hr/leave-requests', [
        'kind' => $kind, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
    ], $token ?? $teacherToken);
    $review = fn (string $id, string $decision, array $token) => $this->postJson("/api/v1/addons/hr/leave-requests/{$id}/review", ['decision' => $decision, 'comment' => 'تم'], $token);

    $month = $a->today->startOfMonth();
    $unpaid = $ask('UNPAID', $month, $month->addDays(2))->assertCreated()->json('id');
    $ask('SICK', $month->addDays(2), $month->addDays(4))->assertStatus(409)->assertJsonPath('code', 'leave-overlaps');
    $review($unpaid, 'APPROVE', $teacherToken)->assertForbidden();
    $review($unpaid, 'APPROVE', $manager)->assertOk()->assertJsonPath('status', 'APPROVED');
    $review($unpaid, 'REJECT', $manager)->assertStatus(409)->assertJsonPath('code', 'already-decided');
    $inbox = AddonSchool::inbox($teacherToken);
    expect($inbox)->toHaveCount(1)->and((string) json_encode($inbox, JSON_UNESCAPED_UNICODE))->toContain('تمت الموافقة');

    // Sunday to Saturday next month: five working days of the yearly 21, then more than what is left.
    $sunday = $month->addMonthNoOverflow()->startOfMonth();
    while ($sunday->dayOfWeekIso !== 7) {
        $sunday = $sunday->addDay();
    }
    $annual = $ask('ANNUAL', $sunday, $sunday->addDays(6))->assertCreated();
    expect($annual->json('workingDays'))->toBe(5);
    expect($ask('ANNUAL', $sunday->addDays(7), $sunday->addDays(40))->assertStatus(422)->json('code'))->toBeIn(['leave-balance', 'no-working-days']);
    expect($this->getJson("/api/v1/addons/hr/leave-balance?year={$sunday->year}", $teacherToken)->assertOk()->json('pending'))->toBe(5);
    $this->postJson("/api/v1/addons/hr/leave-requests/{$annual->json('id')}/cancel", [], $teacherToken)->assertOk()->assertJsonPath('status', 'CANCELLED');
    expect($this->getJson("/api/v1/addons/hr/leave-balance?year={$sunday->year}", $teacherToken)->assertOk()->json('pending'))->toBe(0);

    // The manager's own request waits for someone else, and the teacher sees only their own.
    $own = $ask('SICK', $sunday, $sunday, $manager)->assertCreated()->json('id');
    $review($own, 'APPROVE', $manager)->assertStatus(422)->assertJsonPath('code', 'self-approval');
    $mine = $this->getJson('/api/v1/addons/hr/leave-requests', $teacherToken)->assertOk()->json();
    expect($mine)->not->toBeEmpty()->and(array_unique(array_column($mine, 'mine')))->toBe([true]);
    expect(array_column($this->getJson('/api/v1/addons/hr/leave-requests?status=PENDING', $manager)->assertOk()->json(), 'id'))->toBe([$own]);

    $run = $this->postJson('/api/v1/payroll-runs', ['period' => $month->format('Y-m'), 'branchId' => $a->s->branchId], $a->owner)->assertCreated();
    $line = collect($run->json('lines'))->firstWhere('staffId', $teacher);
    expect($line['deductions']['amountMinor'])->toBe(90_000) // 3 of 30 days
        ->and($line['net']['amountMinor'])->toBe(810_000);
});
