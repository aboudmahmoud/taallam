<?php

declare(strict_types=1);

namespace App\Platform\Money;

use InvalidArgumentException;

final class CurrencyMismatch extends InvalidArgumentException
{
    public function __construct(CurrencyCode $a, CurrencyCode $b)
    {
        parent::__construct("Cannot combine {$a} and {$b} amounts");
    }
}
