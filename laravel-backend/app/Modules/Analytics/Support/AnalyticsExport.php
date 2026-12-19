<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Support;

use App\Modules\Documents\Api\Html;
use App\Modules\Documents\DocumentsApi;
use App\Platform\Sheets\Xlsx;

/** One table of an analytics view as a workbook or a printed page (Kotlin `AnalyticsExport`). */
final readonly class AnalyticsExport
{
    public function __construct(private DocumentsApi $documents) {}

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     */
    public function xlsx(string $title, array $headers, array $rows, bool $english): string
    {
        $name = mb_substr(trim((string) preg_replace('/[\\\\\/?*\[\]:]/u', ' ', $title)), 0, 31);

        return Xlsx::write([[
            'name' => $name === '' ? 'Sheet' : $name, 'rtl' => ! $english, 'widths' => array_fill(0, count($headers), 22),
            'rows' => [
                array_map(static fn (string $h): array => ['value' => $h, 'style' => 'bold'], $headers),
                ...array_map(static fn (array $r): array => array_map(static fn (string|int|float|null $v): array => ['value' => $v], $r), $rows),
            ],
        ]]);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     */
    public function pdf(string $title, array $headers, array $rows, bool $english): string
    {
        $e = Html::esc(...);
        $body = '<h1>'.$e($title).'</h1><table><thead><tr>'.implode('', array_map(static fn (string $h): string => '<th>'.$e($h).'</th>', $headers)).'</tr></thead><tbody>'
            .implode('', array_map(static fn (array $r): string => '<tr>'.implode('', array_map(static fn (string|int|float|null $v): string => '<td>'.$e($v === null ? '—' : (string) $v).'</td>', $r)).'</tr>', $rows))
            .'</tbody></table>';
        $css = 'table{width:100%;border-collapse:collapse;font-size:11pt}th,td{border:1px solid #999;padding:4px 6px;text-align:start}th{background:#eee}';

        return $this->documents->renderPdf($this->documents->page($title, $english ? 'en' : 'ar', $body, $css));
    }
}
