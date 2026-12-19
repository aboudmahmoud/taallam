<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

final readonly class PayerInfo
{
    public function __construct(public string $name, public ?string $phone, public ?string $email) {}
}
