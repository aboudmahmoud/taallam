<?php

declare(strict_types=1);

namespace App\Modules\Finance\Reading;

use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\Identity\IdentityApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use stdClass;

/** Posted payments, with what was refunded (Kotlin `PaymentsDataset`). */
final readonly class PaymentsDataset implements Dataset
{
    public function __construct(private FinanceScope $scope, private FinanceNames $names, private TenancyApi $tenancy, private IdentityApi $identity, private FinanceCalendar $calendar) {}

    public function key(): string
    {
        return 'payments';
    }

    public function label(): array
    {
        return ['ar' => 'التحصيلات', 'en' => 'Payments'];
    }

    public function permission(): string
    {
        return 'finance:payment:view';
    }

    public function dateField(): string
    {
        return 'paidOn';
    }

    public function defaultDays(): int
    {
        return 365;
    }

    public function fields(): array
    {
        return [
            F::of('receipt', 'رقم الإيصال', 'Receipt no.'), F::of('paidOn', 'تاريخ السداد', 'Paid on', F::DATE), F::of('studentCode', 'كود الطالب', 'Student code'),
            F::of('student', 'الطالب', 'Student'), F::of('class', 'الفصل', 'Class'), F::of('branch', 'الفرع', 'Branch'),
            F::of('method', 'طريقة السداد', 'Method', F::ENUM, F::codes(
                ['CASH', 'نقدي', 'Cash'], ['TRANSFER', 'تحويل بنكي', 'Bank transfer'], ['CARD', 'بطاقة', 'Card'], ['WALLET', 'محفظة إلكترونية', 'Wallet'],
                ['ONLINE', 'دفع إلكتروني', 'Online'], ['CHEQUE', 'شيك', 'Cheque'], ['KIOSK', 'فوري', 'Kiosk'])),
            F::of('amount', 'المبلغ', 'Amount', F::MONEY), F::of('refunded', 'المسترد', 'Refunded', F::MONEY), F::of('net', 'الصافي', 'Net', F::MONEY),
            F::of('status', 'الحالة', 'Status', F::ENUM, F::codes(
                ['POSTED', 'مسجلة', 'Posted'], ['PARTIALLY_REFUNDED', 'مستردة جزئيًا', 'Partly refunded'], ['REVERSED', 'ملغاة', 'Reversed'])),
            F::of('cashier', 'الكاشير', 'Cashier'), F::of('reference', 'المرجع', 'Reference'),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        $q = TenantDB::table('finance_payment', 'x')
            ->leftJoin('finance_receipt as r', static fn ($j) => $j->on('r.payment_id', '=', 'x.id')->on('r.tenant_id', '=', 'x.tenant_id')->whereNull('r.deleted_at'))
            ->whereNull('x.deleted_at')->where('x.posted_at', '>=', Instant::toDb($this->calendar->dayStart($query->from)))
            ->where('x.posted_at', '<', Instant::toDb($this->calendar->dayStart($query->to->addDay())))
            ->whereIn('x.status', ['POSTED', 'PARTIALLY_REFUNDED', 'REVERSED']);
        if (! $this->scope->apply($q)) {
            return [];
        }
        $raw = $q->oldest('x.posted_at')->orderBy('x.id')->limit($query->maxRows + 1)->get(['x.*', 'r.number as receipt_number'])->all();
        $branches = [];
        foreach ($this->tenancy->branches() as $b) {
            $branches[$b->id] = $b->name;
        }
        $holders = $this->names->holders(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->student_id, $raw))));
        $cashiers = [];
        foreach (array_unique(array_filter(array_map(static fn (stdClass $r): ?string => $r->cashier_id === null ? null : (string) $r->cashier_id, $raw))) as $c) {
            $cashiers[$c] = $this->identity->displayName($c);
        }

        return array_values(array_map(function (stdClass $r) use ($branches, $holders, $cashiers): array {
            $amount = (int) $r->amount_minor;
            $refunded = $r->status === 'REVERSED' ? $amount : (int) $r->refunded_minor;
            $h = $holders[(string) $r->student_id];

            return [
                'receipt' => $r->receipt_number, 'paidOn' => $this->calendar->localDate(CarbonImmutable::instance(Instant::fromDb((string) $r->posted_at)))->toDateString(),
                'branch' => $branches[(string) $r->branch_id] ?? null, 'method' => $r->method, 'amount' => $amount, 'refunded' => $refunded, 'net' => $amount - $refunded,
                'status' => $r->status, 'reference' => $r->reference, 'studentCode' => $h['code'], 'student' => $h['name'], 'class' => $h['className'],
                'cashier' => $r->cashier_id === null ? null : ($cashiers[(string) $r->cashier_id] ?? null),
            ];
        }, $raw));
    }
}
