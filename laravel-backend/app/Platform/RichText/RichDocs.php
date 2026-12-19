<?php

declare(strict_types=1);

namespace App\Platform\RichText;

use App\Platform\Http\Problems\DomainProblem;
use Illuminate\Support\Str;

/**
 * Rich documents are TipTap/ProseMirror JSON (R6.1), never HTML: clients render known node types only (Kotlin
 * `RichDocs`). This checks the tree against an allow-list, bounds its size and the LaTeX of math nodes, and keeps links
 * to http(s)/mailto.
 */
final class RichDocs
{
    private const array NODES = [
        'doc', 'paragraph', 'text', 'heading', 'bulletList', 'orderedList', 'listItem', 'blockquote', 'codeBlock', 'hardBreak',
        'horizontalRule', 'image', 'mathInline', 'mathBlock', 'table', 'tableRow', 'tableCell', 'tableHeader',
    ];

    private const array MARKS = ['bold', 'italic', 'underline', 'strike', 'code', 'link', 'subscript', 'superscript', 'highlight', 'textStyle'];

    private const int MAX_NODES = 20_000;

    private const int MAX_TEXT = 200_000;

    private const int MAX_LATEX = 4_000;

    /** @param array<string, mixed>|null $doc */
    public static function validate(?array $doc): void
    {
        if ($doc === null) {
            return;
        }
        if (($doc['type'] ?? null) !== 'doc') {
            throw new DomainProblem('invalid-document', 'The document root must be of type doc');
        }
        $nodes = 0;
        $text = 0;
        $walk = static function (mixed $node, int $depth) use (&$walk, &$nodes, &$text): void {
            if ($depth > 40) {
                throw new DomainProblem('invalid-document', 'The document is nested too deeply');
            }
            if (! is_array($node) || array_is_list($node) && $node !== []) {
                throw new DomainProblem('invalid-document', 'Every node must be an object');
            }
            if (++$nodes > self::MAX_NODES) {
                throw new DomainProblem('document-too-large', 'The document has too many parts');
            }
            $type = $node['type'] ?? null;
            if (! is_string($type) || ! in_array($type, self::NODES, true)) {
                throw new DomainProblem('invalid-document', "Unsupported node type '".(is_scalar($type) ? (string) $type : 'null')."'");
            }
            if (is_string($node['text'] ?? null)) {
                $text += mb_strlen($node['text']);
            }
            if ($text > self::MAX_TEXT) {
                throw new DomainProblem('document-too-large', 'The document has too much text');
            }
            $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : null;
            if ($type === 'mathInline' || $type === 'mathBlock') {
                $latex = $attrs['latex'] ?? null;
                if (! is_string($latex)) {
                    throw new DomainProblem('invalid-document', 'A math node needs attrs.latex');
                }
                if (mb_strlen($latex) > self::MAX_LATEX) {
                    throw new DomainProblem('invalid-document', 'An equation is too long');
                }
            }
            if ($type === 'image') {
                $fileId = $attrs['fileId'] ?? null;
                if (! is_string($fileId) || ! Str::isUuid($fileId)) {
                    throw new DomainProblem('invalid-document', 'An image must reference an uploaded file');
                }
            }
            if (is_array($node['marks'] ?? null)) {
                foreach ($node['marks'] as $mark) {
                    if (! is_array($mark)) {
                        throw new DomainProblem('invalid-document', 'Every mark must be an object');
                    }
                    $mt = $mark['type'] ?? null;
                    if (! is_string($mt) || ! in_array($mt, self::MARKS, true)) {
                        throw new DomainProblem('invalid-document', "Unsupported mark '".(is_scalar($mt) ? (string) $mt : 'null')."'");
                    }
                    if ($mt === 'link') {
                        $href = is_array($mark['attrs'] ?? null) ? ($mark['attrs']['href'] ?? null) : null;
                        $scheme = is_string($href) ? parse_url($href, PHP_URL_SCHEME) : null;
                        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https', 'mailto'], true)) {
                            throw new DomainProblem('invalid-document', 'Links must use http, https or mailto');
                        }
                    }
                }
            }
            if (is_array($node['content'] ?? null)) {
                foreach ($node['content'] as $child) {
                    $walk($child, $depth + 1);
                }
            }
        };
        $walk($doc, 0);
    }

    /**
     * Ids of the files embedded as images, in document order.
     *
     * @param  array<string, mixed>|null  $doc
     * @return list<string>
     */
    public static function fileIds(?array $doc): array
    {
        $out = [];
        $walk = static function (mixed $node) use (&$walk, &$out): void {
            if (! is_array($node)) {
                return;
            }
            if (($node['type'] ?? null) === 'image') {
                $id = is_array($node['attrs'] ?? null) ? ($node['attrs']['fileId'] ?? null) : null;
                if (is_string($id) && Str::isUuid($id)) {
                    $out[strtolower($id)] = true;
                }
            }
            if (is_array($node['content'] ?? null)) {
                foreach ($node['content'] as $child) {
                    $walk($child);
                }
            }
        };
        $walk($doc);

        return array_keys($out);
    }

    /** @param array<string, mixed>|null $doc */
    public static function plainText(?array $doc): string
    {
        $out = '';
        $walk = static function (mixed $node) use (&$walk, &$out): void {
            if (! is_array($node)) {
                return;
            }
            if (is_string($node['text'] ?? null)) {
                $out .= $node['text'].' ';
            }
            if (is_array($node['content'] ?? null)) {
                foreach ($node['content'] as $child) {
                    $walk($child);
                }
            }
        };
        $walk($doc);

        return $out;
    }
}
