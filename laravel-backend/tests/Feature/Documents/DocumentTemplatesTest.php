<?php

declare(strict_types=1);

use App\Modules\Documents\Engine\PdfEngine;
use Tests\Support\Documents\FakePdfEngine;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

/** Port of Kotlin DocumentTemplatesIT. */
beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array<string, string> */
function templatesOwner(string $code, string $phone): array
{
    $tenant = Provisioning::provision($code, $phone);

    return ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $phone, test()->otp)];
}

it('checks, versions and keeps templates per institution', function (): void {
    $owner = templatesOwner('templates', '+201000003501');
    $body = ['kind' => 'REPORT_CARD', 'locale' => 'ar', 'name' => 'شهادتنا', 'html' => '<p>{{studentName}}</p>{{{content}}}', 'css' => 'p { color: red }', 'isDefault' => true];
    $bad = fn (array $change): mixed => $this->postJson('/api/v1/document-templates', [...$body, ...$change], $owner)->json('code');
    expect($bad(['html' => '{{password}}']))->toBe('unknown-field')
        ->and($bad(['html' => '{{#results}}']))->toBe('invalid-template')
        ->and($bad(['css' => "@import 'https://evil.test/a.css';"]))->toBe('unsafe-css')
        ->and($bad(['kind' => 'BUBBLE_SHEET']))->toBe('template-unsupported')
        ->and($bad(['locale' => 'fr']))->toBe('invalid-language');
    $this->postJson('/api/v1/document-templates', [...$body, 'kind' => 'NOPE'], $owner)->assertStatus(400);

    $first = $this->postJson('/api/v1/document-templates', $body, $owner)->assertCreated()->json();
    expect($first['templateVersion'])->toBe(1)
        ->and($first)->toBe(['id' => $first['id'], 'kind' => 'REPORT_CARD', 'name' => 'شهادتنا', 'locale' => 'ar', 'html' => $body['html'], 'css' => 'p { color: red }', 'isDefault' => true, 'templateVersion' => 1]);
    // One default per kind and language.
    $this->postJson('/api/v1/document-templates', [...$body, 'name' => 'الثانية'], $owner)->assertCreated();
    $list = $this->getJson('/api/v1/document-templates?kind=REPORT_CARD', $owner)->assertOk()->json();
    expect(array_column(array_filter($list, fn (array $t): bool => $t['isDefault']), 'name'))->toBe(['الثانية']);
    $id = $first['id'];
    $this->putJson("/api/v1/document-templates/{$id}", $body, [...$owner, 'If-Match' => '"1"'])->assertStatus(412);
    expect($this->putJson("/api/v1/document-templates/{$id}", $body, [...$owner, 'If-Match' => '"2"'])->assertOk()->json('templateVersion'))->toBe(3)
        ->and(array_column($this->getJson('/api/v1/document-templates?kind=REPORT_CARD', $owner)->json(), 'isDefault'))->toBe([true, false]);
    $this->putJson("/api/v1/document-templates/{$id}", [...$body, 'locale' => 'en'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-template');

    $kinds = $this->getJson('/api/v1/document-templates/kinds', $owner)->assertOk()->json();
    expect($kinds)->toHaveCount(15)
        ->and(array_column(array_filter($kinds, fn (array $k): bool => ! $k['supported']), 'kind'))->toEqualCanonicalizing(['BUBBLE_SHEET', 'INVOICE', 'STATEMENT', 'PAYSLIP'])
        ->and(array_keys($kinds[0]))->toBe(['kind', 'label', 'supported', 'reason', 'fields', 'starters'])
        ->and($kinds[0]['fields'][0])->toBe(['key' => 'title', 'label' => ['ar' => 'عنوان الامتحان', 'en' => 'Exam title'], 'fields' => null]);
    expect($this->getJson('/api/v1/document-templates/kinds', $owner)->getContent())->toContain('"starters":{}');

    $stranger = templatesOwner('templates-other', '+201000003502');
    $this->getJson("/api/v1/document-templates/{$id}", $stranger)->assertNotFound();
    expect($this->getJson('/api/v1/document-templates', $stranger)->assertOk()->json())->toBe([]);
    $this->deleteJson("/api/v1/document-templates/{$id}", [], $owner)->assertNoContent();
    $this->getJson("/api/v1/document-templates/{$id}", $owner)->assertNotFound();
});

it('previews every starter through the renderer', function (): void {
    $owner = templatesOwner('tpl-preview', '+201000003504');
    $draft = ['kind' => 'CERTIFICATE', 'locale' => 'ar', 'html' => '<p>{{holderName}}</p>'];
    // Without an engine, printing is unavailable.
    app()->offsetUnset(PdfEngine::class);
    $this->postJson('/api/v1/document-templates/preview', $draft, $owner)->assertStatus(422)->assertJsonPath('code', 'renderer-unavailable');

    $fake = FakePdfEngine::install();
    $kinds = $this->getJson('/api/v1/document-templates/kinds', $owner)->assertOk()->json();
    foreach (array_filter($kinds, fn (array $k): bool => $k['supported']) as $k) {
        $s = $k['starters']['ar'];
        $response = $this->postJson('/api/v1/document-templates/preview', ['kind' => $k['kind'], 'locale' => 'ar', 'html' => $s['html'], 'css' => $s['css']], $owner)->assertOk();
        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($fake->last())->toStartWith('<!DOCTYPE html>')->toContain('dir="rtl"', 'tpl-preview', 'class="copy"')
            ->and(preg_replace('#<(script|style)>.*?</\\1>#s', '', $fake->last()))->not->toContain('{{');
    }
    $saved = $this->postJson('/api/v1/document-templates', [...$draft, 'html' => '<p>{{holderName}} — {{title}}</p>'], $owner)->assertCreated()->json('id');
    $this->postJson("/api/v1/document-templates/{$saved}/preview", ['holderName' => '<b>منى</b>', 'title' => ['not' => 'text'], 'qr' => 'x'], $owner)->assertOk();
    expect($fake->last())->toContain('&lt;b&gt;منى&lt;/b&gt; — شهادة تقدير');
});

it('prints every starter as a one-page PDF with Gotenberg', function (): void {
    $owner = templatesOwner('tpl-print', '+201000003503');
    $kinds = $this->getJson('/api/v1/document-templates/kinds', $owner)->assertOk()->json();
    foreach (array_filter($kinds, fn (array $k): bool => $k['supported']) as $k) {
        $s = $k['starters']['ar'];
        $pdf = $this->postJson('/api/v1/document-templates/preview', ['kind' => $k['kind'], 'locale' => 'ar', 'html' => $s['html'], 'css' => $s['css']], $owner)
            ->assertOk()->getContent();
        expect($pdf)->toStartWith('%PDF-')
            ->and(preg_match_all('#/Type\s*/Page[^s]#', (string) $pdf))->toBe(1, $k['kind']);
    }
})->skip(fn (): bool => trim((string) config('taallam.documents.gotenberg_url')) === '', 'needs Gotenberg (TAALLAM_DOCUMENTS_GOTENBERGURL); runs in CI');
