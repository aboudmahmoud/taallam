<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;

/**
 * A school whose G1 fee structure (tuition 30,000.00 + books 1,500.00 EGP, 40/30/30) is ready to assign (Kotlin
 * `FinanceTest.feeSchool`, `FeeSetup`).
 */
final readonly class FeeSchool
{
    /** @param list<CarbonImmutable> $dueDates */
    public function __construct(
        public School $s,
        public string $tenantId,
        public string $code,
        public string $tuitionItem,
        public string $booksItem,
        public string $structureId,
        public string $planId,
        public array $dueDates,
    ) {}

    public static function setup(string $code, string $ownerPhone, CapturingOtpSender $otp): self
    {
        $t = test();
        $today = AttendanceClass::today();
        $tenant = Provisioning::provision($code, $ownerPhone);
        $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $ownerPhone, $otp)];
        $s = School::setup($auth, $today->subDays(60)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
        $tuition = (string) $t->postJson('/api/v1/fee-items', ['code' => 'TUI', 'name' => ['ar' => 'مصروفات دراسية', 'en' => 'Tuition'], 'kind' => 'TUITION'], $auth)
            ->assertCreated()->json('id');
        $books = (string) $t->postJson('/api/v1/fee-items', ['code' => 'BOOKS', 'name' => ['ar' => 'كتب', 'en' => 'Books'], 'kind' => 'BOOKS'], $auth)->assertCreated()->json('id');
        $dues = [$today->subDays(10), $today->addDays(3), $today->addDays(60)];
        $structure = $t->postJson('/api/v1/fee-structures', [
            'academicYearId' => $s->yearId, 'gradeNodeId' => $s->grades['G1'], 'name' => ['ar' => 'مصروفات الصف الأول'], 'currency' => 'EGP',
            'lines' => [['feeItemId' => $tuition, 'amount' => self::money(3_000_000)], ['feeItemId' => $books, 'amount' => self::money(150_000)]],
            'installmentPlans' => [[
                'name' => ['ar' => 'ثلاثة أقساط'], 'isDefault' => true,
                'installments' => array_map(static fn (CarbonImmutable $d, int $pct): array => ['dueOn' => $d->toDateString(), 'sharePct' => $pct], $dues, [40, 30, 30]),
            ]],
        ], $auth)->assertCreated();

        return new self($s, $tenant->id, $code, $tuition, $books, (string) $structure->json('id'), (string) $structure->json('installmentPlans.0.id'), $dues);
    }

    /** @return array{amountMinor: int, currency: string} */
    public static function money(int $minor): array
    {
        return ['amountMinor' => $minor, 'currency' => 'EGP'];
    }

    /**
     * Assigns the structure through the background job and returns its result.
     *
     * @param  list<string>  $studentIds
     * @param  list<string>  $classIds
     * @return array<string, mixed>
     */
    public function assign(array $studentIds = [], array $classIds = []): array
    {
        $t = test();
        $job = $t->postJson("/api/v1/fee-structures/{$this->structureId}/assign", ['installmentPlanId' => $this->planId, 'studentIds' => $studentIds, 'classIds' => $classIds],
            [...$this->s->auth, 'Idempotency-Key' => (string) Str::uuid()])->assertStatus(202);
        $done = $t->getJson('/api/v1/jobs/'.$job->json('id'), $this->s->auth)->assertOk();
        expect($done->json('status'))->toBe('SUCCEEDED');

        return (array) $done->json('result');
    }

    /**
     * Invoices of a student, by due date.
     *
     * @param  array<string, string>  $auth
     * @return list<array<string, mixed>>
     */
    public static function invoicesOf(array $auth, string $studentId): array
    {
        return collect(test()->getJson("/api/v1/invoices?studentId={$studentId}", $auth)->assertOk()->json('items'))->sortBy('dueOn')->values()->all();
    }

    public function guardian(string $studentId, string $phone, string $name = 'ولي الأمر'): void
    {
        test()->postJson("/api/v1/students/{$studentId}/guardians", ['guardian' => ['fullName' => ['ar' => $name], 'phone' => $phone], 'relation' => 'FATHER', 'isPrimary' => true],
            $this->s->auth)->assertCreated();
    }

    /** A staff member with the branch-manager role over the school's branch, signed in. @return array<string, string> */
    public function manager(string $phone, CapturingOtpSender $otp): array
    {
        $t = test();
        $staff = AttendanceClass::staff($this->s, 'مدير الفرع', $phone);
        $userId = $t->getJson("/api/v1/staff/{$staff}", $this->s->auth)->assertOk()->json('userId');
        $role = collect($t->getJson('/api/v1/roles', $this->s->auth)->assertOk()->json())->firstWhere('key', 'branch-manager');
        $t->postJson("/api/v1/users/{$userId}/role-assignments", ['roleId' => $role['id'], 'scopeType' => 'BRANCH', 'scopeId' => $this->s->branchId], $this->s->auth)->assertCreated();

        return ['Authorization' => 'Bearer '.Provisioning::otpToken($this->tenantId, $this->code, $phone, $otp)];
    }
}
