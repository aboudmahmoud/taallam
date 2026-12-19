<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

/** The gateways this deployment has credentials for (Kotlin `PaymentGateways`), by key. */
final readonly class PaymentGateways
{
    /** @var array<string, PaymentGateway> */
    private array $byKey;

    /** @param iterable<PaymentGateway> $gateways */
    public function __construct(iterable $gateways)
    {
        $byKey = [];
        foreach ($gateways as $g) {
            $byKey[$g->key()] = $g;
        }
        ksort($byKey, SORT_STRING);
        $this->byKey = $byKey;
    }

    /**
     * Built from configuration: each gateway is enabled only when its credentials are set (environment in deployments).
     *
     * @param  iterable<PaymentGateway>  $extra  gateways other modules tag
     */
    public static function fromConfig(iterable $extra): self
    {
        $list = [];
        $paymob = (array) config('taallam.finance.paymob', []);
        $str = static fn (array $c, string $k): string => is_string($c[$k] ?? null) ? $c[$k] : '';
        $int = static fn (array $c, string $k): int => is_numeric($c[$k] ?? null) ? (int) $c[$k] : 0;
        if ($str($paymob, 'secret_key') !== '' && $str($paymob, 'hmac_secret') !== '') {
            $ids = [];
            if ($int($paymob, 'card_integration_id') > 0) {
                $ids['CARD'] = $int($paymob, 'card_integration_id');
            }
            if ($int($paymob, 'wallet_integration_id') > 0) {
                $ids['WALLET'] = $int($paymob, 'wallet_integration_id');
            }
            $list[] = new PaymobGateway($str($paymob, 'base_url'), $str($paymob, 'secret_key'), $str($paymob, 'public_key'), $str($paymob, 'hmac_secret'), $ids);
        }
        $fawry = (array) config('taallam.finance.fawry', []);
        if ($str($fawry, 'merchant_code') !== '' && $str($fawry, 'secure_key') !== '') {
            $list[] = new FawryGateway($str($fawry, 'base_url'), $str($fawry, 'merchant_code'), $str($fawry, 'secure_key'));
        }
        foreach ($extra as $g) {
            $list[] = $g;
        }

        return new self($list);
    }

    public function find(string $key): ?PaymentGateway
    {
        return $this->byKey[$key] ?? null;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->byKey);
    }

    /** @return list<PaymentGateway> */
    public function all(): array
    {
        return array_values($this->byKey);
    }
}
