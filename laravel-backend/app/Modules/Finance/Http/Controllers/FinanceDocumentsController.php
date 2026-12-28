<?php

declare(strict_types=1);

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Documents\ReceiptDocuments;
use App\Modules\Finance\Reports\FinanceReports;
use App\Modules\Finance\Reports\ReportExporter;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Printed receipts and finance reports (Kotlin `FinanceController.receipt` / `report`). */
final readonly class FinanceDocumentsController
{
    public function __construct(
        private ReceiptDocuments $receipts,
        private FinanceReports $reports,
        private ReportExporter $exporter,
        private TenantContext $context,
    ) {}

    public function receipt(Request $request, string $id): Response
    {
        $id = Binding::uuid($id);
        $layout = $request->query('layout');
        $layout = is_string($layout) ? $layout : 'A4';
        if (! in_array($layout, ['A4', 'THERMAL_80MM'], true)) {
            throw new DomainProblem('invalid-layout', "Unknown layout {$layout}");
        }
        $content = $this->receipts->content($id);

        return $layout === 'A4'
            ? self::file($this->receipts->a4($content), 'application/pdf', "{$content['number']}.pdf")
            : self::file($this->receipts->thermal($content), 'image/png', "{$content['number']}.png");
    }

    public function report(Request $request, string $report): Response
    {
        $groupBy = $request->query('groupBy');
        $format = $request->query('format');
        $format = is_string($format) ? $format : 'JSON';
        $data = $this->reports->build(
            $report, Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')), Binding::optionalUuid($request->query('branchId')),
            is_string($groupBy) ? $groupBy : null,
        );

        return match ($format) {
            'JSON' => response()->json($data),
            'XLSX' => self::file(
                $this->exporter->xlsx($report, $data, str_starts_with($this->context->require()->locale, 'en')),
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', "{$report}.xlsx",
            ),
            'PDF' => self::file($this->exporter->pdf($report, $data), 'application/pdf', "{$report}.pdf"),
            default => throw new DomainProblem('unsupported-format', "Format {$format} is not available for finance reports"),
        };
    }

    private static function file(string $bytes, string $type, string $name): Response
    {
        return response($bytes, 200, ['Content-Type' => $type, 'Content-Disposition' => "attachment; filename=\"{$name}\"", 'Cache-Control' => 'no-store']);
    }
}
