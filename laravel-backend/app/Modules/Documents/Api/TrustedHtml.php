<?php

declare(strict_types=1);

namespace App\Modules\Documents\Api;

/** Markup built by the system itself (escaped with {@see Html}), placed in a template as it is. */
final readonly class TrustedHtml
{
    public function __construct(public string $html) {}
}
