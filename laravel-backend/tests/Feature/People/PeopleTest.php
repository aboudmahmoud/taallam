<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Search\ArabicNormalizer;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array{0: array<string, string>, 1: string} auth headers and tenant id */
function peopleOwner(string $code, string $phone): array
{
    $tenant = Provisioning::provision($code, $phone);

    return [['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $phone, test()->otp)], $tenant->id];
}

/** @return array<string, string> */
function peopleLogin(string $tenantId, string $code, string $phone): array
{
    return ['Authorization' => 'Bearer '.Provisioning::otpToken($tenantId, $code, $phone, test()->otp)];
}

it('lets a parent see only the children they may view', function (): void {
    [$owner, $tenant] = peopleOwner('people-alpha', '+201000005001');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $mine = People::createStudent($s, 'ابني');
    $other = People::createStudent($s, 'ابن الجيران');
    $this->postJson("/api/v1/students/{$mine}/guardians", [
        'guardian' => ['fullName' => ['ar' => 'الأب'], 'phone' => '01005005001'], 'relation' => 'FATHER', 'isPrimary' => true,
    ], $owner)->assertCreated();
    // The same phone in another format resolves to the same guardian (de-duplication by phone).
    $link2 = $this->postJson("/api/v1/students/{$other}/guardians", [
        'guardian' => ['fullName' => ['ar' => 'اسم آخر'], 'phone' => '+201005005001'], 'relation' => 'UNCLE', 'canView' => false,
    ], $owner)->assertCreated()->json();
    expect($link2['guardian']['fullName']['ar'])->toBe('الأب')
        ->and(array_keys($link2))->toBe(['guardianId', 'guardian', 'relation', 'isPrimary', 'financiallyResponsible', 'canPickup', 'canView'])
        ->and($link2['isPrimary'])->toBeTrue(); // the only link of that student becomes primary

    $parent = peopleLogin($tenant, 'people-alpha', '+201005005001');
    expect(array_column($this->getJson('/api/v1/me/children', $parent)->assertOk()->json(), 'id'))->toBe([$mine]);
    $this->getJson("/api/v1/students/{$mine}", $parent)->assertOk();
    $this->getJson("/api/v1/students/{$other}", $parent)->assertNotFound();
    expect($this->getJson('/api/v1/students', $parent)->assertOk()->json('items'))->toHaveCount(1);
    // Parents cannot read other guardians.
    $this->getJson('/api/v1/guardians', $parent)->assertForbidden();

    // The two students are siblings for the owner, who sees both.
    $view = $this->getJson("/api/v1/students/{$mine}", $owner)->assertOk()->json();
    expect(array_column($view['siblings'], 'id'))->toBe([$other])
        ->and(array_keys($view))->toBe([
            'id', 'branchId', 'studentCode', 'fullName', 'birthDate', 'gender', 'nationality', 'religion', 'photoFileId', 'address', 'status',
            'nationalIdMasked', 'currentEnrollment', 'guardians', 'siblings', 'userId', 'version',
        ])
        ->and($view['guardians'][0]['guardian']['phone'])->toBe('+201005005001')
        ->and($view['guardians'][0]['guardian']['nationalId'])->toBeNull();
});

it('generates student codes, encrypts national ids and keeps search words', function (): void {
    [$owner, $tenant] = peopleOwner('people-codes', '+201000005011');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $body = ['branchId' => $s->branchId, 'fullName' => ['ar' => 'أحمد الطالب', 'en' => 'Ahmed Student'], 'birthDate' => '2018-03-04', 'gender' => 'MALE', 'nationalId' => '٣١٨٠٣٠٤٠١٠٠١٢٣'];
    $first = $this->postJson('/api/v1/students', $body, $owner)->assertCreated()->json();
    $yy = now('UTC')->format('y');
    $branchCode = Accounts::in($tenant, fn () => resolve(TenancyApi::class)->branches()[0]->code);
    expect($first['studentCode'])->toBe($yy.mb_strtoupper(preg_replace('/[^\p{L}\p{N}]/u', '', $branchCode)).'00001')
        ->and($first['nationalIdMasked'])->toBe('**********0123')
        ->and($first['status'])->toBe('ACTIVE')
        ->and($first['userId'])->not->toBeNull();
    $second = People::createStudent($s, 'ثاني');
    expect($this->getJson("/api/v1/students/{$second}", $owner)->json('studentCode'))->toEndWith('00002');

    // The same national ID (any digit form) is a duplicate; malformed ones are refused.
    $this->postJson('/api/v1/students', [...$body, 'nationalId' => '31803040100123'], $owner)->assertStatus(409)->assertJsonPath('code', 'duplicate-national-id');
    $this->postJson('/api/v1/students', [...$body, 'nationalId' => '41803040100123'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-national-id');
    $this->postJson('/api/v1/students', [...$body, 'nationalId' => null, 'birthDate' => '2030-01-01'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-birth-date');
    $this->postJson('/api/v1/students', [...$body, 'gender' => 'X'], $owner)->assertStatus(400);

    $row = Accounts::in($tenant, fn (): Student => Student::query()->findOrFail($first['id']));
    $enc = resolve(FieldEncryptor::class);
    expect($row->national_id_enc)->not->toContain('0123')
        ->and($enc->decrypt($row->national_id_enc))->toBe('31803040100123')
        ->and($row->national_id_hash)->toBe(hash_hmac('sha256', '31803040100123', hash_hmac('sha256', 'national-id', base64_decode((string) env('TAALLAM_FIELD_KEY'), true), true)))
        ->and($row->search_words)->toBe(ArabicNormalizer::words("أحمد الطالب Ahmed Student {$first['studentCode']}"));

    // Renaming refreshes the search words; a stale If-Match is refused.
    $this->putJson("/api/v1/students/{$first['id']}", [...$body, 'fullName' => ['ar' => 'محمود']], $owner + ['If-Match' => '"'.$first['version'].'"'])->assertOk();
    $this->putJson("/api/v1/students/{$first['id']}", [...$body, 'fullName' => ['ar' => 'محمود']], $owner + ['If-Match' => '"'.$first['version'].'"'])->assertStatus(412);
    expect(Accounts::in($tenant, fn (): ?string => Student::query()->findOrFail($first['id'])->search_words))->toBe(ArabicNormalizer::words("محمود  {$first['studentCode']}"));
    $this->putJson("/api/v1/students/{$first['id']}", [...$body, 'branchId' => $s->yearId], $owner)->assertStatus(422)->assertJsonPath('code', 'branch-immutable');

    // List search by name or code, and guardians: created once per phone, searchable.
    expect(array_column($this->getJson('/api/v1/students?q='.urlencode('محمو'), $owner)->assertOk()->json('items'), 'id'))->toBe([$first['id']])
        ->and($this->getJson('/api/v1/students?q='.strtolower($first['studentCode']), $owner)->json('items.0.id'))->toBe($first['id'])
        ->and($this->getJson('/api/v1/students?limit=1', $owner)->json('nextCursor'))->not->toBeNull();
    $g = $this->postJson('/api/v1/guardians', ['fullName' => ['ar' => 'سارة'], 'phone' => '01111222333', 'email' => 'Sara@Example.com'], $owner)->assertCreated()->json();
    expect($g)->toBe(['id' => $g['id'], 'fullName' => ['ar' => 'سارة', 'en' => null], 'phone' => '+201111222333', 'email' => 'sara@example.com', 'nationalId' => null, 'occupation' => null, 'userId' => null]);
    $this->postJson('/api/v1/guardians', ['fullName' => ['ar' => 'سارة'], 'phone' => '+201111222333'], $owner)->assertStatus(409)->assertJsonPath('code', 'duplicate-phone');
    $this->postJson('/api/v1/guardians', ['fullName' => ['ar' => 'x'], 'phone' => '123'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-phone');
    expect($this->getJson('/api/v1/guardians?q=سارة', $owner)->assertOk()->json('items.0.id'))->toBe($g['id'])
        ->and(Accounts::in($tenant, fn (): ?string => Guardian::query()->findOrFail($g['id'])->search_words))->toBe(ArabicNormalizer::words('سارة '));
});

it('keeps enrolment history through lifecycle changes', function (): void {
    [$owner] = peopleOwner('people-epsilon', '+201000005005');
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $st = People::createStudent($s, 'طالب منقول');
    People::enroll($s, $st, 'G1-A', '2026-09-01');
    // A second open enrolment is refused.
    $this->postJson("/api/v1/students/{$st}/enrollments", ['academicYearId' => $s->yearId, 'classSectionId' => $s->classes['G1-B'], 'enrolledOn' => '2026-10-01'], $owner)
        ->assertStatus(409)->assertJsonPath('code', 'already-enrolled');
    expect(collect($this->getJson("/api/v1/classes?academicYearId={$s->yearId}", $owner)->json())->firstWhere('code', 'G1-A')['enrolledCount'])->toBe(1);

    $this->postJson("/api/v1/students/{$st}/lifecycle", ['action' => 'TRANSFER_CLASS', 'effectiveOn' => '2026-11-01', 'targetClassId' => $s->classes['G1-B']], $owner)->assertOk();
    expect(array_column($this->getJson("/api/v1/classes/{$s->classes['G1-A']}/students?asOf=2026-10-15", $owner)->assertOk()->json(), 'id'))->toBe([$st])
        ->and(array_column($this->getJson("/api/v1/classes/{$s->classes['G1-B']}/students?asOf=2026-11-15", $owner)->assertOk()->json(), 'id'))->toBe([$st])
        ->and($this->getJson("/api/v1/classes/{$s->classes['G1-A']}/students?asOf=2026-11-15", $owner)->json())->toBe([]);

    $withdrawn = $this->postJson("/api/v1/students/{$st}/lifecycle", ['action' => 'WITHDRAW', 'effectiveOn' => '2026-12-01', 'reason' => 'انتقال سكن'], $owner)->assertOk()->json();
    expect($withdrawn['status'])->toBe('WITHDRAWN')->and($withdrawn['currentEnrollment'])->toBeNull();
    $history = $this->getJson("/api/v1/students/{$st}/enrollments", $owner)->assertOk()->json();
    expect(array_column($history, 'status'))->toBe(['WITHDRAWN', 'ENROLLED'])
        ->and($history[0]['leftOn'])->toBe('2026-12-01')
        ->and($history[1]['leftOn'])->toBe('2026-10-31')
        ->and(array_keys($history[0]))->toBe(['id', 'academicYearId', 'classSectionId', 'status', 'enrolledOn', 'leftOn', 'reason']);
    $this->postJson("/api/v1/students/{$st}/lifecycle", ['action' => 'WITHDRAW', 'effectiveOn' => '2026-12-02'], $owner)->assertStatus(409)->assertJsonPath('code', 'student-inactive');
    $this->postJson("/api/v1/students/{$st}/lifecycle", ['action' => 'REACTIVATE', 'effectiveOn' => '2026-12-05', 'targetClassId' => $s->classes['G1-C']], $owner)
        ->assertOk()->assertJsonPath('status', 'ACTIVE')->assertJsonPath('currentEnrollment.classSectionId', $s->classes['G1-C']);
});

it('rolls a year over: preview, then promote, retain and graduate atomically', function (): void {
    [$owner] = peopleOwner('people-zeta', '+201000005006');
    $s = School::setup($owner, gradeCodes: ['G11', 'G12'], subjectCodes: ['MATH']);
    $a = People::createStudent($s, 'طالب الحادي عشر أ');
    People::enroll($s, $a, 'G11-B', '2026-09-01');
    $b = People::createStudent($s, 'طالب الحادي عشر ب');
    People::enroll($s, $b, 'G11-A', '2026-09-01');
    $c = People::createStudent($s, 'طالب الثاني عشر');
    People::enroll($s, $c, 'G12-C', '2026-09-01');
    $next = $this->postJson('/api/v1/academic-years', ['branchId' => $s->branchId, 'name' => ['ar' => '2027/2028'], 'startsOn' => '2027-09-01', 'endsOn' => '2028-06-30'], $owner)
        ->assertCreated()->json('id');
    $body = ['targetAcademicYearId' => $next, 'dryRun' => true, 'exceptions' => [['studentId' => $b, 'action' => 'RETAIN']]];

    $preview = $this->postJson("/api/v1/academic-years/{$s->yearId}/rollover", $body, $owner)->assertStatus(202)->json('id');
    $report = $this->getJson("/api/v1/jobs/{$preview}", $owner)->assertOk()->json('result');
    expect($report['counts']['PROMOTE'])->toBe(1)->and($report['counts']['RETAIN'])->toBe(1)->and($report['counts']['GRADUATE'])->toBe(1);
    $planned = collect($report['items'])->pluck('toClassCode', 'studentId');
    expect($planned[$a])->toBe('G12-B')->and($planned[$b])->toBe('G11-A')
        ->and($this->getJson("/api/v1/classes?academicYearId={$next}", $owner)->json())->toBe([]);

    $run = $this->postJson("/api/v1/academic-years/{$s->yearId}/rollover", [...$body, 'dryRun' => false], $owner)->assertStatus(202)->json('id');
    expect($this->getJson("/api/v1/jobs/{$run}", $owner)->json('status'))->toBe('SUCCEEDED');
    $years = collect($this->getJson('/api/v1/academic-years', $owner)->json())->pluck('status', 'id');
    expect($years[$next])->toBe('ACTIVE')->and($years[$s->yearId])->toBe('CLOSED');
    $newClasses = collect($this->getJson("/api/v1/classes?academicYearId={$next}", $owner)->json())->pluck('id', 'code');
    expect($newClasses)->toHaveCount(6)
        ->and($this->getJson("/api/v1/students/{$a}", $owner)->json('currentEnrollment.classSectionId'))->toBe($newClasses['G12-B'])
        ->and($this->getJson("/api/v1/students/{$b}", $owner)->json('currentEnrollment.classSectionId'))->toBe($newClasses['G11-A'])
        ->and($this->getJson("/api/v1/students/{$c}", $owner)->json('status'))->toBe('GRADUATED')
        ->and(array_column($this->getJson("/api/v1/students/{$a}/enrollments", $owner)->json(), 'status'))->toBe(['ENROLLED', 'PROMOTED']);
});
