<?php

declare(strict_types=1);

namespace App\Modules\Documents\Templates;

use App\Modules\Documents\Api\Html;
use App\Modules\Documents\Api\TrustedHtml;
use App\Platform\Http\Problems\DomainProblem;
use DateTimeInterface;
use Illuminate\Support\Str;
use Stringable;

/**
 * The template language (Kotlin `TemplateEngine`): `{{field}}` puts a value in (always escaped), `{{#list}}…{{/list}}`
 * repeats for each row or shows the part when the value is set, `{{^field}}…{{/field}}` shows it when the value is
 * empty, and `{{{content}}}` places the part the system lays out itself. There is no logic and no way to call anything.
 *
 * Nodes are arrays: ['text', string], ['value', key] and ['section', key, inverted, body].
 *
 * @phpstan-type Node array{0: 'text', 1: string}|array{0: 'value', 1: string}|array{0: 'section', 1: string, 2: bool, 3: list<mixed>}
 */
final class TemplateEngine
{
    private const string TAG = '/\{\{\{\s*([\w.]+)\s*}}}|\{\{\s*([#^\/]?)\s*([\w.]+)\s*}}/';

    private const int MAX_OUTPUT = 5_000_000;

    /** @return list<Node> */
    public static function parse(string $template): array
    {
        /** @var list<array{0: array{0: string, 1: bool}|null, 1: list<Node>}> $stack */
        $stack = [[null, []]];
        $at = 0;
        preg_match_all(self::TAG, $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $m) {
            $start = $m[0][1];
            if ($start > $at) {
                $stack[count($stack) - 1][1][] = ['text', substr($template, $at, $start - $at)];
            }
            $at = $start + strlen($m[0][0]);
            $key = ($m[1][0] ?? '') !== '' ? $m[1][0] : ($m[3][0] ?? '');
            $op = $m[2][0] ?? '';
            if ($op === '#' || $op === '^') {
                if (count($stack) > 5) {
                    self::invalid('Sections are nested too deeply');
                }
                $stack[] = [[$key, $op === '^'], []];
            } elseif ($op === '/') {
                $top = array_pop($stack);
                $open = $top[0] ?? null;
                if ($open === null || $open[0] !== $key || $stack === []) {
                    self::invalid("{{/{$key}}} closes nothing");
                }
                $body = $top[1] ?? [];
                $stack[count($stack) - 1][1][] = ['section', $open[0], $open[1], $body];
            } else {
                $stack[count($stack) - 1][1][] = ['value', $key];
            }
        }
        if (count($stack) > 1) {
            self::invalid('{{#'.($stack[count($stack) - 1][0][0] ?? '').'}} is not closed');
        }
        $rest = substr($template, $at);
        if (str_contains($rest, '{{')) {
            self::invalid('A {{ is not closed');
        }
        $stack[0][1][] = ['text', $rest];

        return $stack[0][1];
    }

    /**
     * Every field the template names must exist for its kind; sections over a list bring the list's own fields into reach.
     *
     * @param  list<Node>  $nodes
     * @param  list<TemplateField>  $fields
     */
    public static function check(array $nodes, array $fields): void
    {
        foreach ($nodes as $n) {
            if ($n[0] === 'value') {
                $known = array_filter($fields, static fn (TemplateField $f): bool => $f->key === $n[1] && $f->fields === null);
                if ($known === []) {
                    self::unknown($n[1]);
                }
            } elseif ($n[0] === 'section') {
                $f = array_values(array_filter($fields, static fn (TemplateField $f): bool => $f->key === $n[1]))[0] ?? self::unknown($n[1]);
                /** @var list<Node> $body */
                $body = $n[3];
                self::check($body, $n[2] ? $fields : [...$f->fields ?? [], ...$fields]);
            }
        }
    }

    /**
     * Fills a template and cleans the result. Cleaning comes after filling, so a value can never turn into markup; the
     * system's own markup is put in last, and only where the template has text.
     *
     * @param  list<Node>  $nodes
     * @param  array<string, mixed>  $data
     */
    public static function render(array $nodes, array $data): string
    {
        $slots = [];
        $out = self::fill($nodes, [$data], $slots);
        if (mb_strlen($out) > self::MAX_OUTPUT) {
            throw new DomainProblem('document-too-large', 'The filled template is too large');
        }

        return HtmlCleaner::clean($out, $slots);
    }

    /**
     * @param  list<Node>  $nodes
     * @param  list<array<array-key, mixed>>  $scopes
     * @param  array<string, string>  $slots
     */
    private static function fill(array $nodes, array $scopes, array &$slots): string
    {
        $lookup = static function (string $key) use ($scopes): mixed {
            foreach ($scopes as $scope) {
                if (array_key_exists($key, $scope)) {
                    return $scope[$key];
                }
            }

            return null;
        };
        $out = '';
        foreach ($nodes as $n) {
            if ($n[0] === 'text') {
                $out .= $n[1];
            } elseif ($n[0] === 'value') {
                $v = $lookup($n[1]);
                if ($v instanceof TrustedHtml) {
                    $marker = 'slot'.str_replace('-', '', (string) Str::uuid());
                    $slots[$marker] = $v->html;
                    $out .= $marker;
                } elseif ($v !== null) {
                    $out .= Html::esc(self::text($v));
                }
            } else {
                $v = $lookup($n[1]);
                $empty = $v === null || $v === false || $v === '' || $v === [];
                /** @var list<Node> $body */
                $body = $n[3];
                if ($n[2]) {
                    $out .= $empty ? self::fill($body, $scopes, $slots) : '';
                } elseif (! $empty && is_array($v) && array_is_list($v)) {
                    foreach ($v as $row) {
                        $out .= self::fill($body, is_array($row) ? [$row, ...$scopes] : $scopes, $slots);
                    }
                } elseif (! $empty) {
                    $out .= self::fill($body, $scopes, $slots);
                }
            }
        }

        return $out;
    }

    /** Kotlin `toString()` of the values modules pass: text, numbers, yes/no and dates. */
    private static function text(mixed $v): string
    {
        return match (true) {
            is_bool($v) => $v ? 'true' : 'false',
            is_string($v), is_int($v), is_float($v) => (string) $v,
            $v instanceof DateTimeInterface => $v->format('Y-m-d'),
            $v instanceof Stringable => (string) $v,
            default => '',
        };
    }

    private static function invalid(string $message): never
    {
        throw new DomainProblem('invalid-template', $message, ['field' => 'html']);
    }

    private static function unknown(string $key): never
    {
        throw new DomainProblem('unknown-field', "This document has no field named {$key}", ['field' => 'html', 'name' => $key]);
    }
}
