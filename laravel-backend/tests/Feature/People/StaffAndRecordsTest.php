<?php

declare(strict_types=1);

use App\Modules\People\Models\MedicalProfile;
use App\Modules\People\Students\StudentRecords;
use App\Platform\Crypto\FieldEncryptor;
use Illuminate\Support\Facades\File;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    $this->filesRoot = sys_get_temp_dir().'/taallam-files-'.bin2hex(random_bytes(6));
    config(['taallam.files.root' => $this->filesRoot]);
});

afterEach(function (): void {
    File::deleteDirectory($this->filesRoot);
});

/** @return array{0: array<string, string>, 1: string} */
function recordsOwner(string $code, string $phone): array
{
    $tenant = Provisioning::provision($code, $phone);

    return [['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $phone, test()->otp)], $tenant->id];
}

it('encrypts medical notes at rest, audits reading them and hides them from parents', function (): void {
    [$owner, $tenant] = recordsOwner('people-beta', '+201000005002');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $st = People::createStudent($s, 'طالب');
    expect($this->getJson("/api/v1/students/{$st}/medical", $owner)->assertOk()->json())
        ->toBe(['bloodType' => null, 'allergies' => null, 'conditions' => null, 'medications' => null, 'alertSummary' => null, 'emergencyContacts' => []]);
    $this->putJson("/api/v1/students/{$st}/medical", [
        'bloodType' => 'O+', 'allergies' => 'حساسية من الفول السوداني، البيض', 'alertSummary' => 'حساسية طعام',
        'emergencyContacts' => [['name' => 'الأم', 'phone' => '01006006006', 'relation' => 'MOTHER']],
    ], $owner)->assertOk()->assertJsonPath('emergencyContacts.0.phone', '+201006006006');
    $back = $this->getJson("/api/v1/students/{$st}/medical", $owner)->assertOk()->json();
    expect($back['allergies'])->toBe('حساسية من الفول السوداني، البيض')
        ->and($back['emergencyContacts'])->toBe([['name' => 'الأم', 'phone' => '+201006006006', 'relation' => 'MOTHER']])
        ->and(array_keys($back))->toBe(['bloodType', 'allergies', 'conditions', 'medications', 'alertSummary', 'emergencyContacts']);

    $stored = Accounts::in($tenant, fn (): MedicalProfile => MedicalProfile::query()->where('student_id', $st)->firstOrFail());
    expect($stored->allergies_enc)->not->toContain('الفول')->not->toBeEmpty()
        ->and($stored->emergency_contacts_enc)->not->toContain('01006006006')
        ->and($stored->alert_summary)->toBe('حساسية طعام')
        ->and(resolve(FieldEncryptor::class)->decrypt($stored->emergency_contacts_enc))->toBe('[{"name":"الأم","phone":"+201006006006","relation":"MOTHER"}]')
        ->and(Accounts::in($tenant, fn (): array => resolve(StudentRecords::class)->allergies($st)))->toBe(['حساسية من الفول السوداني', 'البيض']);

    expect($this->getJson('/api/v1/students?limit=10', $owner)->assertOk()->json('items.0.hasMedicalAlert'))->toBeTrue();
    $actions = array_column($this->getJson('/api/v1/audit-events?limit=200', $owner)->assertOk()->json('items'), 'action');
    expect($actions)->toContain('people.medical.update')->toContain('people.medical.view');

    $this->putJson("/api/v1/students/{$st}/medical", ['bloodType' => 'Z+'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-blood-type');
    $this->putJson("/api/v1/students/{$st}/medical", ['alertSummary' => str_repeat('x', 201)], $owner)->assertStatus(422)->assertJsonPath('code', 'alert-too-long');
    $this->putJson("/api/v1/students/{$st}/medical", ['emergencyContacts' => [['name' => 'x', 'phone' => '12']]], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-phone');

    // A parent sees the child but not the medical file.
    $this->postJson("/api/v1/students/{$st}/guardians", ['guardian' => ['fullName' => ['ar' => 'الأب'], 'phone' => '01005005002'], 'relation' => 'FATHER'], $owner)->assertCreated();
    $parent = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant, 'people-beta', '+201005005002', $this->otp)];
    $this->getJson("/api/v1/students/{$st}", $parent)->assertOk();
    $this->getJson("/api/v1/students/{$st}/medical", $parent)->assertForbidden();
});

it('attaches documents whose files follow the student visibility', function (): void {
    [$owner, $tenant] = recordsOwner('people-docs', '+201000005021');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $st = People::createStudent($s, 'صاحب الوثيقة');
    $pdf = "%PDF-1.7\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    $ticket = $this->postJson('/api/v1/files', ['fileName' => 'birth.pdf', 'mime' => 'application/pdf', 'size' => strlen($pdf), 'purpose' => 'DOCUMENT'], $owner)->assertCreated();
    $this->call('PUT', $ticket->json('uploadUrl'), [], [], [], $this->transformHeadersToServerVars($owner + ['Content-Type' => 'application/pdf']), $pdf)->assertOk();
    $fileId = $ticket->json('fileId');

    $doc = $this->postJson("/api/v1/students/{$st}/documents", ['docType' => 'BIRTH_CERTIFICATE', 'fileId' => $fileId, 'expiresOn' => '2030-01-01'], $owner)->assertCreated()->json();
    expect($doc)->toBe(['id' => $doc['id'], 'docType' => 'BIRTH_CERTIFICATE', 'fileId' => $fileId, 'expiresOn' => '2030-01-01', 'verification' => 'PENDING'])
        ->and($this->getJson("/api/v1/students/{$st}/documents", $owner)->assertOk()->json())->toBe([$doc]);
    $this->postJson("/api/v1/students/{$st}/documents", ['docType' => 'DIPLOMA', 'fileId' => $fileId], $owner)->assertStatus(400);
    $this->postJson("/api/v1/students/{$st}/documents", ['docType' => 'OTHER', 'fileId' => $s->yearId], $owner)->assertNotFound();

    expect(Accounts::in($tenant, fn (): ?bool => resolve(StudentRecords::class)->canReadFile($s->yearId)))->toBeNull();
});

it('manages staff, teachables, qualifications and contracts', function (): void {
    [$owner] = recordsOwner('people-staff', '+201000005031');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH', 'ARB']);
    $body = [
        'branchId' => $s->branchId, 'fullName' => ['ar' => 'منى المعلمة'], 'phone' => '01000005131', 'email' => ' Mona@School.EG ', 'jobTitle' => 'معلم',
        'maxWeeklyPeriods' => 24, 'teachables' => [['subjectId' => $s->subjects['MATH']], ['subjectId' => $s->subjects['MATH']], ['subjectId' => $s->subjects['ARB'], 'gradeNodeId' => $s->grades['G1']]],
        'qualifications' => [['title' => 'بكالوريوس تربية', 'institution' => 'جامعة القاهرة', 'year' => 2010]],
    ];
    $staff = $this->postJson('/api/v1/staff', $body, $owner)->assertCreated()->json();
    expect($staff['staffCode'])->toBe('ST0001')
        ->and($staff['email'])->toBe('mona@school.eg')
        ->and($staff['phone'])->toBe('+201000005131')
        ->and($staff['userId'])->not->toBeNull()
        ->and($staff['teachables'])->toHaveCount(2)
        ->and(array_keys($staff))->toBe([
            'id', 'branchId', 'staffCode', 'fullName', 'phone', 'email', 'jobTitle', 'maxWeeklyPeriods', 'teachables', 'qualifications', 'contracts',
            'currentWeeklyPeriods', 'userId', 'version',
        ]);
    $this->postJson('/api/v1/staff', [...$body, 'phone' => '+201000005131'], $owner)->assertStatus(409)->assertJsonPath('code', 'duplicate-phone');
    $this->postJson('/api/v1/staff', [...$body, 'phone' => null, 'qualifications' => [['title' => 'x', 'year' => 1900]]], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-year');
    $second = $this->postJson('/api/v1/staff', [...$body, 'phone' => null, 'email' => null, 'teachables' => null], $owner)->assertCreated()->json();
    expect($second['staffCode'])->toBe('ST0002')->and($second['userId'])->toBeNull()->and($second['teachables'])->toBe([]);

    // Updating with a list replaces it; omitting it keeps it.
    $updated = $this->putJson("/api/v1/staff/{$staff['id']}", [...$body, 'teachables' => [['subjectId' => $s->subjects['ARB']]], 'qualifications' => null], $owner + ['If-Match' => '"'.$staff['version'].'"'])
        ->assertOk()->json();
    expect($updated['teachables'])->toBe([['subjectId' => $s->subjects['ARB'], 'gradeNodeId' => null]])->and($updated['qualifications'])->toHaveCount(1);

    $contract = $this->postJson("/api/v1/staff/{$staff['id']}/contracts", [
        'kind' => 'FULL_TIME', 'startsOn' => '2026-09-01', 'endsOn' => '2027-06-30', 'payBasis' => 'MIXED',
        'monthlySalary' => ['amountMinor' => 800000, 'currency' => 'EGP'], 'perSessionRate' => ['amountMinor' => 15000, 'currency' => 'EGP'],
    ], $owner)->assertCreated()->json();
    expect($contract)->toBe([
        'id' => $contract['id'], 'kind' => 'FULL_TIME', 'startsOn' => '2026-09-01', 'endsOn' => '2027-06-30', 'payBasis' => 'MIXED',
        'monthlySalary' => ['amountMinor' => 800000, 'currency' => 'EGP'], 'perSessionRate' => ['amountMinor' => 15000, 'currency' => 'EGP'],
    ]);
    $c = ['kind' => 'PART_TIME', 'startsOn' => '2027-01-01', 'payBasis' => 'MONTHLY', 'monthlySalary' => ['amountMinor' => 1, 'currency' => 'EGP']];
    $this->postJson("/api/v1/staff/{$staff['id']}/contracts", $c, $owner)->assertStatus(409)->assertJsonPath('code', 'contract-overlap');
    $this->postJson("/api/v1/staff/{$staff['id']}/contracts", [...$c, 'startsOn' => '2027-07-01', 'monthlySalary' => null], $owner)->assertStatus(422)->assertJsonPath('code', 'monthly-required');
    $this->postJson("/api/v1/staff/{$staff['id']}/contracts", [...$c, 'startsOn' => '2027-07-01', 'payBasis' => 'MIXED', 'perSessionRate' => ['amountMinor' => 1, 'currency' => 'USD']], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'currency-mismatch');
    $this->postJson("/api/v1/staff/{$staff['id']}/contracts", [...$c, 'startsOn' => '2027-07-01', 'monthlySalary' => ['amountMinor' => 1, 'currency' => 'XXQ']], $owner)->assertStatus(400);
    $this->postJson("/api/v1/staff/{$staff['id']}/contracts", [...$c, 'startsOn' => '2027-07-01'], $owner)->assertCreated()->assertJsonPath('perSessionRate', null);

    $page = $this->getJson('/api/v1/staff?limit=1', $owner)->assertOk()->json();
    expect(array_column($page['items'], 'staffCode'))->toBe(['ST0001'])->and($page['nextCursor'])->toBe('ST0001')
        ->and(array_column($this->getJson('/api/v1/staff?cursor=ST0001', $owner)->json('items'), 'staffCode'))->toBe(['ST0002'])
        ->and(array_column($this->getJson('/api/v1/staff?q=5131', $owner)->json('items'), 'staffCode'))->toBe(['ST0001'])
        ->and(array_column($this->getJson('/api/v1/staff/'.$staff['id'], $owner)->json('contracts'), 'startsOn'))->toBe(['2027-07-01', '2026-09-01']);
});
