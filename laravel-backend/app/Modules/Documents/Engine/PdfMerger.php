<?php

declare(strict_types=1);

namespace App\Modules\Documents\Engine;

use App\Platform\Http\Problems\DomainProblem;

/**
 * Joins PDFs page by page without a PDF library (for the Chromium command-line engine; Gotenberg merges by itself).
 * Each document's objects are renumbered and kept as they are; a new page tree holds every document's own page tree,
 * so inherited page attributes still apply. Reads classic cross-reference tables (what Chromium writes) including
 * incremental updates; a document with a cross-reference stream is refused with `merge-unsupported`.
 */
final class PdfMerger
{
    /** @param list<string> $pdfs */
    public static function merge(array $pdfs): string
    {
        if ($pdfs === []) {
            throw new \InvalidArgumentException('Nothing to merge');
        }
        if (count($pdfs) === 1) {
            return $pdfs[0];
        }
        $objects = [];
        $roots = [];
        $next = 1;
        foreach ($pdfs as $pdf) {
            [$bodies, $pagesRoot] = self::read($pdf);
            $base = $next - 1;
            $max = 0;
            foreach ($bodies as $n => $body) {
                $objects[$n + $base] = self::shift($body, $base);
                $max = max($max, $n);
            }
            $roots[] = $pagesRoot + $base;
            $next += $max;
        }
        $treeId = $next;
        $catalogId = $next + 1;
        $count = 0;
        foreach ($roots as $r) {
            $count += self::count($objects[$r] ?? '');
            $objects[$r] = (string) preg_replace('/^\s*<</', "<< /Parent {$treeId} 0 R ", self::dropKey($objects[$r] ?? '<< >>', 'Parent'), 1);
        }
        $objects[$treeId] = '<< /Type /Pages /Kids ['.implode(' ', array_map(static fn (int $r): string => "{$r} 0 R", $roots))."] /Count {$count} >>";
        $objects[$catalogId] = "<< /Type /Catalog /Pages {$treeId} 0 R >>";
        ksort($objects);

        $out = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[$n] = strlen($out);
            $out .= "{$n} 0 obj\n{$body}\nendobj\n";
        }
        $size = $catalogId + 1;
        $xref = strlen($out);
        $out .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $out .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }

        return $out."trailer\n<< /Size {$size} /Root {$catalogId} 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /**
     * The document's objects (number → body between `obj` and `endobj`) and its page tree root.
     *
     * @return array{0: array<int, string>, 1: int}
     */
    private static function read(string $pdf): array
    {
        if (! str_starts_with($pdf, '%PDF-') || preg_match_all('/startxref\s+(\d+)/', $pdf, $m) < 1) {
            throw new DomainProblem('merge-unsupported', 'Not a PDF this server can merge');
        }
        $offsets = [];
        $root = null;
        $at = (int) end($m[1]);
        $seen = [];
        while ($at > 0 && ! isset($seen[$at])) {
            $seen[$at] = true;
            if (substr($pdf, $at, 4) !== 'xref') {
                throw new DomainProblem('merge-unsupported', 'PDFs with cross-reference streams cannot be merged here');
            }
            $trailerAt = strpos($pdf, 'trailer', $at);
            if ($trailerAt === false) {
                throw new DomainProblem('merge-unsupported', 'Not a PDF this server can merge');
            }
            $table = substr($pdf, $at + 4, $trailerAt - $at - 4);
            preg_match_all('/(\d+)\s+(\d+)\s*\r?\n((?:\s*\d{10}\s+\d{5}\s+[nf]\s*)+)/', $table, $sections, PREG_SET_ORDER);
            foreach ($sections as $sec) {
                $n = (int) $sec[1];
                preg_match_all('/(\d{10})\s+(\d{5})\s+([nf])/', $sec[3], $rows, PREG_SET_ORDER);
                foreach ($rows as $row) {
                    if ($row[3] === 'n' && ! isset($offsets[$n])) {
                        $offsets[$n] = (int) $row[1];
                    }
                    $n++;
                }
            }
            $trailer = substr($pdf, $trailerAt, 2000);
            if ($root === null && preg_match('/\/Root\s+(\d+)\s+\d+\s+R/', $trailer, $r) === 1) {
                $root = (int) $r[1];
            }
            $at = preg_match('/\/Prev\s+(\d+)/', $trailer, $p) === 1 ? (int) $p[1] : 0;
        }
        $bodies = [];
        foreach ($offsets as $n => $offset) {
            if (preg_match('/\G\s*(\d+)\s+(\d+)\s+obj\b/', $pdf, $h, 0, $offset) !== 1 || (int) $h[1] !== $n) {
                throw new DomainProblem('merge-unsupported', "Object {$n} is not where the PDF says");
            }
            $start = $offset + strlen($h[0]);
            $end = self::endOf($pdf, $start);
            $bodies[$n] = trim(substr($pdf, $start, $end - $start));
        }
        if ($root === null || ! isset($bodies[$root]) || preg_match('/\/Pages\s+(\d+)\s+\d+\s+R/', self::dict($bodies[$root]), $pg) !== 1) {
            throw new DomainProblem('merge-unsupported', 'The PDF has no page tree');
        }

        return [$bodies, (int) $pg[1]];
    }

    /** Where `endobj` closes the object starting at $start; a stream's length is skipped so its bytes are never searched. */
    private static function endOf(string $pdf, int $start): int
    {
        $streamAt = strpos($pdf, 'stream', $start);
        $endAt = strpos($pdf, 'endobj', $start);
        if ($endAt === false) {
            throw new DomainProblem('merge-unsupported', 'An object is not closed');
        }
        if ($streamAt !== false && $streamAt < $endAt && preg_match('/\/Length\s+(\d+)(\s+\d+\s+R)?/', substr($pdf, $start, $streamAt - $start), $l) === 1 && ! isset($l[2])) {
            $data = $streamAt + 6 + (substr($pdf, $streamAt + 6, 2) === "\r\n" ? 2 : 1);
            $after = strpos($pdf, 'endobj', $data + (int) $l[1]);

            return $after === false ? $endAt : $after;
        }
        if ($streamAt !== false && $streamAt < $endAt) {
            // An indirect length: the stream ends at the last `endstream` before its `endobj`.
            $close = strpos($pdf, 'endstream', $streamAt);
            $after = $close === false ? false : strpos($pdf, 'endobj', $close);

            return $after === false ? $endAt : $after;
        }

        return $endAt;
    }

    /** Adds $base to every indirect reference in the object's dictionary part (never inside stream bytes). */
    private static function shift(string $body, int $base): string
    {
        if ($base === 0) {
            return $body;
        }
        $split = preg_match('/\bstream\r?\n/', $body, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : strlen($body);
        $head = substr($body, 0, $split);
        $head = (string) preg_replace_callback('/(?<![\d.])(\d+)(\s+)(\d+)(\s+)R\b/', static fn (array $x): string => ((int) $x[1] + $base).$x[2].$x[3].$x[4].'R', $head);

        return $head.substr($body, $split);
    }

    private static function dict(string $body): string
    {
        return preg_match('/\bstream\r?\n/', $body, $m, PREG_OFFSET_CAPTURE) === 1 ? substr($body, 0, $m[0][1]) : $body;
    }

    private static function count(string $pages): int
    {
        return preg_match('/\/Count\s+(\d+)/', $pages, $m) === 1 ? (int) $m[1] : 0;
    }

    private static function dropKey(string $body, string $key): string
    {
        return (string) preg_replace('/\/'.$key.'\s+\d+\s+\d+\s+R/', '', $body, 1);
    }
}
