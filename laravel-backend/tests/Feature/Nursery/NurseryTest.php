<?php

declare(strict_types=1);

/*
 * Port of OnboardingIT's nursery part (AT-11.1): a nursery onboarded with its template alone reports to the family, follows
 * milestones and releases a child only to a verified person.
 */

use App\Modules\Backoffice\Plans\PlatformMetering;
use App\Modules\Nursery\Reports\DailyReportSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Backoffice\Onboarding;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('reports to the family, follows milestones and verifies the pickup', function (): void {
    $op = Onboarding::operator($this->otp);
    $owner = Onboarding::onboard($op, 'ob-nursery', 'NURSERY', '+201000099010', $this->otp);
    $s = Onboarding::seeded($owner);
    expect($s->classes)->toHaveKey('TODDLER-1');
    $tenantId = Onboarding::tenantId('ob-nursery');
    $today = CarbonImmutable::now('Africa/Cairo')->startOfDay();
    $day = $today->toDateString();
    $birth = $today->subMonthsNoOverflow(20)->toDateString();
    $child = People::createStudent($s, 'ليلى أحمد', $birth, 'FEMALE');
    $other = People::createStudent($s, 'عمر علي', $birth);
    People::enroll($s, $child, 'TODDLER-1', $day);
    People::enroll($s, $other, 'PRESCHOOL-1', $day);
    foreach ([[$child, '+201000099011', 'والد ليلى'], [$other, '+201000099014', 'والد عمر']] as [$student, $phone, $name]) {
        $this->postJson("/api/v1/students/{$student}/guardians", ['guardian' => ['fullName' => ['ar' => $name], 'phone' => $phone], 'relation' => 'FATHER', 'isPrimary' => true, 'canPickup' => true], $owner)
            ->assertCreated();
    }
    $teacher = AttendanceClass::staff($s, 'ميس منى', '+201000099012');
    $class = $this->getJson("/api/v1/classes/{$s->classes['TODDLER-1']}", $owner)->assertOk();
    $this->putJson("/api/v1/classes/{$s->classes['TODDLER-1']}", [
        'gradeNodeId' => $s->grades['TODDLER'], 'academicYearId' => $s->yearId, 'code' => 'TODDLER-1', 'name' => $class->json('name'), 'capacity' => 15, 'homeroomTeacherId' => $teacher,
    ], $owner + ['If-Match' => '"'.$class->json('version').'"'])->assertOk();
    $mona = AttendanceClass::teacherAuth($s, $tenantId, 'ob-nursery', $teacher, '+201000099012', $this->otp);
    $father = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenantId, 'ob-nursery', '+201000099011', $this->otp)];
    $stranger = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenantId, 'ob-nursery', '+201000099014', $this->otp)];

    // The teacher writes the day for her own class only; the family sees it once it is sent.
    $report = ['studentId' => $child, 'day' => $day, 'mood' => 'HAPPY', 'entries' => [['kind' => 'MEAL', 'at' => '10:30', 'data' => ['meal' => 'فطور', 'amount' => 'ALL']]]];
    expect($this->postJson('/api/v1/nursery/daily-reports', $report, $mona)->assertOk()->json('status'))->toBe('DRAFT');
    $this->postJson('/api/v1/nursery/daily-reports', ['studentId' => $other, 'day' => $day, 'mood' => 'CALM'], $mona)->assertNotFound();
    $this->postJson('/api/v1/nursery/daily-reports', ['studentId' => $child, 'day' => $day, 'mood' => 'GRUMPY'], $mona)->assertStatus(422)->assertJsonPath('code', 'invalid-mood');
    $this->postJson('/api/v1/nursery/daily-reports', ['studentId' => $child, 'day' => $today->addDay()->toDateString()], $mona)->assertStatus(422)->assertJsonPath('code', 'future-day');
    $this->postJson('/api/v1/nursery/daily-reports', ['studentId' => $child, 'day' => $day, 'entries' => [['kind' => 'NAP', 'at' => '12:00']]], $mona)->assertOk();
    expect($this->getJson("/api/v1/nursery/daily-reports?studentId={$child}", $father)->assertOk()->json())->toBe([]);
    expect($this->postJson('/api/v1/nursery/daily-reports/send', ['day' => $day], $mona)->assertStatus(202)->json('sent'))->toBe(1);
    $seen = $this->getJson("/api/v1/nursery/daily-reports?studentId={$child}", $father)->assertOk()->json();
    expect($seen)->toHaveCount(1)->and($seen[0]['mood'])->toBe('HAPPY')->and(array_column($seen[0]['entries'], 'kind'))->toBe(['MEAL', 'NAP'])
        ->and($seen[0]['entries'][0]['data'])->toBe(['meal' => 'فطور', 'amount' => 'ALL'])->and($seen[0]['studentName']['ar'])->toBe('ليلى أحمد');
    $this->getJson("/api/v1/nursery/daily-reports?studentId={$child}", $stranger)->assertNotFound();
    // The teacher of the class finds its children in the student list, and nobody else's.
    $mine = array_column($this->getJson('/api/v1/students', $mona)->assertOk()->json('items'), 'id');
    expect($mine)->toContain($child)->not->toContain($other);
    $this->getJson('/api/v1/nursery/daily-reports', $mona)->assertStatus(422)->assertJsonPath('code', 'filter-required');
    expect($this->getJson("/api/v1/nursery/daily-reports?classId={$s->classes['TODDLER-1']}", $mona)->assertOk()->json('*.studentId'))->toBe([$child]);

    // The sweep sends what is left once the sending time is reached.
    expect($this->getJson('/api/v1/nursery/settings', $owner)->assertOk()->json())->toBe(['sendAt' => '15:00', 'autoSend' => true]);
    $this->putJson('/api/v1/nursery/settings', ['sendAt' => '25:00', 'autoSend' => true], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-time');
    $this->putJson('/api/v1/nursery/settings', ['sendAt' => '00:00', 'autoSend' => true], $mona)->assertForbidden();
    $this->putJson('/api/v1/nursery/settings', ['sendAt' => '00:00', 'autoSend' => true], $owner)->assertOk();
    $this->postJson('/api/v1/nursery/daily-reports', ['studentId' => $other, 'day' => $day, 'mood' => 'CALM'], $owner)->assertOk();
    $sender = resolve(DailyReportSender::class);
    expect($sender->sweep($tenantId))->toBe(1)->and($sender->sweep($tenantId))->toBe(0);

    // Incidents: the family hears of them, and sees only those it was told of.
    $at = CarbonImmutable::now('UTC')->subMinutes(10)->format('Y-m-d\TH:i:s\Z');
    $this->postJson('/api/v1/nursery/incidents', ['studentId' => $child, 'kind' => 'INJURY', 'description' => 'خدش بسيط في الركبة', 'actionTaken' => 'تطهير', 'at' => $at], $mona)->assertCreated();
    $this->postJson('/api/v1/nursery/incidents', ['studentId' => $child, 'kind' => 'OTHER', 'description' => 'ملاحظة داخلية', 'at' => $at, 'notifyParentNow' => false], $mona)->assertCreated();
    $this->postJson('/api/v1/nursery/incidents', ['studentId' => $child, 'kind' => 'FIRE', 'description' => 'x', 'at' => $at], $mona)->assertStatus(422)->assertJsonPath('code', 'invalid-kind');
    expect($this->getJson("/api/v1/nursery/incidents?studentId={$child}", $mona)->assertOk()->json())->toHaveCount(2)
        ->and($this->getJson("/api/v1/nursery/incidents?studentId={$child}", $father)->assertOk()->json('*.kind'))->toBe(['INJURY']);

    // Milestones come from the template and follow the child's age.
    $areas = $this->getJson("/api/v1/nursery/milestones?studentId={$child}", $mona)->assertOk()->json();
    $due = collect($areas)->flatMap(static fn (array $a): array => $a['milestones'])->firstWhere('due', true);
    expect($due)->not->toBeNull();
    $this->postJson('/api/v1/nursery/milestones', ['studentId' => $child, 'milestoneId' => $due['milestoneId'], 'rating' => 'MAYBE'], $mona)->assertStatus(422);
    $this->postJson('/api/v1/nursery/milestones', ['studentId' => $child, 'milestoneId' => $due['milestoneId'], 'rating' => 'EMERGING'], $mona)->assertCreated();
    expect(json_encode($this->getJson("/api/v1/nursery/milestones?studentId={$child}", $father)->assertOk()->json()))->toContain('EMERGING');

    // Pickup: someone not on the list is refused; the added aunt needs the code sent to her phone; only once a day.
    $aunt = $this->postJson('/api/v1/nursery/pickup-authorizations', ['studentId' => $child, 'fullName' => 'سعاد محمد', 'relation' => 'خالة', 'phone' => '+201000099013'], $father)
        ->assertCreated()->json('id');
    $this->postJson('/api/v1/nursery/pickup-authorizations', ['studentId' => $child, 'fullName' => 'x', 'phone' => '0100'], $father)->assertStatus(422)->assertJsonPath('code', 'invalid-phone');
    expect($this->getJson("/api/v1/nursery/pickup-authorizations?studentId={$child}", $mona)->assertOk()->json('*.source'))->toBe(['GUARDIAN', 'ADDED']);
    $pickup = fn (?string $auth, string $method, ?string $code = null) => $this->postJson('/api/v1/nursery/pickups', ['studentId' => $child, 'authorizationId' => $auth, 'method' => $method, 'code' => $code], $mona);
    $pickup((string) Str::uuid(), 'PHOTO')->assertForbidden()->assertJsonPath('code', 'not-authorized');
    $pickup($aunt, 'PHOTO')->assertForbidden()->assertJsonPath('code', 'no-photo');
    $pickup($aunt, 'OTP', '123456')->assertForbidden()->assertJsonPath('code', 'code-expired');
    expect($this->postJson("/api/v1/nursery/pickup-authorizations/{$aunt}/code", ['studentId' => $child], $mona)->assertCreated()->json('code'))->toBeNull();
    $code = $this->otp->codes['+201000099013'];
    $pickup($aunt, 'OTP', $code === '000000' ? '111111' : '000000')->assertForbidden()->assertJsonPath('code', 'wrong-code');
    expect($pickup($aunt, 'OTP', $code)->assertCreated()->json('personName'))->toBe('سعاد محمد');
    $pickup($aunt, 'OTP', $code)->assertForbidden();
    expect($this->getJson('/api/v1/nursery/pickups', $mona)->assertOk()->json('*.personName'))->toBe(['سعاد محمد']);
    Onboarding::drain();
    expect(json_encode($this->getJson('/api/v1/notifications', $father)->assertOk()->json(), JSON_UNESCAPED_UNICODE))->toContain('سعاد محمد');
    $log = array_column($this->getJson('/api/v1/audit-events?limit=200', $owner)->assertOk()->json('items'), 'action');
    expect($log)->toContain('nursery.pickup.refused', 'nursery.pickup.release', 'nursery.reports.send');

    // Revoked people leave the list.
    $this->deleteJson("/api/v1/nursery/pickup-authorizations/{$aunt}", [], $father)->assertNoContent();
    $this->deleteJson("/api/v1/nursery/pickup-authorizations/{$aunt}", [], $father)->assertNotFound();
    expect($this->getJson("/api/v1/nursery/pickup-authorizations?studentId={$child}", $mona)->assertOk()->json('*.source'))->toBe(['GUARDIAN']);

    // The platform meters and bills it by its students, once per period.
    $metering = resolve(PlatformMetering::class);
    $metering->measure($today);
    expect($this->getJson("/api/v1/platform/usage?tenantId={$tenantId}", $op)->assertOk()->json('0.activeStudents'))->toBe(2);
    $next = $today->addMonthNoOverflow()->addDays(2);
    expect($metering->bill($next))->toBeGreaterThan(0)->and($metering->bill($next))->toBe(0);
    $invoice = $this->getJson("/api/v1/platform/invoices?tenantId={$tenantId}", $op)->assertOk()->json();
    expect($invoice)->toHaveCount(1)->and($invoice[0]['amount']['amountMinor'])->toBe(2 * 1500);
});
