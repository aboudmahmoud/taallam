<?php

declare(strict_types=1);

namespace Tests\Support\Academic;

use App\Modules\Tenancy\Api\InstitutionType;
use Carbon\CarbonImmutable;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;

/** A G1-A class of three students with guardians and a MATH teacher, for the attendance tests (Kotlin `AbsenceNotificationIT.school`). */
final class AttendanceClass
{
    /** The school's date today (Africa/Cairo, the default tenant zone), at midnight UTC like every LocalDate here. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now('Africa/Cairo')->toDateString(), 'UTC');
    }

    /**
     * Parent phones are +2010<base>000 1..3; the teacher's +2010<base>0009.
     *
     * @return array{s: School, tenantId: string, teacher: string, teacherAuth: array<string, string>, students: list<string>, parents: list<string>}
     */
    public static function setup(string $code, int $base, CapturingOtpSender $otp, InstitutionType $type = InstitutionType::School): array
    {
        $t = test();
        $tenant = Provisioning::provision($code, "+20100000{$base}", $type);
        $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, "+20100000{$base}", $otp)];
        $today = self::today();
        $s = School::setup($auth, $today->subDays(30)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
        $students = [];
        $parents = [];
        foreach (['يوسف', 'مريم', 'عمر'] as $i => $name) {
            $id = People::createStudent($s, $name);
            People::enroll($s, $id, 'G1-A', $today->subDays(30)->toDateString());
            $phone = "+2010{$base}000".($i + 1);
            $t->postJson("/api/v1/students/{$id}/guardians", ['guardian' => ['fullName' => ['ar' => "ولي أمر {$name}"], 'phone' => $phone], 'relation' => 'FATHER', 'isPrimary' => true], $auth)
                ->assertCreated();
            $students[] = $id;
            $parents[] = $phone;
        }
        $teacher = self::staff($s, 'المعلمة سلمى', "+2010{$base}0009", true);
        $t->postJson('/api/v1/teaching-assignments', [
            'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes['G1-A'],
            'validFrom' => $today->subDays(30)->toDateString(),
        ], $auth)->assertCreated();

        return [
            's' => $s, 'tenantId' => $tenant->id, 'teacher' => $teacher, 'teacherAuth' => self::teacherAuth($s, $tenant->id, $code, $teacher, "+2010{$base}0009", $otp),
            'students' => $students, 'parents' => $parents,
        ];
    }

    public static function staff(School $s, string $name, string $phone, bool $math = false): string
    {
        return (string) test()->postJson('/api/v1/staff', [
            'branchId' => $s->branchId, 'fullName' => ['ar' => $name], 'phone' => $phone, 'jobTitle' => 'معلم',
            'teachables' => $math ? [['subjectId' => $s->subjects['MATH']]] : [],
        ], $s->auth)->assertCreated()->json('id');
    }

    /** @return array<string, string> */
    public static function teacherAuth(School $s, string $tenantId, string $code, string $staffId, string $phone, CapturingOtpSender $otp): array
    {
        $t = test();
        $userId = $t->getJson("/api/v1/staff/{$staffId}", $s->auth)->assertOk()->json('userId');
        $role = collect($t->getJson('/api/v1/roles', $s->auth)->assertOk()->json())->firstWhere('key', 'teacher');
        $t->postJson("/api/v1/users/{$userId}/role-assignments", ['roleId' => $role['id'], 'scopeType' => 'ASSIGNMENTS', 'scopeId' => $staffId], $s->auth)->assertCreated();

        return ['Authorization' => 'Bearer '.Provisioning::otpToken($tenantId, $code, $phone, $otp)];
    }

    /**
     * @param  array{s: School, students: list<string>}  $c
     * @param  list<string>  $statuses
     * @return array<string, mixed>
     */
    public static function session(array $c, array $statuses, ?CarbonImmutable $day = null): array
    {
        return [
            'classSectionId' => $c['s']->classes['G1-A'], 'onDate' => ($day ?? self::today())->toDateString(), 'mode' => 'DAILY',
            'records' => array_map(static fn (string $id, string $st): array => ['studentId' => $id, 'status' => $st], $c['students'], $statuses),
        ];
    }
}
