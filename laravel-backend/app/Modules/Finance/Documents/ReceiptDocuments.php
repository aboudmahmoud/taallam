<?php

declare(strict_types=1);

namespace App\Modules\Finance\Documents;

use App\Modules\Documents\Api\BuiltInPage;
use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Api\DocumentTemplatesApi;
use App\Modules\Documents\Api\Html;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Finance\Gateways\Signatures;
use App\Modules\Finance\Models\FinanceSetting;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentAllocation;
use App\Modules\Finance\Models\Receipt;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\Identity\IdentityApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\BranchInfo;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Receipts as an A4 PDF and as an 80 mm thermal PNG (Kotlin `ReceiptDocuments`). Both layouts show the same facts,
 * resolved once by {@see content()}. The institution's own template is used when it has one.
 *
 * Deviation: Kotlin draws the built-in layouts with Java2D, so a receipt prints even without the PDF renderer. PHP
 * has no Arabic-shaping raster library here, so the built-in layouts are HTML pages printed by the documents module
 * (Gotenberg or Chromium) like every other document; without a renderer the answer is 422 `renderer-unavailable`.
 *
 * @phpstan-type ReceiptContent array{tenantName: string, branchName: string, number: string, offline: bool, issuedAt: string, studentName: string, studentCode: string, amount: string, method: string, reference: ?string, lines: list<array{0: string, 1: string}>, cashier: ?string, status: string, footer: ?string}
 */
final readonly class ReceiptDocuments
{
    /** 72 mm printable at 203 dpi. */
    public const int THERMAL_WIDTH = 576;

    public function __construct(
        private PeopleApi $people,
        private IdentityApi $identity,
        private TenancyApi $tenancy,
        private FinanceAccess $access,
        private FinanceCalendar $calendar,
        private DocumentsApi $documents,
        private DocumentTemplatesApi $templates,
        private TenantContext $context,
    ) {}

    /** @return ReceiptContent */
    public function content(string $receiptId): array
    {
        $r = Receipt::query()->find($receiptId) ?? throw new NotFoundProblem('Receipt', $receiptId);
        $p = Payment::query()->findOrFail($r->payment_id);
        if (! $this->access->visible($p->student_id, $p->branch_id)) {
            throw new NotFoundProblem('Receipt', $receiptId);
        }
        $tenant = $this->tenancy->tenantInfo($this->context->require()->requireTenant());
        $branch = array_values(array_filter($this->tenancy->branches(), static fn (BranchInfo $b): bool => $b->id === $p->branch_id))[0] ?? null;
        $student = $this->people->studentSummaries([$p->student_id])[0] ?? null;
        $allocs = PaymentAllocation::query()->where('payment_id', $p->id)->oldest()->orderBy('id')->get()->all();
        $numbers = $allocs === [] ? [] : Invoice::query()->whereIn('id', array_map(static fn (PaymentAllocation $a): string => $a->invoice_id, $allocs))->pluck('number', 'id')->all();
        $unallocated = $p->amount_minor - array_sum(array_map(static fn (PaymentAllocation $a): int => $a->amount_minor, $allocs));
        $lines = array_map(static fn (PaymentAllocation $a): array => [(string) ($numbers[$a->invoice_id] ?? '-'), Signatures::major($a->amount_minor)], $allocs);
        if ($unallocated > 0) {
            $lines[] = ['رصيد دائن', Signatures::major($unallocated)];
        }

        return [
            'tenantName' => (string) ($tenant?->name['ar'] ?? ''), 'branchName' => (string) ($branch?->name['ar'] ?? ''), 'number' => $r->number, 'offline' => $r->offline,
            'issuedAt' => ($p->posted_at ?? $p->collected_at)->setTimezone($this->calendar->zone())->format('Y-m-d H:i'),
            'studentName' => $student !== null ? (string) ($student->fullName['ar'] ?? '') : ($this->access->external($p->student_id)->displayName ?? ''),
            'studentCode' => $student->studentCode ?? '', 'amount' => Signatures::major($p->amount_minor).' '.$p->currency, 'method' => self::methodLabel($p->method),
            'reference' => $p->reference, 'lines' => array_values($lines), 'cashier' => $p->cashier_id === null ? null : $this->identity->displayName($p->cashier_id),
            'status' => $p->status, 'footer' => FinanceSetting::query()->oldest()->first()?->receipt_footer,
        ];
    }

    /** @param ReceiptContent $c */
    public function a4(array $c): string
    {
        $template = $this->fromTemplate(DocumentKind::ReceiptA4, $c);
        if ($template !== null) {
            return $this->documents->renderPdf($template);
        }

        return $this->documents->renderPdf($this->documents->page($c['number'], 'ar', $this->a4Body($c), self::A4_CSS, false));
    }

    /** @param ReceiptContent $c */
    public function thermal(array $c): string
    {
        $height = self::thermalHeight($c);
        $html = $this->fromTemplate(DocumentKind::Receipt80mm, $c)
            ?? $this->documents->page($c['number'], 'ar', $this->thermalBody($c), self::thermalCss($height), false);

        return $this->documents->renderPng($html, self::THERMAL_WIDTH, $height);
    }

    /**
     * The institution's layout filled with the receipt, or null without one (or when it fails to build: the cash desk
     * still hands out the built-in receipt).
     *
     * @param  ReceiptContent  $c
     */
    private function fromTemplate(DocumentKind $kind, array $c): ?string
    {
        if (! $this->documents->available() || ! $this->templates->hasTemplate($kind, 'ar')) {
            return null;
        }
        $fields = [
            'branch' => $c['branchName'], 'number' => $c['number'], 'issuedAt' => $c['issuedAt'], 'studentName' => $c['studentName'], 'studentCode' => $c['studentCode'],
            'amount' => $c['amount'], 'method' => $c['method'], 'reference' => $c['reference'], 'cashier' => $c['cashier'],
            'statusNote' => $c['status'] !== 'POSTED' ? self::statusLabel($c['status']) : null, 'offline' => $c['offline'], 'footer' => $c['footer'],
            'lines' => array_map(static fn (array $l): array => ['invoice' => $l[0], 'lineAmount' => $l[1]], $c['lines']),
        ];
        try {
            return $this->templates->page($kind, $c['number'], 'ar', new BuiltInPage(''), [$fields]);
        } catch (Throwable $e) {
            Log::warning('Receipt template not printed, using the built-in receipt: '.$e->getMessage());

            return null;
        }
    }

    private const string A4_CSS = '.head { display: flex; justify-content: space-between; border-bottom: 1px solid #000; padding-bottom: 6mm; margin-bottom: 8mm; }'
        .' .tenant { font-size: 20pt; font-weight: 700; } .branch { font-size: 13pt; } .title { font-size: 18pt; font-weight: 700; text-align: left; }'
        .' .number { font-family: monospace; font-size: 13pt; font-weight: 700; text-align: left; direction: ltr; }'
        .' .facts td { padding: 2mm 0; font-size: 13pt; } .facts td.label { width: 45mm; }'
        .' .lines { width: 100%; border-collapse: collapse; margin-top: 8mm; font-size: 12.5pt; } .lines th { border-bottom: 1px solid #000; text-align: right; }'
        .' .lines th.amount, .lines td.amount { text-align: left; } .lines td { padding: 1.5mm 0; }'
        .' .status { color: #B00020; font-size: 20pt; font-weight: 700; text-align: center; margin-top: 12mm; } .offline { margin-top: 8mm; font-size: 10pt; }'
        .' .footer { position: fixed; bottom: 0; left: 0; right: 0; text-align: center; font-size: 10pt; }';

    /** @param ReceiptContent $c */
    private function a4Body(array $c): string
    {
        $e = Html::esc(...);
        $facts = array_filter([
            ['التاريخ', $c['issuedAt']], ['الطالب', "{$c['studentName']} ({$c['studentCode']})"], ['المبلغ', $c['amount']], ['طريقة السداد', $c['method']],
            $c['reference'] === null ? null : ['المرجع', $c['reference']], $c['cashier'] === null ? null : ['الكاشير', $c['cashier']],
        ]);

        return '<div class="head"><div><div class="tenant">'.$e($c['tenantName']).'</div><div class="branch">'.$e($c['branchName']).'</div></div>'
            .'<div><div class="title">إيصال استلام نقدية</div><div class="number">'.$e($c['number']).'</div></div></div>'
            .'<table class="facts">'.implode('', array_map(static fn (array $f): string => '<tr><td class="label">'.$e($f[0]).':</td><td>'.$e($f[1]).'</td></tr>', $facts)).'</table>'
            .'<table class="lines"><tr><th>الفاتورة</th><th class="amount">المبلغ</th></tr>'
            .implode('', array_map(static fn (array $l): string => '<tr><td>'.$e($l[0]).'</td><td class="amount">'.$e($l[1]).'</td></tr>', $c['lines'])).'</table>'
            .($c['status'] !== 'POSTED' ? '<div class="status">'.$e(self::statusLabel($c['status'])).'</div>' : '')
            .($c['offline'] ? '<div class="offline">صدر دون اتصال من دفتر إيصالات محجوز</div>' : '')
            .($c['footer'] === null ? '' : '<div class="footer">'.$e($c['footer']).'</div>');
    }

    /** @param ReceiptContent $c */
    private static function thermalHeight(array $c): int
    {
        return 520 + count($c['lines']) * 38 + ($c['footer'] !== null ? 60 : 0) + ($c['status'] !== 'POSTED' ? 60 : 0);
    }

    private static function thermalCss(int $height): string
    {
        $w = self::THERMAL_WIDTH;

        return "@page { size: {$w}px {$height}px; margin: 0; } html, body { width: {$w}px; font-size: 22px; line-height: 1.5; }"
            .' .roll { padding: 8px 12px; } .c { text-align: center; } .t { font-size: 30px; font-weight: 700; } .n { font-family: monospace; font-weight: 700; direction: ltr; }'
            .' .row { display: flex; justify-content: space-between; } .row .v { direction: ltr; text-align: left; max-width: 400px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }'
            .' hr { border: 0; border-top: 1px solid #000; margin: 6px 0; } .total { font-size: 30px; font-weight: 700; } .small { font-size: 20px; }';
    }

    /** @param ReceiptContent $c */
    private function thermalBody(array $c): string
    {
        $e = Html::esc(...);
        $row = static fn (string $l, string $v): string => '<div class="row"><span>'.$e($l).'</span><span class="v">'.$e($v).'</span></div>';
        $facts = array_filter([
            ['التاريخ', $c['issuedAt']], ['الطالب', $c['studentName']], ['الكود', $c['studentCode']], ['الطريقة', $c['method']],
            $c['reference'] === null ? null : ['المرجع', $c['reference']],
        ]);

        return '<div class="roll"><div class="c t">'.$e($c['tenantName']).'</div><div class="c">'.$e($c['branchName']).'</div>'
            .'<div class="c t">إيصال استلام</div><div class="c n">'.$e($c['number']).'</div><hr>'
            .implode('', array_map(static fn (array $f): string => $row($f[0], $f[1]), $facts)).'<hr>'
            .implode('', array_map(static fn (array $l): string => $row($l[0], $l[1]), $c['lines'])).'<hr>'
            .'<div class="total">'.$row('الإجمالي', $c['amount']).'</div>'
            .($c['status'] !== 'POSTED' ? '<div class="c t">'.$e(self::statusLabel($c['status'])).'</div>' : '')
            .($c['cashier'] === null ? '' : '<div class="c small">الكاشير: '.$e($c['cashier']).'</div>')
            .($c['footer'] === null ? '' : '<div class="c small">'.$e($c['footer']).'</div>')
            .'</div>';
    }

    private static function statusLabel(string $s): string
    {
        return match ($s) {
            'REVERSED' => 'ملغي',
            'PARTIALLY_REFUNDED' => 'مسترد جزئيًا',
            default => $s,
        };
    }

    private static function methodLabel(string $m): string
    {
        return match ($m) {
            'CASH' => 'نقدي', 'TRANSFER' => 'تحويل بنكي', 'CARD' => 'بطاقة', 'WALLET' => 'محفظة إلكترونية', 'ONLINE' => 'دفع إلكتروني', 'CHEQUE' => 'شيك', 'KIOSK' => 'فوري',
            default => $m,
        };
    }
}
