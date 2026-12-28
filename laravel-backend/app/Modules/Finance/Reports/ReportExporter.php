<?php

declare(strict_types=1);

namespace App\Modules\Finance\Reports;

use App\Modules\Documents\Api\Html;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Finance\Gateways\Signatures;
use App\Platform\Sheets\Xlsx;

/**
 * TabularReport → XLSX (right-to-left sheet, money as decimal numbers) or PDF (A4 landscape, columns right to left)
 * (Kotlin `ReportExporter`). The PDF is an HTML table printed by the documents module instead of raster pages.
 *
 * @phpstan-import-type Report from FinanceReports
 */
final readonly class ReportExporter
{
    public function __construct(private DocumentsApi $documents) {}

    /** @param Report $report */
    public function xlsx(string $title, array $report, bool $english): string
    {
        $head = array_map(static fn (array $c): array => ['value' => $english ? $c['label']['en'] : $c['label']['ar'], 'style' => 'bold'], $report['columns']);
        $rows = [$head];
        $all = [...$report['rows'], $report['totals']];
        foreach ($all as $r => $data) {
            $total = $r === count($report['rows']);
            $rows[] = array_map(static function (array $c) use ($data, $total): array {
                $v = $data[$c['key']] ?? null;
                $value = match (true) {
                    $v === null => null,
                    $c['type'] === 'MONEY' && is_int($v) => $v / 100,
                    is_int($v), is_float($v) => $v,
                    default => is_scalar($v) ? (string) $v : null,
                };

                return $total && $value !== null ? ['value' => $value, 'style' => 'bold'] : ['value' => $value];
            }, $report['columns']);
        }

        return Xlsx::write([[
            'name' => mb_substr($title, 0, 31), 'rtl' => ! $english, 'widths' => array_fill(0, count($report['columns']), 18), 'rows' => $rows,
        ]]);
    }

    /** @param Report $report */
    public function pdf(string $title, array $report): string
    {
        $e = Html::esc(...);
        $cell = static function (array $c, array $row) use ($e): string {
            $v = $row[$c['key']] ?? null;

            return $e(match (true) {
                $v === null => '',
                $c['type'] === 'MONEY' && is_int($v) => Signatures::major($v),
                is_scalar($v) => (string) $v,
                default => '',
            });
        };
        $body = '<h1>'.$e($title).'</h1><table class="report"><thead><tr>'
            .implode('', array_map(static fn (array $c): string => '<th>'.$e($c['label']['ar']).'</th>', $report['columns'])).'</tr></thead><tbody>'
            .implode('', array_map(static fn (array $row): string => '<tr>'.implode('', array_map(static fn (array $c): string => '<td>'.$cell($c, $row).'</td>', $report['columns'])).'</tr>', $report['rows']))
            .'</tbody><tfoot><tr>'.implode('', array_map(static fn (array $c): string => '<td>'.$cell($c, $report['totals']).'</td>', $report['columns'])).'</tr></tfoot></table>';
        $css = 'h1 { font-size: 18pt; margin: 0 0 4mm; } .report { width: 100%; border-collapse: collapse; font-size: 10pt; }'
            .' .report th { border-bottom: 1px solid #000; text-align: right; } .report td { padding: 1mm 1.5mm; border-bottom: 0.2mm solid #ccc; }'
            .' .report tfoot td { font-weight: 700; border-top: 1px solid #000; } thead { display: table-header-group; } tr { page-break-inside: avoid; }';

        return $this->documents->renderPdf($this->documents->page($title, 'ar', $body, $css, true, true));
    }
}
