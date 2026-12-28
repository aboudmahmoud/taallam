<?php

declare(strict_types=1);

namespace Tests\Support\Grading;

use App\Modules\Tenancy\Api\InstitutionType;
use App\Platform\Tenancy\SystemAccess;
use Carbon\CarbonImmutable;
use Closure;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;

/**
 * The attendance class (three G1-A pupils with a parent each, a MATH teacher) plus its teaching assignment and the grading
 * period of today, for grading tests.
 *
 * @phpstan-type GradingSetup array{s: School, tenantId: string, owner: array<string, string>, teacher: string, teacherAuth: array<string, string>, students: list<string>, parents: list<string>, assignment: string, period: string, periodKind: string, code: string}
 */
final class GradingClass
{
    /** @return GradingSetup */
    public static function setup(string $code, int $base, CapturingOtpSender $otp, InstitutionType $type = InstitutionType::School): array
    {
        $t = test();
        $c = AttendanceClass::setup($code, $base, $otp, $type);
        $owner = $c['s']->auth;
        $assignment = (string) $t->getJson("/api/v1/teaching-assignments?teacherId={$c['teacher']}", $owner)->assertOk()->json('0.id');
        $today = AttendanceClass::today()->toDateString();
        $periods = $t->getJson("/api/v1/academic-years/{$c['s']->yearId}/grading-periods", $owner)->assertOk()->json();
        // The narrowest period containing today: a month when the year has months.
        $inside = array_values(array_filter($periods, static fn (array $p): bool => $p['startsOn'] <= $today && $p['endsOn'] >= $today));
        usort($inside, static fn (array $a, array $b): int => strcmp((string) $b['startsOn'], (string) $a['startsOn']) ?: strcmp((string) $a['endsOn'], (string) $b['endsOn']));

        return [...$c, 'owner' => $owner, 'assignment' => $assignment, 'period' => (string) $inside[0]['id'], 'periodKind' => (string) $inside[0]['kind'], 'code' => $code];
    }

    /** @param array<string, mixed> $extra */
    public static function assessment(array $c, string $category = 'QUIZ', int|float $max = 10, array $extra = []): string
    {
        return (string) test()->postJson('/api/v1/assessments', [
            'teachingAssignmentId' => $c['assignment'], 'categoryKey' => $category, 'gradingPeriodId' => $c['period'], 'title' => ['ar' => 'اختبار قصير'],
            'heldOn' => AttendanceClass::today()->toDateString(), 'maxMarks' => $max, ...$extra,
        ], $c['teacherAuth'])->assertCreated()->json('id');
    }

    /**
     * Submits (teacher), approves and publishes (owner).
     *
     * @param  GradingSetup  $c
     */
    public static function publish(array $c, string $assessment, ?CarbonImmutable $releaseOn = null): void
    {
        $t = test();
        $t->postJson("/api/v1/assessments/{$assessment}/workflow", ['action' => 'SUBMIT'], $c['teacherAuth'])->assertOk();
        $t->postJson("/api/v1/assessments/{$assessment}/workflow", ['action' => 'APPROVE'], $c['owner'])->assertOk();
        $t->postJson("/api/v1/assessments/{$assessment}/workflow", ['action' => 'PUBLISH', ...($releaseOn === null ? [] : ['releaseOn' => $releaseOn->toDateString()])], $c['owner'])->assertOk();
    }

    /** @return array<string, string> */
    public static function parentAuth(array $c, int $i, CapturingOtpSender $otp): array
    {
        return ['Authorization' => 'Bearer '.Provisioning::otpToken($c['tenantId'], $c['code'], $c['parents'][$i], $otp)];
    }

    /**
     * Runs $work as the tenant's system (raw SQL in tests).
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function asSystem(string $tenantId, Closure $work): mixed
    {
        return resolve(SystemAccess::class)->asSystem($tenantId, 'test', $work);
    }
}
