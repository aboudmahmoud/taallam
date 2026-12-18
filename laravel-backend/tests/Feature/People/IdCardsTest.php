<?php

declare(strict_types=1);

use App\Modules\People\IdCards\IdCardSigner;
use App\Modules\People\IdCards\QrImage;
use App\Platform\Crypto\FieldEncryptor;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Documents\FakePdfEngine;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    $this->pdf = FakePdfEngine::install();
});

/** @return list<list<bool>> the modules of a QR PNG written by QrImage, without its margin */
function qrModulesOf(string $png, int $count): array
{
    $pos = 8;
    $idat = '';
    $side = 0;
    while ($pos < strlen($png)) {
        $len = unpack('N', substr($png, $pos, 4))[1];
        $type = substr($png, $pos + 4, 4);
        $data = substr($png, $pos + 8, $len);
        if ($type === 'IHDR') {
            $side = unpack('N', $data)[1];
        } elseif ($type === 'IDAT') {
            $idat .= $data;
        }
        $pos += 12 + $len;
    }
    $raw = gzuncompress($idat);
    $stride = (int) ceil($side / 8) + 1;
    $scale = intdiv($side, $count + 2);
    $rows = [];
    for ($my = 0; $my < $count; $my++) {
        $y = ($my + 1) * $scale + intdiv($scale, 2);
        $row = [];
        for ($mx = 0; $mx < $count; $mx++) {
            $x = ($mx + 1) * $scale + intdiv($scale, 2);
            $byte = ord($raw[$y * $stride + 1 + intdiv($x, 8)]);
            $row[] = (($byte >> (7 - $x % 8)) & 1) === 0;
        }
        $rows[] = $row;
    }

    return $rows;
}

it('signs the id card QR and verifies it through the API', function (): void {
    $tenant = Provisioning::provision('people-gamma', '+201000005003');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'people-gamma', '+201000005003', $this->otp)];
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $st = People::createStudent($s, 'حامل البطاقة');
    People::enroll($s, $st, 'G1-A', '2026-09-01');

    $data = $this->getJson("/api/v1/students/{$st}/id-card", $owner)->assertOk()->json();
    expect(array_keys($data))->toBe(['studentId', 'studentCode', 'fullName', 'className', 'branchName', 'tenantName', 'photoUrl', 'qrPayload', 'issuedAt', 'validUntil'])
        ->and($data['qrPayload'])->toStartWith('TA1.')
        ->and($data['fullName'])->toBe(['ar' => 'حامل البطاقة', 'en' => null])
        ->and($data['validUntil'])->toBe('2027-06-30');
    // The claims are Jackson's `Claims(t, s, c, iat)`, signed with the key derived as "id-card".
    [, $body, $sig] = explode('.', $data['qrPayload']);
    $claims = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
    expect(array_keys($claims))->toBe(['t', 's', 'c', 'iat'])->and($claims['t'])->toBe($tenant->id)->and($claims['s'])->toBe($st)
        ->and(rtrim(strtr(base64_encode(hash_hmac('sha256', $body, resolve(FieldEncryptor::class)->derivedKey('id-card'), true)), '+/', '-_'), '='))->toBe($sig);

    // The PDF is a CR80 page whose QR code carries a payload signed when printed.
    $pdf = $this->get("/api/v1/students/{$st}/id-card?format=PDF", $owner)->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($pdf->headers->get('Content-Disposition'))->toBe("inline; filename=\"id-card-{$st}.pdf\"")
        ->and($this->pdf->last())->toContain('size: 85.6mm 54mm', 'حامل البطاقة', 'G1 A')->not->toContain('zoom');
    preg_match('#class="qr" src="data:image/png;base64,([^"]+)"#', $this->pdf->last(), $m);
    $png = base64_decode($m[1]);
    $printed = null;
    foreach ([-1, 0, 1] as $drift) { // the payload is signed at printing time, to the second
        $candidate = resolve(IdCardSigner::class)->sign($tenant->id, $st, $data['studentCode'], $claims['iat'] + $drift);
        $modules = QrImage::modules($candidate);
        if (qrModulesOf($png, count($modules)) === $modules) {
            $printed = $candidate;
        }
    }
    expect($printed)->not->toBeNull();

    // The image used by the mobile apps carries the same kind of payload, at the size of the Kotlin card.
    $image = $this->get("/api/v1/students/{$st}/id-card?format=png", $owner)->assertOk();
    expect($image->headers->get('Content-Type'))->toBe('image/png')
        ->and($image->getContent())->toStartWith("\x89PNG\r\n\x1a\n1011x638")
        ->and($this->pdf->last())->toContain('zoom: 3.125');
    $this->get("/api/v1/students/{$st}/id-card?format=DOCX", $owner)->assertStatus(422)->assertJsonPath('code', 'unsupported-format');

    $holder = $this->postJson('/api/v1/id-cards/verify', ['payload' => $printed], $owner)->assertOk()->json();
    expect($holder['id'])->toBe($st)->and($holder['className']['ar'])->toBe('G1 A');

    // Tampering breaks the signature; a card of another institution is rejected.
    $parts = explode('.', $data['qrPayload']);
    $forged = 'TA1.'.strrev($parts[1]).'.'.$parts[2];
    $this->postJson('/api/v1/id-cards/verify', ['payload' => $forged], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-card');
    $this->postJson('/api/v1/id-cards/verify', ['payload' => 'TA1.forged.sig'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-card');
    $this->postJson('/api/v1/id-cards/verify', ['payload' => 'XX'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-card');
    $other = Provisioning::provision('people-gamma2', '+201000005013');
    $stranger = ['Authorization' => 'Bearer '.Provisioning::otpToken($other->id, 'people-gamma2', '+201000005013', $this->otp)];
    $this->postJson('/api/v1/id-cards/verify', ['payload' => $data['qrPayload']], $stranger)->assertStatus(422);
});

it("prints the card in the institution's layout when it has one", function (): void {
    $tenant = Provisioning::provision('people-card', '+201000005023');
    // The card is printed in the reader's language; the institution's template is Arabic.
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'people-card', '+201000005023', $this->otp), 'Accept-Language' => 'ar'];
    $s = School::setup($owner, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $st = People::createStudent($s, 'أحمد سعيد');
    People::enroll($s, $st, 'G1-A', '2026-09-01');
    $card = $this->postJson('/api/v1/document-templates', [
        'kind' => 'ID_CARD', 'locale' => 'ar', 'html' => '<p>CARD {{studentCode}} {{className}}</p><img src="{{qr}}" style="width:20mm" alt="">', 'isDefault' => true,
    ], $owner)->assertCreated()->json('id');
    $this->get("/api/v1/students/{$st}/id-card?format=PDF", $owner)->assertOk();
    expect($this->pdf->last())->toContain('CARD ', 'G1 A', '<img src="data:image/png;base64,', 'size: 85.6mm 54mm');
    $this->get("/api/v1/students/{$st}/id-card?format=PDF", [...$owner, 'Accept-Language' => 'en'])->assertOk();
    expect($this->pdf->last())->not->toContain('CARD ')->toContain('lang="en"', 'Valid until 2027-06-30');
    $this->deleteJson("/api/v1/document-templates/{$card}", [], $owner)->assertNoContent();
    $this->get("/api/v1/students/{$st}/id-card?format=PDF", $owner)->assertOk();
    expect($this->pdf->last())->not->toContain('CARD ');
});
