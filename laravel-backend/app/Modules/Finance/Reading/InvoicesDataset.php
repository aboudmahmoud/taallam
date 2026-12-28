<?php

declare(strict_types=1);

namespace App\Modules\Finance\Reading;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;
use App\Platform\Tenancy\TenantDB;
use stdClass;

/** Invoices with what is paid and left (Kotlin `InvoicesDataset`). */
final readonly class InvoicesDataset implements Dataset
{
    public function __construct(private FinanceScope $scope, private FinanceNames $names, private TenancyApi $tenancy) {}

    public function key(): string
    {
        return 'invoices';
    }

    public function label(): array
    {
        return ['ar' => 'الفواتير', 'en' => 'Invoices'];
    }

    public function permission(): string
    {
        return 'finance:invoice:view';
    }

    public function dateField(): string
    {
        return 'issuedOn';
    }

    public function defaultDays(): int
    {
        return 365;
    }

    public function fields(): array
    {
        return [
            F::of('number', 'رقم الفاتورة', 'Invoice no.'), F::of('studentCode', 'كود الطالب', 'Student code'), F::of('student', 'الطالب', 'Student'),
            F::of('class', 'الفصل', 'Class'), F::of('branch', 'الفرع', 'Branch'), F::of('issuedOn', 'تاريخ الإصدار', 'Issued on', F::DATE),
            F::of('dueOn', 'تاريخ الاستحقاق', 'Due on', F::DATE), F::of('total', 'الإجمالي', 'Total', F::MONEY), F::of('discount', 'الخصم', 'Discount', F::MONEY),
            F::of('paid', 'المدفوع', 'Paid', F::MONEY), F::of('balance', 'المتبقي', 'Balance', F::MONEY),
            F::of('status', 'الحالة', 'Status', F::ENUM, F::codes(
                ['OPEN', 'مفتوحة', 'Open'], ['PARTIAL', 'مدفوعة جزئيًا', 'Partly paid'], ['PAID', 'مدفوعة', 'Paid'],
                ['OVERDUE', 'متأخرة', 'Overdue'], ['VOID', 'ملغاة', 'Void'])),
            F::of('source', 'المصدر', 'Source', F::ENUM, F::codes(
                ['ASSIGNMENT', 'مصروفات دراسية', 'Tuition plan'], ['AD_HOC', 'بند إضافي', 'Extra item'], ['LATE_FEE', 'غرامة تأخير', 'Late fee'],
                ['APPEAL', 'تظلم', 'Appeal'], ['TUTORING', 'حصص خاصة', 'Tutoring'])),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        $q = TenantDB::table('finance_invoice', 'x')->whereNull('x.deleted_at')->whereBetween('x.issued_on', [$query->from->toDateString(), $query->to->toDateString()]);
        if (! $this->scope->apply($q)) {
            return [];
        }
        $raw = $q->oldest('x.issued_on')->orderBy('x.number')->limit($query->maxRows + 1)->get()->all();
        $branches = [];
        foreach ($this->tenancy->branches() as $b) {
            $branches[$b->id] = $b->name;
        }
        $holders = $this->names->holders(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->student_id, $raw))));

        return array_values(array_map(static function (stdClass $r) use ($branches, $holders): array {
            [$total, $discount, $paid] = [(int) $r->total_minor, (int) $r->discount_minor, (int) $r->paid_minor];
            $h = $holders[(string) $r->student_id];

            return [
                'number' => (string) $r->number, 'branch' => $branches[(string) $r->branch_id] ?? null, 'issuedOn' => substr((string) $r->issued_on, 0, 10),
                'dueOn' => substr((string) $r->due_on, 0, 10), 'total' => $total, 'discount' => $discount, 'paid' => $paid,
                'balance' => $r->status === 'VOID' ? 0 : $total - $discount - $paid, 'status' => $r->status, 'source' => $r->source,
                'studentCode' => $h['code'], 'student' => $h['name'], 'class' => $h['className'],
            ];
        }, $raw));
    }
}
