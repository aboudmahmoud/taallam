<?php

declare(strict_types=1);

namespace App\Modules\Documents\Api;

/** The page a module prints when the institution has no template of its own; its css also styles `{{{content}}}` inside a template. */
final readonly class BuiltInPage
{
    public function __construct(public string $body, public string $css = '', public bool $pageNumbers = true, public bool $landscape = false) {}
}
