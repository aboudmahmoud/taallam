<?php

declare(strict_types=1);

namespace App\Modules\Files\Storage;

use RuntimeException;

final class TooLarge extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Content exceeds the declared size');
    }
}
