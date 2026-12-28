<?php

declare(strict_types=1);

use App\Modules\Documents\Engine\PdfMerger;
use App\Platform\Http\Problems\DomainProblem;

/** A minimal PDF with one page per label, written as Chromium does: a classic xref table and a stream with a direct length. */
function tinyPdf(array $labels): string
{
    $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
    $kids = [];
    $n = 3;
    foreach ($labels as $label) {
        $content = "BT /F1 12 Tf 10 10 Td ({$label}) Tj ET";
        $objects[$n] = '<< /Type /Page /Parent 2 0 R /Contents '.($n + 1).' 0 R >>';
        $objects[$n + 1] = '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream";
        $kids[] = "{$n} 0 R";
        $n += 2;
    }
    $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($labels).' /MediaBox [0 0 595 842] >>';
    ksort($objects);
    $out = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $i => $body) {
        $offsets[$i] = strlen($out);
        $out .= "{$i} 0 obj\n{$body}\nendobj\n";
    }
    $xref = strlen($out);
    $out .= "xref\n0 {$n}\n0000000000 65535 f \n";
    for ($i = 1; $i < $n; $i++) {
        $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }

    return $out."trailer\n<< /Size {$n} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

/** Objects of a merged PDF by number, read back through its own xref table. */
function pdfObjects(string $pdf): array
{
    preg_match('/startxref\s+(\d+)/', $pdf, $m);
    $table = substr($pdf, (int) $m[1]);
    preg_match_all('/(\d{10}) 00000 n/', $table, $rows);
    $out = [];
    foreach ($rows[1] as $offset) {
        preg_match('/\G(\d+) 0 obj\n(.*?)\nendobj/s', $pdf, $o, 0, (int) $offset);
        $out[(int) $o[1]] = $o[2];
    }

    return $out;
}

it('joins the pages of several PDFs in order, keeping each page tree and its streams', function (): void {
    $merged = PdfMerger::merge([tinyPdf(['A1', 'A2']), tinyPdf(['B1']), tinyPdf(['C1', 'C2', 'C3'])]);
    $objects = pdfObjects($merged);
    preg_match('/trailer\s*<<.*?\/Root (\d+) 0 R/s', $merged, $root);
    preg_match('/\/Pages (\d+) 0 R/', $objects[(int) $root[1]], $tree);
    $top = $objects[(int) $tree[1]];

    expect($top)->toContain('/Count 6');
    preg_match_all('/(\d+) 0 R/', $top, $kids);
    $labels = [];
    foreach ($kids[1] as $kid) {
        expect($objects[(int) $kid])->toContain("/Parent {$tree[1]} 0 R")->toContain('/MediaBox');
        preg_match_all('/(\d+) 0 R/', (string) preg_replace('/\/Parent \d+ 0 R/', '', $objects[(int) $kid]), $pages);
        foreach ($pages[1] as $page) {
            preg_match('/\/Contents (\d+) 0 R/', $objects[(int) $page], $c);
            preg_match('/\((\w+)\) Tj/', $objects[(int) $c[1]], $text);
            $labels[] = $text[1];
        }
    }
    expect($labels)->toBe(['A1', 'A2', 'B1', 'C1', 'C2', 'C3']);
});

it('returns a single PDF unchanged and refuses cross-reference streams', function (): void {
    $one = tinyPdf(['X']);
    expect(PdfMerger::merge([$one]))->toBe($one)
        ->and(fn (): string => PdfMerger::merge([$one, "%PDF-1.5\n1 0 obj\n<< /Type /XRef >>\nendobj\nstartxref\n9\n%%EOF"]))->toThrow(DomainProblem::class);
});
