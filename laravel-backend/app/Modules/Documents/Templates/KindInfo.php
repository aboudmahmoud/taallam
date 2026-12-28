<?php

declare(strict_types=1);

namespace App\Modules\Documents\Templates;

use Closure;

/** What a kind of document offers: its fields, example values for previews, and a layout to start from. */
final readonly class KindInfo
{
    /**
     * @param  array{ar: string, en: string|null}  $label
     * @param  list<TemplateField>  $fields
     * @param  Closure(bool): array<string, mixed>  $sample
     * @param  Closure(bool): string  $starterHtml
     * @param  string  $paperCss  size and margins of the paper, before the template's own CSS
     */
    public function __construct(
        public array $label,
        public array $fields,
        public Closure $sample,
        public Closure $starterHtml,
        public string $starterCss,
        public string $paperCss = '',
        public bool $pageNumbers = true,
        public bool $landscape = false,
    ) {}

    /** @return array<string, mixed> */
    public function sample(bool $ar): array
    {
        return ($this->sample)($ar);
    }

    public function starterHtml(bool $ar): string
    {
        return ($this->starterHtml)($ar);
    }
}
