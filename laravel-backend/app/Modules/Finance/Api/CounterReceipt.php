<?php

declare(strict_types=1);

namespace App\Modules\Finance\Api;

/** The receipt of a counter sale (Kotlin `CounterReceipt`). */
final readonly class CounterReceipt
{
    public function __construct(public string $id, public string $number) {}
}
