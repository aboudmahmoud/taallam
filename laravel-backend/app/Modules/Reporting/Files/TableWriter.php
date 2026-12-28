<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Files;

use App\Modules\Documents\Api\Html;
use App\Modules\Reporting\Engine\ReportEngine;
use App\Platform\Sheets\Xlsx;

/**
 * Writes a table as a spreadsheet, CSV or PDF page (Kotlin `TableWriter`). Money is minor units in the table and major
 * units in the files.
 *
 * @phpstan-import-type Table from ReportEngine
 */
final class TableWriter
{
    public const string CSS = 'h1{font-size:15pt;margin:0 0 2mm}.range{color:#555;margin:0 0 4mm}table{width:100%;border-collapse:collapse;font-size:9.5pt}'
        .'th,td{border:1px solid #999;padding:3px 5px;text-align:start}th{background:#eee}tr{break-inside:avoid}thead{display:table-header-group}.total td{font-weight:700;background:#f6f6f6}';

    /** @param  Table  $t */
    public static function csv(array $t, bool $english): string
    {
        $out = "\u{FEFF}"; // so that Excel reads Arabic as UTF-8
        $line = static function (array $cells) use (&$out): void {
            $out .= implode(',', array_map(static fn (string $c): string => strpbrk($c, ",\"\r\n") === false ? $c : '"'.str_replace('"', '""', $c).'"', $cells))."\r\n";
        };
        $line(array_map(static fn (array $c): string => self::safe(self::title($c, $english)), $t['columns']));
        foreach ($t['rows'] as $r) {
            $line(array_map(static function (array $c) use ($r): string {
                $v = $r[$c['key']] ?? null;

                return is_string($v) ? self::safe($v) : self::plain($v, $c['type']);
            }, $t['columns']));
        }

        return $out;
    }

    /** @param  Table  $t */
    public static function xlsx(string $title, array $t, bool $english): string
    {
        $name = trim(mb_substr((string) preg_replace('/[\\\\\/?*\[\]:]/u', ' ', $title), 0, 31));
        $rows = [array_map(static fn (array $c): array => ['value' => self::title($c, $english), 'style' => 'bold'], $t['columns'])];
        $write = static fn (array $data, bool $total): array => array_map(static function (array $c) use ($data, $total): array {
            $v = $data[$c['key']] ?? null;
            $value = match (true) {
                $v === null => null,
                $c['type'] === 'MONEY' && (is_int($v) || is_float($v)) => $v / 100,
                is_int($v) || is_float($v) => $v,
                default => is_scalar($v) ? (string) $v : null,
            };

            return $total && $value !== null ? ['value' => $value, 'style' => 'bold'] : ['value' => $value];
        }, $t['columns']);
        foreach ($t['rows'] as $r) {
            $rows[] = $write($r, false);
        }
        if (self::showTotals($t)) {
            $rows[] = $write($t['totals'], true);
        }

        return Xlsx::write([['name' => $name === '' ? 'Report' : $name, 'rtl' => ! $english, 'widths' => array_fill(0, count($t['columns']), 22), 'rows' => $rows]]);
    }

    /** @param  Table  $t */
    public static function html(string $title, array $t, bool $english): string
    {
        $s = '<h1>'.Html::esc($title).'</h1>';
        if ($t['from'] !== null) {
            $s .= '<p class="range"><span dir="ltr">'.$t['from'].' – '.$t['to'].'</span></p>';
        }
        $s .= '<table><thead><tr>';
        foreach ($t['columns'] as $c) {
            $s .= '<th>'.Html::esc(self::title($c, $english)).'</th>';
        }
        $s .= '</tr></thead><tbody>';
        $row = static function (array $r, string $css) use ($t, &$s): void {
            $s .= '<tr class="'.$css.'">';
            foreach ($t['columns'] as $c) {
                $s .= '<td><bdi>'.Html::esc(self::plain($r[$c['key']] ?? null, $c['type'])).'</bdi></td>';
            }
            $s .= '</tr>';
        };
        foreach ($t['rows'] as $r) {
            $row($r, '');
        }
        if (self::showTotals($t)) {
            $row($t['totals'], 'total');
        }

        return $s.'</tbody></table>';
    }

    /** @param  array{label: array{ar: string, en: string|null}}  $c */
    private static function title(array $c, bool $english): string
    {
        return $english ? ($c['label']['en'] ?? $c['label']['ar']) : $c['label']['ar'];
    }

    /** A spreadsheet runs a cell that starts like a formula, so such text gets a leading apostrophe. Phone numbers (+20…) stay as they are. */
    private static function safe(string $s): string
    {
        return $s !== '' && str_contains("=+-@\t\r", $s[0]) && preg_match('/^[+-]?[0-9. ]+$/', $s) !== 1 ? "'".$s : $s;
    }

    /** @param  Table  $t */
    private static function showTotals(array $t): bool
    {
        return $t['totals'] !== [] && count($t['rows']) > 1;
    }

    private static function plain(mixed $v, string $type): string
    {
        return match (true) {
            $v === null => '',
            $type === 'MONEY' && is_int($v) => ($v < 0 ? '-' : '').intdiv(abs($v), 100).'.'.str_pad((string) (abs($v) % 100), 2, '0', STR_PAD_LEFT),
            is_float($v) => rtrim(rtrim(number_format($v, 10, '.', ''), '0'), '.'),
            default => is_scalar($v) ? (string) $v : '',
        };
    }
}
