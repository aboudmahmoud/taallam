<?php

declare(strict_types=1);

namespace App\Modules\Notification\Templates;

use App\Platform\Http\Problems\DomainProblem;

/**
 * `{{name}}` placeholders, filled from a flat map (keys may contain dots: `student.name`). Unknown names render empty, so
 * a template edited by a tenant never shows raw braces to parents (Kotlin `TemplateRenderer`).
 */
final class TemplateRenderer
{
    private const string PLACEHOLDER = '/\{\{\s*([A-Za-z0-9_.]+)\s*}}/';

    /** @param array<string, string> $variables */
    public static function render(string $template, array $variables): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER, static fn (array $m): string => $variables[$m[1]] ?? '', $template);
    }

    /** Rejects templates with broken braces before they are stored. */
    public static function validate(string $template): void
    {
        $stripped = (string) preg_replace(self::PLACEHOLDER, '', $template);
        if (str_contains($stripped, '{{') || str_contains($stripped, '}}')) {
            throw new DomainProblem('invalid-template', 'Placeholders look like {{student.name}}');
        }
    }
}
