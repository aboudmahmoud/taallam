<?php

declare(strict_types=1);

use App\Modules\Analytics\Projections\AnalyticsProjector;
use App\Platform\Outbox\OutboxRelay;
use App\Platform\Outbox\OutboxReplay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| ADR-0020 (P10-T02): the live event stream fills the read models, and replaying the tenant's outbox from scratch
| (POST /analytics/rebuild) gives the same rows; applying an event twice changes nothing.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array<string, list<array<string, mixed>>> every fact row of the tenant, in a stable order */
function analyticsFacts(string $tenantId): array
{
    return GradingClass::asSystem($tenantId, static function (): array {
        $out = [];
        foreach (AnalyticsProjector::FACT_TABLES as $table) {
            $rows = array_map(static fn (object $r): array => (array) $r, DB::table($table)->get()->all());
            usort($rows, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
            $out[$table] = $rows;
        }

        return $out;
    });
}

it('projects events into facts and rebuilds the same facts from the outbox', function (): void {
    $c = GradingClass::setup('anl-proj', 8601, $this->otp);
    [$a, $b, $d] = $c['students'];

    $this->postJson('/api/v1/attendance/sessions', AttendanceClass::session($c, ['PRESENT', 'ABSENT', 'LATE']), $c['teacherAuth'])->assertCreated();
    $quiz = GradingClass::assessment($c);
    $this->putJson("/api/v1/assessments/{$quiz}/marks", [['studentId' => $a, 'value' => 9.5], ['studentId' => $b, 'value' => 4], ['studentId' => $d, 'special' => 'ABS']], $c['teacherAuth'])
        ->assertOk();
    GradingClass::publish($c, $quiz);
    $this->postJson('/api/v1/homework', [
        'teachingAssignmentId' => $c['assignment'], 'title' => ['ar' => 'تمارين'], 'dueAt' => CarbonImmutable::now('UTC')->addDays(2)->toIso8601ZuluString(), 'maxMarks' => 10,
    ], $c['teacherAuth'])->assertCreated();
    while (resolve(OutboxRelay::class)->relayOnce() > 0);

    $live = analyticsFacts($c['tenantId']);
    expect($live['analytics_attendance_fact'])->toHaveCount(3)
        ->and($live['analytics_assessment_fact'])->toHaveCount(1)
        ->and($live['analytics_assessment_fact'][0]['teacher_id'])->toBe($c['teacher'])
        ->and($live['analytics_homework_fact'])->toHaveCount(3);
    $marks = array_column($live['analytics_mark_fact'], null, 'student_id');
    expect($marks[$a]['earned'])->toBe('9.50')->and((bool) $marks[$a]['counted'])->toBeTrue()
        ->and($marks[$d]['earned'])->toBe('0.00')->and($marks[$d]['special'])->toBe('ABS')->and((bool) $marks[$d]['counted'])->toBeTrue();

    // A second delivery of every event changes nothing.
    $events = resolve(OutboxReplay::class)->page($c['tenantId'], AnalyticsProjector::EVENTS, null);
    expect(count($events))->toBeGreaterThanOrEqual(3);
    GradingClass::asSystem($c['tenantId'], static function () use ($events): void {
        foreach ($events as $m) {
            resolve(AnalyticsProjector::class)->apply($m);
        }
    });
    expect(analyticsFacts($c['tenantId']))->toBe($live);

    // Only a tenant-wide role rebuilds; the job replays the outbox into the same rows.
    $this->postJson('/api/v1/analytics/rebuild', [], $c['teacherAuth'])->assertForbidden();
    GradingClass::asSystem($c['tenantId'], static fn (): int => DB::table('analytics_mark_fact')->delete());
    $job = $this->postJson('/api/v1/analytics/rebuild', [], $c['owner'])->assertStatus(202)->assertHeader('Location')->json('id');
    $this->getJson("/api/v1/jobs/{$job}", $c['owner'])->assertOk()->assertJsonPath('status', 'SUCCEEDED')->assertJsonPath('result.events', count($events));
    expect(analyticsFacts($c['tenantId']))->toBe($live);
});
