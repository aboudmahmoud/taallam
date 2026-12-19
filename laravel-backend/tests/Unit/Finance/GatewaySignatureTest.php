<?php

declare(strict_types=1);

/** Ports GatewaySignatureTest: Paymob HMAC-SHA512 field order and verification, Fawry V2 notification signature. */

use App\Modules\Finance\Gateways\FawryGateway;
use App\Modules\Finance\Gateways\PaymobGateway;
use App\Modules\Finance\Gateways\Signatures;

function paymobBody(bool $success = true, int $amount = 150_000, string $ref = 'abc123'): string
{
    $s = $success ? 'true' : 'false';

    return <<<JSON
        {"type":"TRANSACTION","obj":{"id":192036465,"pending":false,"amount_cents":{$amount},"success":{$s},"is_auth":false,"is_capture":false,
         "is_standalone_payment":true,"is_voided":false,"is_refunded":false,"is_3d_secure":true,"integration_id":4097558,"has_parent_transaction":false,
         "created_at":"2026-12-10T10:15:03.812345","currency":"EGP","error_occured":false,"owner":302852,
         "order":{"id":217503754,"merchant_order_id":"{$ref}"},"source_data":{"pan":"2346","type":"card","sub_type":"MasterCard"}}}
        JSON;
}

it('concatenates the documented paymob fields in key order', function (): void {
    $obj = Signatures::decode(paymobBody())['obj'];
    expect(PaymobGateway::concatenated($obj))->toBe(
        '150000'.'2026-12-10T10:15:03.812345'.'EGP'.'false'.'false'.'192036465'.'4097558'.'true'.'false'.'false'
        .'false'.'true'.'false'.'217503754'.'302852'.'false'.'2346'.'MasterCard'.'card'.'true',
    );
    $sorted = PaymobGateway::FIELDS;
    sort($sorted, SORT_STRING);
    expect(PaymobGateway::FIELDS)->toBe($sorted);
});

it('accepts paymob HMACs and rejects tampering', function (): void {
    $paymob = new PaymobGateway('http://unused', 'sk', 'pk', 'hmac-secret', ['CARD' => 1]);
    $body = paymobBody();
    $hmac = Signatures::hmacHex('sha512', 'hmac-secret', PaymobGateway::concatenated(Signatures::decode($body)['obj']));
    $n = $paymob->verify($body, ['hmac' => strtoupper($hmac)], []);
    expect($n?->merchantRef)->toBe('abc123')->and($n?->success)->toBeTrue()->and($n?->amountMinor)->toBe(150_000)->and($n?->eventKey)->toBe('192036465:true')
        ->and($paymob->verify(paymobBody(amount: 1), ['hmac' => $hmac], []))->toBeNull()
        ->and($paymob->verify($body, [], []))->toBeNull()
        ->and($paymob->verify('not json', ['hmac' => $hmac], []))->toBeNull();
});

it('verifies the fawry V2 notification signature', function (): void {
    $fawry = new FawryGateway('http://unused', 'MERCH', 'secure-key');
    $fields = '9990001'.'abc123'.'1500.00'.'1500.00'.'PAID'.'PAYATFAWRY'.'77788';
    $sig = Signatures::sha256Hex($fields.'secure-key');
    $body = '{"requestId":"r1","fawryRefNumber":"9990001","merchantRefNumber":"abc123","paymentAmount":1500.0,"orderAmount":1500,'
        .'"orderStatus":"PAID","paymentMethod":"PAYATFAWRY","paymentRefrenceNumber":"77788","messageSignature":"'.$sig.'"}';
    $n = $fawry->verify($body, [], []);
    expect($n?->success)->toBeTrue()->and($n?->amountMinor)->toBe(150_000)->and($n?->merchantRef)->toBe('abc123')
        ->and($fawry->verify(str_replace('1500.0,', '15.0,', $body), [], []))->toBeNull();
    $unpaid = str_replace([$sig, '"PAID"'], [Signatures::sha256Hex(str_replace('PAID', 'UNPAID', $fields).'secure-key'), '"UNPAID"'], $body);
    expect($fawry->verify($unpaid, [], [])?->pending)->toBeTrue();
});

it('formats minor units as major amounts', function (): void {
    expect(Signatures::major(150_000))->toBe('1500.00')->and(Signatures::major(5))->toBe('0.05')->and(Signatures::major(-1234))->toBe('-12.34');
});
