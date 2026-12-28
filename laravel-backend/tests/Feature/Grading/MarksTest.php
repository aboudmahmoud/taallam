<?php

declare(strict_types=1);

use App\Modules\Grading\Consumers\OnlineMarks;
use App\Modules\Grading\Marks\MarksImportHandler;
use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\Grading\Models\Mark;
use App\Modules\Tenancy\Api\InstitutionType;
use App\Platform\Database\SessionFlags;
use App\Platform\Database\Triggers;
use App\Platform\Outbox\OutboxMessage;
use App\Platform\Tenancy\TenantDB;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| Grade entry (M15): the mark grid with its ETag, the batch workflow with four-eyes review, and published marks that only
| an amendment changes, guarded by a database trigger (Kotlin PublishedImmutabilityIT, AT-7.4).
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

function markValue(string $tenant, string $id): string
{
    return (string) GradingClass::asSystem($tenant, static fn (): mixed => DB::table('grading_mark')->where('id', $id)->value('value'));
}

it('rejects a direct update or delete of a published mark; only the amendment path changes it', function (): void {
    $c = GradingClass::setup('immutable', 7301, $this->otp);
    $a = GradingClass::assessment($c);
    [$s1, $s2, $s3] = $c['students'];
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 7], ['studentId' => $s2, 'value' => 9], ['studentId' => $s3, 'value' => 5.5]], $c['teacherAuth'])
        ->assertOk()->assertHeader('ETag', '"1"');
    $markId = (string) GradingClass::asSystem($c['tenantId'], static fn (): mixed => DB::table('grading_mark')->where('student_id', $s1)->value('id'));

    // Before publishing, SQL may change a mark (the application does so through the grid).
    GradingClass::asSystem($c['tenantId'], static fn (): int => DB::table('grading_mark')->where('id', $markId)->update(['comment' => 'draft note']));

    GradingClass::publish($c, $a);

    $direct = static fn (Closure $q): mixed => GradingClass::asSystem($c['tenantId'], $q);
    if (Triggers::enabled()) {
        expect(fn (): mixed => $direct(static fn (): int => DB::table('grading_mark')->where('id', $markId)->update(['value' => 10])))->toThrow(QueryException::class, 'published')
            ->and(fn (): mixed => $direct(static fn (): int => DB::table('grading_mark')->where('id', $markId)->update(['special' => 'ABS', 'value' => null])))->toThrow(QueryException::class)
            ->and(fn (): mixed => $direct(static fn (): int => DB::table('grading_mark')->where('id', $markId)->delete()))->toThrow(QueryException::class);
        // The amendment flag does not outlive its block: setting it once does not open the next statement.
        resolve(SessionFlags::class)->with(SessionFlags::MARK_AMENDMENT, static fn (): null => null);
        expect(fn (): mixed => $direct(static fn (): int => DB::table('grading_mark')->where('id', $markId)->update(['value' => 10])))->toThrow(QueryException::class);
    } else {
        // Without triggers (shared hosting, TAALLAM_DB_TRIGGERS=false) the model refuses; SQL past it is not caught.
        $update = static fn (array $values): Closure => static fn (): mixed => $direct(static fn (): bool => Mark::query()->whereKey($markId)->firstOrFail()->update($values));
        expect($update(['value' => 10]))->toThrow(LogicException::class, 'published')
            ->and(fn (): mixed => $direct(static fn (): ?bool => Mark::query()->whereKey($markId)->firstOrFail()->delete()))->toThrow(LogicException::class, 'published');
        resolve(SessionFlags::class)->with(SessionFlags::MARK_AMENDMENT, static fn (): null => null);
        expect($update(['value' => 10]))->toThrow(LogicException::class);
    }
    expect(BigDecimal::of(markValue($c['tenantId'], $markId))->isEqualTo(7))->toBeTrue();

    // The grid refuses too, and the amendment path works and is recorded.
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 8]], $c['teacherAuth'])->assertStatus(409)->assertJsonPath('code', 'batch-locked');
    $this->postJson("/api/v1/marks/{$markId}/amendments", ['newValue' => 8, 'reason' => 'خطأ في رصد الدرجة'], $c['owner'])->assertCreated()->assertJsonPath('status', 'APPLIED');
    expect(BigDecimal::of(markValue($c['tenantId'], $markId))->isEqualTo(8))->toBeTrue();
    $this->getJson("/api/v1/marks/{$markId}/history", $c['owner'])->assertOk()->assertJsonCount(1)->assertJsonPath('0.oldValue', 7.0)->assertJsonPath('0.newValue', 8.0);
    // A teacher's amendment waits for a reviewer and changes nothing until approved.
    $pending = $this->postJson("/api/v1/marks/{$markId}/amendments", ['newValue' => 9, 'reason' => 'إعادة جمع الدرجات'], $c['teacherAuth'])->assertCreated()
        ->assertJsonPath('status', 'PENDING')->json('id');
    expect(BigDecimal::of(markValue($c['tenantId'], $markId))->isEqualTo(8))->toBeTrue();
    expect($this->postJson("/api/v1/mark-amendments/{$pending}/decision", ['approve' => true], $c['teacherAuth'])->status())->toBeIn([403, 404, 422]);
    $this->getJson('/api/v1/mark-amendments', $c['owner'])->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $pending);
    $this->postJson("/api/v1/mark-amendments/{$pending}/decision", ['approve' => true], $c['owner'])->assertOk()->assertJsonPath('status', 'APPLIED');
    expect(BigDecimal::of(markValue($c['tenantId'], $markId))->isEqualTo(9))->toBeTrue();
    // The results follow the amendment: 9 / 10.
    $this->getJson("/api/v1/results?studentId={$s1}&periodKind=EXAM&periodRef={$a}", $c['owner'])->assertOk()->assertJsonPath('0.percent', 90.0);
});

it('runs the batch workflow with validation, locking, four-eyes and its history', function (): void {
    $c = GradingClass::setup('workflow', 7302, $this->otp);
    $a = GradingClass::assessment($c, max: 20);
    [$s1, $s2, $s3] = $c['students'];

    $sheet = $this->getJson("/api/v1/assessments/{$a}/marks", $c['teacherAuth'])->assertOk()->assertHeader('ETag', '"0"');
    expect($sheet->json('status'))->toBe('DRAFT')->and($sheet->json('rows'))->toHaveCount(3)->and($sheet->json('rows.0.markId'))->toBeNull();

    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 21]], $c['teacherAuth'])->assertStatus(422)
        ->assertJsonPath('code', 'invalid-marks')->assertJsonPath('errors.0.code', 'out-of-range');
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 1.255]], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('errors.0.code', 'too-many-decimals');
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 3, 'special' => 'ABS']], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('errors.0.code', 'value-and-special');
    $sheet = $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 18.5], ['studentId' => $s3, 'value' => 4]], [...$c['teacherAuth'], 'If-Match' => '"0"'])
        ->assertOk()->assertHeader('ETag', '"1"');
    // A stale If-Match and a stale row version are refused.
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 18]], [...$c['teacherAuth'], 'If-Match' => '"0"'])->assertStatus(412);
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s1, 'value' => 18, 'baseVersion' => 7]], $c['teacherAuth'])->assertStatus(409)->assertJsonPath('code', 'mark-conflict');

    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'SUBMIT'], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'marks-incomplete');
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s2, 'special' => 'ABS']], $c['teacherAuth'])->assertOk();
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'SUBMIT'], $c['teacherAuth'])->assertOk()->assertJsonPath('status', 'SUBMITTED');
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'APPROVE'], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'reviewer-only');
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s2, 'value' => 3]], $c['teacherAuth'])->assertStatus(409);
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'RETURN'], $c['owner'])->assertStatus(422)->assertJsonPath('code', 'comment-required');
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'RETURN', 'comment' => 'راجع درجة يوسف'], $c['owner'])->assertOk()->assertJsonPath('status', 'RETURNED');
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s3, 'value' => 6]], $c['teacherAuth'])->assertOk();
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'SUBMIT'], $c['teacherAuth'])->assertOk();
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'PUBLISH'], $c['owner'])->assertStatus(409)->assertJsonPath('code', 'invalid-transition');
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'APPROVE', 'comment' => 'مراجَع'], $c['owner'])->assertOk();
    $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'PUBLISH'], $c['owner'])->assertOk()->assertJsonPath('status', 'PUBLISHED')
        ->assertJsonPath('stats.average', 12.25)->assertJsonPath('stats.max', 18.5);

    $history = $this->getJson("/api/v1/assessments/{$a}/workflow", $c['teacherAuth'])->assertOk()->json();
    expect(array_column($history, 'action'))->toBe(['SUBMIT', 'RETURN', 'SUBMIT', 'APPROVE', 'PUBLISH'])
        ->and($history[1]['comment'])->toBe('راجع درجة يوسف');
    $this->getJson("/api/v1/assessments?teachingAssignmentId={$c['assignment']}&status=PUBLISHED", $c['teacherAuth'])->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $a);
    // Results: 18.5 / 20 = 92.5 %, 6 / 20 = 30 %, absent counts zero; class average over the three.
    $r = $this->getJson("/api/v1/results?classId={$c['s']->classes['G1-A']}&periodKind=EXAM&periodRef={$a}", $c['owner'])->assertOk()->json();
    $by = array_column($r, null, 'studentId');
    expect($by[$s1]['percent'])->toBe(92.5)->and($by[$s1]['classRank'])->toBe(1)->and($by[$s3]['classRank'])->toBe(2)
        ->and($by[$s2]['percent'])->toEqual(0)->and($by[$s1]['classSize'])->toBe(3)->and($by[$s1]['classAverage'])->toBe(40.83);
});

it('lists the newest assessments first, and a teacher their own however many others the school has', function (): void {
    $c = GradingClass::setup('many-assessments', 7321, $this->otp);
    $a = GradingClass::assessment($c);
    GradingClass::asSystem($c['tenantId'], static fn (): mixed => TenantDB::transaction(static function () use ($a): void {
        $row = GradedAssessment::query()->findOrFail($a)->getAttributes();
        $others = array_map(static fn (int $i): array => [...$row, 'id' => (string) Str::uuid7(), 'teaching_assignment_id' => (string) Str::uuid7(), 'held_on' => $i === 0 ? '2099-01-01' : '2098-01-01'], range(0, 500));
        foreach (array_chunk($others, 100) as $chunk) {
            TenantDB::table('grading_assessment')->insert($chunk);
        }
    }));

    $this->getJson('/api/v1/assessments', $c['teacherAuth'])->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $a);
    $this->getJson('/api/v1/assessments', $c['owner'])->assertOk()->assertJsonCount(500)->assertJsonPath('0.heldOn', '2099-01-01');
});

it('lets the owner of a tutoring business publish their own marks, and nobody of a school', function (): void {
    foreach (['tutor-alone' => [7311, InstitutionType::Tutoring, 200], 'school-owner' => [7312, InstitutionType::School, 422]] as $code => [$base, $type, $status]) {
        $c = GradingClass::setup($code, $base, $this->otp, $type);
        $a = GradingClass::assessment([...$c, 'teacherAuth' => $c['owner']]);
        $this->putJson("/api/v1/assessments/{$a}/marks", array_map(static fn (string $s): array => ['studentId' => $s, 'value' => 7], $c['students']), $c['owner'])->assertOk();
        $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'SUBMIT'], $c['owner'])->assertOk();
        $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'APPROVE'], $c['owner'])->assertStatus($status);
        $this->postJson("/api/v1/assessments/{$a}/workflow", ['action' => 'PUBLISH'], $c['owner'])->assertStatus($status === 200 ? 200 : 409);
    }
});

it('turns graded online attempts into marks scaled to the assessment, unless a teacher entered one', function (): void {
    $c = GradingClass::setup('online', 7303, $this->otp);
    [$s1, $s2] = $c['students'];
    $a = GradingClass::assessment($c, 'MONTHLY', 20, ['sittingId' => (string) Str::uuid7()]);
    $this->putJson("/api/v1/assessments/{$a}/marks", [['studentId' => $s2, 'value' => 15]], $c['teacherAuth'])->assertOk();
    $graded = static fn (string $student, float $score): OutboxMessage => new OutboxMessage((string) Str::uuid7(), 'assessment.attempt-graded', $c['tenantId'], 'Attempt',
        (string) Str::uuid7(), '2026-12-19T10:00:00Z', (string) json_encode(['attemptId' => (string) Str::uuid7(), 'assessmentId' => $a, 'studentId' => $student, 'score' => $score, 'maxScore' => 29.0]));
    GradingClass::asSystem($c['tenantId'], static fn (): mixed => TenantDB::transaction(static function () use ($graded, $s1, $s2): void {
        resolve(OnlineMarks::class)->handle($graded($s1, 28.0));
        resolve(OnlineMarks::class)->handle($graded($s2, 1.0));
    }));

    $by = [];
    foreach ($this->getJson("/api/v1/assessments/{$a}/marks", $c['teacherAuth'])->assertOk()->json('rows') as $r) {
        $by[$r['student']['id']] = $r;
    }
    // 28 / 29 × 20 = 19.31; the teacher's 15 stays.
    expect($by[$s1]['value'])->toBe(19.31)->and($by[$s1]['source'])->toBe('ONLINE')
        ->and($by[$s2]['value'])->toEqual(15)->and($by[$s2]['source'])->toBe('MANUAL');
});

it('reads marks from an import sheet in Arabic or English', function (): void {
    $max = BigDecimal::of(20);
    expect(MarksImportHandler::parse('١٧٫٥', $max)[0]?->__toString())->toBe('17.50')
        ->and(MarksImportHandler::parse('غ', $max))->toBe([null, 'ABS'])
        ->and(MarksImportHandler::parse('exc', $max))->toBe([null, 'EXC'])
        ->and(MarksImportHandler::parse('21', $max))->toBeNull()
        ->and(MarksImportHandler::parse('1.255', $max))->toBeNull()
        ->and(MarksImportHandler::parse('abc', $max))->toBeNull();
});
