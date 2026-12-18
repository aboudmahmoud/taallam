<?php

declare(strict_types=1);

namespace App\Modules\Documents\Templates;

use JsonSerializable;

/** A field a template may use; $fields are the columns of a repeated part (contract `TemplateField`). */
final readonly class TemplateField implements JsonSerializable
{
    /**
     * @param  array{ar: string, en: string|null}  $label
     * @param  list<TemplateField>|null  $fields
     */
    public function __construct(public string $key, public array $label, public ?array $fields = null) {}

    /** @return array{key: string, label: array{ar: string, en: string|null}, fields: list<TemplateField>|null} */
    public function jsonSerialize(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'fields' => $this->fields];
    }
}
