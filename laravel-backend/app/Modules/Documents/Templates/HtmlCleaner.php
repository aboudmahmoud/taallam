<?php

declare(strict_types=1);

namespace App\Modules\Documents\Templates;

use DOMElement;
use DOMNode;
use DOMText;
use Masterminds\HTML5;

/**
 * Keeps layout markup and drops everything that could run, load or submit: pages are printed on the server (Kotlin
 * `HtmlCleaner`, a jsoup safelist). Elements outside the list are unwrapped (their text stays), except those whose
 * content is code or foreign markup, which go whole. Parsing follows HTML5 (masterminds/html5, as PHP 8.3 has no
 * `Dom\HTMLDocument`); whatever the parser builds, only the allowed elements and attributes of its tree are written out.
 */
final class HtmlCleaner
{
    private const array TAGS = [
        'div', 'span', 'p', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'b', 'strong', 'i', 'em', 'u', 's', 'small', 'sub', 'sup', 'mark', 'bdi', 'bdo', 'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'table', 'caption', 'colgroup', 'col', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'img', 'section', 'article', 'header', 'footer', 'main', 'figure', 'figcaption', 'blockquote',
    ];

    /** Dropped with everything inside them. */
    private const array DROP = ['script', 'style', 'template', 'iframe', 'frame', 'frameset', 'noscript', 'noembed', 'noframes', 'object', 'embed', 'svg', 'math', 'textarea', 'title', 'xmp', 'select', 'head'];

    private const array COMMON_ATTRS = ['class', 'style', 'dir', 'lang'];

    private const array TAG_ATTRS = [
        'td' => ['colspan', 'rowspan'], 'th' => ['colspan', 'rowspan'], 'col' => ['span'], 'ol' => ['start', 'type'], 'img' => ['src', 'alt', 'width', 'height'],
    ];

    private const string DATA_IMAGE = '/^data:image\/(png|jpeg|gif|webp|svg\+xml);base64,[A-Za-z0-9+\/=\s]+$/i';

    /** @param array<string, string> $slots marker → the system's own markup, put in after cleaning */
    public static function clean(string $html, array $slots = []): string
    {
        $html5 = new HTML5(['disable_html_ns' => false]);
        $fragment = $html5->loadHTMLFragment($html);
        self::children($fragment, $slots);
        $out = $html5->saveHTML($fragment);
        if ($slots === []) {
            return $out;
        }

        // One pass over the cleaned text: markup put in for one slot is never searched for another.
        return (string) preg_replace_callback('/slot[0-9a-f]{32}/', static fn (array $m): string => $slots[$m[0]] ?? $m[0], $out);
    }

    /** @param array<string, string> $slots */
    private static function children(DOMNode $parent, array $slots): void
    {
        $child = $parent->firstChild;
        while ($child !== null) {
            $next = $child->nextSibling;
            if ($child instanceof DOMElement) {
                self::element($child, $slots);
            } elseif (! $child instanceof DOMText) {
                $parent->removeChild($child); // comments, processing instructions
            }
            $child = $next;
        }
    }

    /** @param array<string, string> $slots */
    private static function element(DOMElement $e, array $slots): void
    {
        $tag = strtolower((string) $e->localName);
        if ($e->namespaceURI !== 'http://www.w3.org/1999/xhtml' || in_array($tag, self::DROP, true)) {
            $e->remove();

            return;
        }
        if (! in_array($tag, self::TAGS, true)) {
            self::children($e, $slots);
            $e->replaceWith(...iterator_to_array($e->childNodes));

            return;
        }
        $allowed = [...self::COMMON_ATTRS, ...self::TAG_ATTRS[$tag] ?? []];
        foreach (iterator_to_array($e->attributes) as $attr) {
            $name = strtolower($attr->name);
            $value = $attr->value;
            $keep = in_array($name, $allowed, true)
                && ! ($tag === 'img' && $name === 'src' && ! str_starts_with(strtolower(trim($value)), 'data:'))
                && ! ($name === 'style' && ! CssRules::safe($value))
                && array_filter(array_keys($slots), static fn (string $marker): bool => str_contains($value, $marker)) === [];
            if (! $keep) {
                $e->removeAttribute($attr->name);
            }
        }
        if ($tag === 'img' && preg_match(self::DATA_IMAGE, $e->getAttribute('src')) !== 1) {
            $e->remove();

            return;
        }
        self::children($e, $slots);
    }
}
