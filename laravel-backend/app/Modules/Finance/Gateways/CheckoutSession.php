<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

final readonly class CheckoutSession
{
    public function __construct(public ?string $redirectUrl, public ?string $referenceCode) {}
}
