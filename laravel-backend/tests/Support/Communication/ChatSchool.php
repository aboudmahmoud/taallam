<?php

declare(strict_types=1);

namespace Tests\Support\Communication;

use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;

/**
 * A school with a teacher, a supervisor, two students of the same class (with user accounts) and a parent (Kotlin
 * `ChatTest.chatSchool`).
 *
 * @phpstan-type Chat array{code: string, tenantId: string, s: School, owner: array<string, string>, teacherUser: string, teacher: array<string, string>, supervisorUser: string, supervisor: array<string, string>, studentIds: list<string>, studentUsers: list<string>, students: list<array<string, string>>, parent: array<string, string>, parentPhone: string}
 */
final class ChatSchool
{
    /** @return Chat */
    public static function setup(string $code, int $base, CapturingOtpSender $otp): array
    {
        $t = test();
        $tenant = Provisioning::provision($code, "+20100000{$base}");
        $owner = self::auth($tenant->id, $code, "+20100000{$base}", $otp);
        $today = AttendanceClass::today();
        $s = School::setup($owner, $today->subDays(30)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
        $teacher = AttendanceClass::staff($s, 'المعلمة سارة', "+2010{$base}0009", true);
        $t->postJson('/api/v1/teaching-assignments', [
            'academicYearId' => $s->yearId, 'teacherId' => $teacher, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes['G1-A'],
            'validFrom' => $today->subDays(30)->toDateString(),
        ], $owner)->assertCreated();
        $teacherUser = (string) $t->getJson("/api/v1/staff/{$teacher}", $owner)->assertOk()->json('userId');
        self::grant($owner, $teacherUser, 'teacher', 'ASSIGNMENTS', $teacher);
        $supervisor = AttendanceClass::staff($s, 'المشرف عادل', "+2010{$base}0008");
        $supervisorUser = (string) $t->getJson("/api/v1/staff/{$supervisor}", $owner)->assertOk()->json('userId');
        self::grant($owner, $supervisorUser, 'supervisor', 'BRANCH', $s->branchId);

        $studentRole = self::role($owner, 'student');
        $ids = [];
        $users = [];
        $tokens = [];
        foreach (['أحمد محمود', 'مريم حسن'] as $i => $n) {
            $id = People::createStudent($s, $n);
            People::enroll($s, $id, 'G1-A', $today->subDays(20)->toDateString());
            $ids[] = $id;
            $phone = "+2010{$base}00".($i + 1).'1';
            $users[] = (string) $t->postJson('/api/v1/users', [
                'displayName' => $n, 'phone' => $phone, 'personType' => 'STUDENT', 'personId' => $id, 'roles' => [['roleId' => $studentRole, 'scopeType' => 'SELF', 'scopeId' => $id]],
            ], $owner)->assertCreated()->json('id');
            $tokens[] = self::auth($tenant->id, $code, $phone, $otp);
            if ($i === 0) {
                $t->postJson("/api/v1/students/{$id}/guardians", [
                    'guardian' => ['fullName' => ['ar' => 'والدة أحمد'], 'phone' => "+2010{$base}0077"], 'relation' => 'MOTHER', 'isPrimary' => true,
                ], $owner)->assertCreated();
            }
        }

        return [
            'code' => $code, 'tenantId' => $tenant->id, 's' => $s, 'owner' => $owner, 'teacherUser' => $teacherUser,
            'teacher' => self::auth($tenant->id, $code, "+2010{$base}0009", $otp), 'supervisorUser' => $supervisorUser,
            'supervisor' => self::auth($tenant->id, $code, "+2010{$base}0008", $otp), 'studentIds' => $ids, 'studentUsers' => $users, 'students' => $tokens,
            'parent' => self::auth($tenant->id, $code, "+2010{$base}0077", $otp), 'parentPhone' => "+2010{$base}0077",
        ];
    }

    /**
     * Replaces the school's chat policy (owner), starting from the current document.
     *
     * @param  array{owner: array<string, string>}  $c
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    public static function savePolicy(array $c, callable $change): void
    {
        $t = test();
        $current = $t->getJson('/api/v1/chat/policy', $c['owner'])->assertOk()->json();
        $t->putJson('/api/v1/chat/policy', $change($current), [...$c['owner'], 'If-Match' => '"'.$current['version'].'"'])->assertOk();
    }

    /** @param array<string, string> $auth */
    public static function grant(array $auth, string $userId, string $roleKey, string $scopeType, ?string $scopeId): void
    {
        test()->postJson("/api/v1/users/{$userId}/role-assignments", ['roleId' => self::role($auth, $roleKey), 'scopeType' => $scopeType, 'scopeId' => $scopeId], $auth)->assertCreated();
    }

    /** @param array<string, string> $auth */
    public static function userOf(array $auth): string
    {
        return (string) test()->getJson('/api/v1/auth/me', $auth)->assertOk()->json('user.id');
    }

    /** @param array<string, string> $auth */
    private static function role(array $auth, string $key): string
    {
        return (string) collect(test()->getJson('/api/v1/roles', $auth)->assertOk()->json())->firstWhere('key', $key)['id'];
    }

    /** @return array<string, string> */
    private static function auth(string $tenantId, string $code, string $phone, CapturingOtpSender $otp): array
    {
        return ['Authorization' => 'Bearer '.Provisioning::otpToken($tenantId, $code, $phone, $otp)];
    }
}
