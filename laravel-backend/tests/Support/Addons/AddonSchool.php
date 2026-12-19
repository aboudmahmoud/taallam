<?php

declare(strict_types=1);

namespace Tests\Support\Addons;

use App\Modules\Tenancy\TenancyService;
use Carbon\CarbonImmutable;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;

/** Kotlin `AddonTest.addonSchool`: a school with two pupils in G1, one with a guardian signed in, and the add-ons switched on. */
final readonly class AddonSchool
{
    /**
     * @param  array<string, string>  $owner
     * @param  array<string, string>  $parent
     */
    public function __construct(
        public School $s,
        public string $code,
        public string $tenantId,
        public array $owner,
        public string $pupil,
        public string $other,
        public array $parent,
        public CarbonImmutable $today,
        public CapturingOtpSender $otp,
    ) {}

    public static function make(string $code, int $base, CapturingOtpSender $otp, string ...$features): self
    {
        $tenant = Provisioning::provision($code, "+20100000{$base}");
        $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, "+20100000{$base}", $otp)];
        $today = CarbonImmutable::now('Africa/Cairo')->startOfDay();
        $s = School::setup($owner, $today->subDays(60)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
        self::flags($tenant->id, array_fill_keys($features, true));
        $pupil = People::createStudent($s, 'ليلى أحمد');
        People::enroll($s, $pupil, 'G1-A', $today->subDays(30)->toDateString());
        $other = People::createStudent($s, 'آدم سمير');
        People::enroll($s, $other, 'G1-B', $today->subDays(30)->toDateString());
        test()->postJson("/api/v1/students/{$pupil}/guardians", [
            'guardian' => ['fullName' => ['ar' => 'والدة ليلى'], 'phone' => "+2010{$base}0001"], 'relation' => 'MOTHER', 'isPrimary' => true,
        ], $owner)->assertCreated();
        $parent = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, "+2010{$base}0001", $otp)];

        return new self($s, $code, $tenant->id, $owner, $pupil, $other, $parent, $today, $otp);
    }

    /** @param  array<string, bool>  $flags */
    public static function flags(string $tenantId, array $flags): void
    {
        Accounts::in($tenantId, static fn () => resolve(TenancyService::class)->setFlags($flags));
    }

    /**
     * A staff member with a role, signed in: [staff id, auth header].
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public function staffWith(string $phone, string $name, string $role, string $scope = 'BRANCH'): array
    {
        $t = test();
        $id = AttendanceClass::staff($this->s, $name, $phone, true);
        $user = $t->getJson("/api/v1/staff/{$id}", $this->owner)->assertOk()->json('userId');
        $roleId = collect($t->getJson('/api/v1/roles', $this->owner)->assertOk()->json())->firstWhere('key', $role)['id'] ?? $role;
        $t->postJson("/api/v1/users/{$user}/role-assignments", ['roleId' => $roleId, 'scopeType' => $scope, 'scopeId' => $scope === 'BRANCH' ? $this->s->branchId : $id], $this->owner)
            ->assertCreated();

        return [$id, $this->signIn($phone)];
    }

    /** @return array<string, string> */
    public function signIn(string $phone): array
    {
        return ['Authorization' => 'Bearer '.Provisioning::otpToken($this->tenantId, $this->code, $phone, $this->otp)];
    }

    /** @return list<array<string, mixed>> */
    public static function inbox(array $auth): array
    {
        return test()->getJson('/api/v1/notifications', $auth)->assertOk()->json('items');
    }

    /** @return array{ar: string, en: string} */
    public static function name(string $ar, ?string $en = null): array
    {
        return ['ar' => $ar, 'en' => $en ?? $ar];
    }
}
