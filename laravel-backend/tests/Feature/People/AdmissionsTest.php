<?php

declare(strict_types=1);

use App\Modules\People\Models\Application;
use App\Platform\Crypto\FieldEncryptor;
use Tests\Support\Academic\School;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('moves an admission from application to enrolled student', function (): void {
    $tenant = Provisioning::provision('people-delta', '+201000005004');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'people-delta', '+201000005004', $this->otp)];
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $stages = collect($this->getJson('/api/v1/admissions/stages', $owner)->assertOk()->json());
    expect($stages->pluck('key')->all())->toBe(['application', 'interview', 'accepted', 'enrolled', 'rejected'])
        ->and($stages[0])->toBe(['id' => $stages[0]['id'], 'key' => 'application', 'name' => ['ar' => 'طلب جديد', 'en' => 'Application'], 'ordinal' => 1, 'terminal' => false]);
    $ids = $stages->pluck('id', 'key');
    $body = [
        'branchId' => $s->branchId, 'academicYearId' => $s->yearId, 'targetGradeNodeId' => $s->grades['G1'],
        'applicant' => ['branchId' => $s->branchId, 'fullName' => ['ar' => 'متقدم جديد'], 'birthDate' => '2020-02-02', 'gender' => 'FEMALE', 'nationalId' => '32002020100023'],
        'guardian' => ['fullName' => ['ar' => 'ولية الأمر'], 'phone' => '01207007007'],
    ];
    $app = $this->postJson('/api/v1/admissions/applications', $body, $owner)->assertCreated()->json();
    expect($app['number'])->toMatch('/^APP-\d{2}-00001$/')
        ->and($app['status'])->toBe('OPEN')->and($app['stageId'])->toBe($ids['application'])
        ->and($app['applicant']['nationalId'])->toBeNull()
        ->and($app['guardian']['phone'])->toBe('+201207007007')
        ->and(array_keys($app))->toBe([
            'id', 'number', 'branchId', 'academicYearId', 'targetGradeNodeId', 'applicant', 'guardian', 'previousSchool', 'documentFileIds', 'stageId', 'status',
            'studentId', 'interviews', 'submittedAt',
        ]);
    // Stored encrypted, in the Kotlin (Jackson) JSON shape.
    $row = Accounts::in($tenant->id, fn (): Application => Application::query()->findOrFail($app['id']));
    expect($row->applicant_enc)->not->toContain('32002020100023')
        ->and(json_decode((string) resolve(FieldEncryptor::class)->decrypt($row->applicant_enc), true))->toBe([
            'branchId' => $s->branchId, 'fullName' => ['ar' => 'متقدم جديد', 'en' => null], 'birthDate' => '2020-02-02', 'gender' => 'FEMALE',
            'nationalId' => '32002020100023', 'nationality' => null, 'religion' => null, 'address' => null,
        ]);
    $this->postJson('/api/v1/admissions/applications', [...$body, 'applicant' => [...$body['applicant'], 'branchId' => $s->yearId]], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'branch-mismatch');

    $id = $app['id'];
    // Enrolling before acceptance is refused.
    $this->postJson("/api/v1/admissions/applications/{$id}/enroll", ['classSectionId' => $s->classes['G1-A']], $owner)->assertStatus(409)->assertJsonPath('code', 'not-accepted');

    $interviewer = $this->postJson('/api/v1/staff', ['branchId' => $s->branchId, 'fullName' => ['ar' => 'مسؤول القبول'], 'phone' => '+201000005104', 'jobTitle' => 'معلم'], $owner)
        ->assertCreated()->json('id');
    $at = now('UTC')->addDay()->startOfSecond();
    $interview = $this->postJson("/api/v1/admissions/applications/{$id}/interviews", ['at' => $at->toIso8601ZuluString(), 'interviewerId' => $interviewer], $owner)
        ->assertCreated()->json();
    expect($interview)->toBe(['id' => $interview['id'], 'at' => $at->format('Y-m-d\TH:i:s\Z'), 'interviewerId' => $interviewer, 'result' => 'PENDING', 'notes' => null]);
    $this->postJson("/api/v1/admissions/applications/{$id}/interviews", ['at' => now('UTC')->subDays(2)->toIso8601ZuluString(), 'interviewerId' => $interviewer], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'in-past');
    $this->postJson("/api/v1/admissions/applications/{$id}/transition", ['toStageId' => $ids['enrolled']], $owner)->assertStatus(422)->assertJsonPath('code', 'use-enroll');
    $accepted = $this->postJson("/api/v1/admissions/applications/{$id}/transition", ['toStageId' => $ids['accepted'], 'note' => 'ممتاز'], $owner)->assertOk()->json();
    expect($accepted['status'])->toBe('ACCEPTED')->and($accepted['interviews'])->toHaveCount(1);
    $this->postJson("/api/v1/admissions/applications/{$id}/enroll", ['classSectionId' => $s->classes['G1-B'].'x'], $owner)->assertStatus(400);

    $student = $this->postJson("/api/v1/admissions/applications/{$id}/enroll", ['classSectionId' => $s->classes['G1-A']], $owner)->assertOk()->json();
    expect($student['status'])->toBe('ACTIVE')
        ->and($student['currentEnrollment']['classSectionId'])->toBe($s->classes['G1-A'])
        ->and($student['guardians'][0]['guardian']['phone'])->toBe('+201207007007')
        ->and($student['guardians'][0]['relation'])->toBe('LEGAL_GUARDIAN')
        ->and($student['nationalIdMasked'])->toEndWith('0023');

    $list = $this->getJson("/api/v1/admissions/applications?stageId={$ids['enrolled']}", $owner)->assertOk()->json();
    expect($list['items'][0]['status'])->toBe('ENROLLED')->and($list['items'][0]['studentId'])->toBe($student['id'])->and($list['nextCursor'])->toBeNull();
    $this->postJson("/api/v1/admissions/applications/{$id}/transition", ['toStageId' => $ids['rejected']], $owner)->assertStatus(409)->assertJsonPath('code', 'application-closed');

    // A second application gets the next number; rejecting it closes it for interviews.
    $second = $this->postJson('/api/v1/admissions/applications', [...$body, 'applicant' => [...$body['applicant'], 'nationalId' => null]], $owner)->assertCreated()->json();
    expect($second['number'])->toEndWith('-00002');
    $this->postJson("/api/v1/admissions/applications/{$second['id']}/transition", ['toStageId' => $ids['rejected']], $owner)->assertOk()->assertJsonPath('status', 'REJECTED');
    $this->postJson("/api/v1/admissions/applications/{$second['id']}/interviews", ['at' => $at->toIso8601ZuluString(), 'interviewerId' => $interviewer], $owner)
        ->assertStatus(409);
    $page = $this->getJson('/api/v1/admissions/applications?limit=1', $owner)->assertOk()->json();
    expect($page['items'][0]['id'])->toBe($second['id'])->and($page['nextCursor'])->toBe($second['number'])
        ->and(array_column($this->getJson('/api/v1/admissions/applications?cursor='.$second['number'], $owner)->json('items'), 'id'))->toBe([$id]);
});
