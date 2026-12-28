<?php

declare(strict_types=1);

namespace App\Modules\Documents\Api;

/** HTML escaping for text placed in documents (Kotlin `Html.esc`). */
final class Html
{
    public static function esc(?string $s): string
    {
        return $s === null ? '' : strtr($s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
    }
}
