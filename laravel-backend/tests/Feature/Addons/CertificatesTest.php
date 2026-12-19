<?php

declare(strict_types=1);

/* Port of CertificatesIT (AT-12.x): printed with a code anyone can check, until it is revoked. */

use Tests\Support\Addons\AddonSchool;
use Tests\Support\Documents\FakePdfEngine;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('issues certificates anyone can verify', function (): void {
    $a = AddonSchool::make('ad-cert', 1207, CapturingOtpSender::install(), 'certificates');
    $this->postJson('/api/v1/addons/certificates/templates', ['title' => AddonSchool::name('شهادة تقدير'), 'body' => 'بدون اسم'], $a->owner)
        ->assertStatus(422)->assertJsonPath('code', 'name-placeholder-required');
    $template = $this->postJson('/api/v1/addons/certificates/templates', [
        'title' => AddonSchool::name('شهادة تقدير', 'Certificate of merit'), 'body' => 'تشهد {{institution}} أن الطالبة {{name}} تفوقت في {{subject}}.', 'locale' => 'ar',
        'signatory' => 'مديرة المدرسة',
    ], $a->owner)->assertCreated()->json('id');
    $issue = fn () => $this->postJson('/api/v1/addons/certificates', ['templateId' => $template, 'recipientIds' => [$a->pupil, $a->other], 'fields' => ['subject' => '<b>العلوم</b>']], $a->owner);
    $issue()->assertStatus(422)->assertJsonPath('code', 'renderer-unavailable');
    $pdf = FakePdfEngine::install();
    $job = $issue()->assertStatus(202);
    $job->assertHeader('Location', '/api/v1/jobs/'.$job->json('id'));
    $done = $this->getJson('/api/v1/jobs/'.$job->json('id'), $a->owner)->assertOk();
    expect($done->json('status'))->toBe('SUCCEEDED', (string) json_encode($done->json()))->and($done->json('result.certificates'))->toHaveCount(2)
        ->and($pdf->printed[0])->toContain('&lt;b&gt;العلوم&lt;/b&gt;')->toContain('<b>ليلى أحمد</b>')->toContain('data:image/png;base64,');

    $mine = $this->getJson('/api/v1/addons/certificates', $a->parent)->assertOk()->json();
    expect($mine)->toHaveCount(1)->and($mine[0]['code'])->toStartWith('ad-cert-');
    $certificate = $mine[0]['code'];
    expect((string) json_encode($this->getJson("/api/v1/files/{$mine[0]['fileId']}", $a->parent)->assertOk()->json()))->toContain('certificate-');
    $others = $this->getJson("/api/v1/addons/certificates?holderId={$a->other}", $a->owner)->assertOk()->json();
    expect($others)->toHaveCount(1)->and($this->getJson("/api/v1/files/{$others[0]['fileId']}", $a->parent)->status())->toBeIn([403, 404]);

    $public = $this->getJson("/api/v1/public/certificates/{$certificate}")->assertOk()->json();
    expect($public['valid'])->toBeTrue()->and($public['holderName'])->toBe('ليلى أحمد')
        ->and(array_keys($public))->toEqualCanonicalizing(['valid', 'holderName', 'title', 'issuedOn', 'institution'])
        ->and($this->getJson('/api/v1/public/certificates/'.strtoupper($certificate))->assertOk()->json('valid'))->toBeTrue();
    expect($this->getJson("/api/v1/public/certificates/{$a->code}-AAAAAAAAAAAAAAAA")->assertOk()->getContent())->toBe('{"valid":false}')
        ->and($this->getJson('/api/v1/public/certificates/nobody')->assertOk()->json('valid'))->toBeFalse();
    $this->postJson("/api/v1/addons/certificates/{$mine[0]['id']}/revoke", ['reason' => 'خطأ في الاسم'], $a->owner)->assertOk()->assertJsonPath('revoked', true);
    expect($this->getJson("/api/v1/public/certificates/{$certificate}")->assertOk()->json('valid'))->toBeFalse();

    // Switched off, the add-on is gone but its certificates still verify as they are.
    AddonSchool::flags($a->tenantId, ['certificates' => false]);
    $this->getJson('/api/v1/addons/certificates', $a->owner)->assertNotFound();
    expect($this->getJson("/api/v1/public/certificates/{$others[0]['code']}")->assertOk()->json('valid'))->toBeTrue();

    // A changed template is a new one; the old one is retired.
    $new = $this->putJson("/api/v1/addons/certificates/templates/{$template}", ['title' => AddonSchool::name('شهادة'), 'body' => '{{ name }}'], $a->owner);
    $new->assertNotFound();
});
