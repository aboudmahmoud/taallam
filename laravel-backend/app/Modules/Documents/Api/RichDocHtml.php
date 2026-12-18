<?php

declare(strict_types=1);

namespace App\Modules\Documents\Api;

use Closure;

/**
 * Turns a validated RichDoc (ADR-0016) into HTML for printing (Kotlin `RichDocHtml`). Only known node and mark types
 * produce markup; text is escaped; links become plain underlined text; images come from $images (file id → data URI)
 * and are dropped when missing. Equations become `.math` elements that the page typesets with KaTeX.
 */
final class RichDocHtml
{
    private const array MARK_TAGS = [
        'bold' => 'strong', 'italic' => 'em', 'underline' => 'u', 'strike' => 's', 'code' => 'code', 'link' => 'u',
        'subscript' => 'sub', 'superscript' => 'sup', 'highlight' => 'mark',
    ];

    /**
     * @param  array<mixed>|null  $doc
     * @param  (Closure(string): ?string)|null  $images
     */
    public static function render(?array $doc, ?Closure $images = null): string
    {
        if ($doc === null) {
            return '';
        }
        $images ??= static fn (string $id): ?string => null;
        $out = '';
        foreach (self::children($doc) as $b) {
            $out .= self::block($b, $images, 0);
        }

        return $out;
    }

    /**
     * Inline content only (for a one-line option): paragraphs are joined with spaces.
     *
     * @param  array<mixed>|null  $doc
     * @param  (Closure(string): ?string)|null  $images
     */
    public static function inline(?array $doc, ?Closure $images = null): string
    {
        if ($doc === null) {
            return '';
        }
        $images ??= static fn (string $id): ?string => null;
        $parts = [];
        foreach (self::children($doc) as $n) {
            if (! is_array($n)) {
                continue;
            }
            $parts[] = in_array($n['type'] ?? null, ['paragraph', 'heading'], true) ? self::inlines($n, $images) : self::block($n, $images, 0);
        }

        return implode(' ', $parts);
    }

    /** @return list<mixed> */
    private static function children(mixed $n): array
    {
        return is_array($n) && isset($n['content']) && is_array($n['content']) ? array_values($n['content']) : [];
    }

    /** @param Closure(string): ?string $images */
    private static function block(mixed $node, Closure $images, int $depth): string
    {
        if (! is_array($node) || $depth > 40) {
            return '';
        }
        $kids = fn (): string => implode('', array_map(fn (mixed $c): string => self::block($c, $images, $depth + 1), self::children($node)));

        return match ($node['type'] ?? null) {
            'paragraph' => '<p>'.self::inlines($node, $images).'</p>',
            'heading' => (function () use ($node, $images): string {
                $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
                $level = is_numeric($attrs['level'] ?? null) ? max(1, min(4, (int) $attrs['level'])) : 3;

                return '<h'.($level + 2).'>'.self::inlines($node, $images).'</h'.($level + 2).'>';
            })(),
            'bulletList' => '<ul>'.$kids().'</ul>',
            'orderedList' => '<ol>'.$kids().'</ol>',
            'listItem' => '<li>'.$kids().'</li>',
            'blockquote' => '<blockquote>'.$kids().'</blockquote>',
            'codeBlock' => '<pre dir="ltr">'.implode('', array_map(static fn (mixed $c): string => is_array($c) && is_string($c['text'] ?? null) ? Html::esc($c['text']) : '', self::children($node))).'</pre>',
            'horizontalRule' => '<hr>',
            'mathBlock' => '<div class="math display" dir="ltr" data-latex="'.Html::esc(self::latex($node)).'">'.Html::esc(self::latex($node)).'</div>',
            'image' => self::image($node, $images),
            'table' => '<table class="doc-table">'.$kids().'</table>',
            'tableRow' => '<tr>'.$kids().'</tr>',
            'tableCell' => '<td>'.$kids().'</td>',
            'tableHeader' => '<th>'.$kids().'</th>',
            default => $kids(),
        };
    }

    /**
     * @param  array<mixed>  $n
     * @param  Closure(string): ?string  $images
     */
    private static function inlines(array $n, Closure $images): string
    {
        $out = '';
        foreach (self::children($n) as $child) {
            if (! is_array($child)) {
                continue;
            }
            switch ($child['type'] ?? null) {
                case 'text':
                    $tags = [];
                    foreach (is_array($child['marks'] ?? null) ? $child['marks'] : [] as $m) {
                        $type = is_array($m) ? ($m['type'] ?? null) : null;
                        if (is_string($type) && isset(self::MARK_TAGS[$type])) {
                            $tags[] = self::MARK_TAGS[$type];
                        }
                    }
                    foreach ($tags as $t) {
                        $out .= '<'.$t.'>';
                    }
                    $out .= Html::esc(is_string($child['text'] ?? null) ? $child['text'] : null);
                    foreach (array_reverse($tags) as $t) {
                        $out .= '</'.$t.'>';
                    }
                    break;
                case 'hardBreak':
                    $out .= '<br>';
                    break;
                case 'mathInline':
                    $out .= '<span class="math" dir="ltr" data-latex="'.Html::esc(self::latex($child)).'">'.Html::esc(self::latex($child)).'</span>';
                    break;
                case 'image':
                    $out .= self::image($child, $images);
                    break;
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $n
     * @param  Closure(string): ?string  $images
     */
    private static function image(array $n, Closure $images): string
    {
        $attrs = is_array($n['attrs'] ?? null) ? $n['attrs'] : [];
        $id = $attrs['fileId'] ?? null;
        if (! is_string($id) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            return '';
        }
        $src = $images(strtolower($id));
        if ($src === null || ! str_starts_with($src, 'data:image/')) {
            return '';
        }

        return '<img class="doc-img" src="'.Html::esc($src).'" alt="'.Html::esc(is_string($attrs['alt'] ?? null) ? $attrs['alt'] : null).'">';
    }

    /** @param array<mixed> $n */
    private static function latex(array $n): string
    {
        $attrs = is_array($n['attrs'] ?? null) ? $n['attrs'] : [];

        return is_string($attrs['latex'] ?? null) ? $attrs['latex'] : '';
    }
}
