<?php

declare(strict_types=1);

namespace App\Modules\Support\Tickets;

use App\Modules\Support\SupportAccess;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField as F;
use App\Platform\Reporting\DatasetQuery;
use Carbon\CarbonImmutable;

/** Complaints, suggestions and requests with how long they took (Kotlin `TicketsDataset`). The text of a ticket stays in the ticket. */
final readonly class TicketsDataset implements Dataset
{
    public function __construct(private TicketService $tickets, private SupportAccess $access) {}

    public function key(): string
    {
        return 'tickets';
    }

    public function label(): array
    {
        return ['ar' => 'الطلبات والشكاوى', 'en' => 'Tickets'];
    }

    public function permission(): string
    {
        return 'support:ticket:view';
    }

    public function dateField(): string
    {
        return 'createdOn';
    }

    public function defaultDays(): int
    {
        return 365;
    }

    public function fields(): array
    {
        return [
            F::of('number', 'رقم الطلب', 'Number'), F::of('subject', 'الموضوع', 'Subject'), F::of('category', 'التصنيف', 'Category'),
            F::of('kind', 'النوع', 'Kind', F::ENUM, F::codes(['COMPLAINT', 'شكوى', 'Complaint'], ['SUGGESTION', 'اقتراح', 'Suggestion'], ['REQUEST', 'طلب', 'Request'])),
            F::of('status', 'الحالة', 'Status', F::ENUM, F::codes(
                ['OPEN', 'جديد', 'Open'], ['IN_PROGRESS', 'قيد التنفيذ', 'In progress'], ['WAITING', 'بانتظار الرد', 'Waiting'],
                ['RESOLVED', 'تم الحل', 'Resolved'], ['CLOSED', 'مغلق', 'Closed'])),
            F::of('priority', 'الأولوية', 'Priority', F::ENUM, F::codes(
                ['LOW', 'منخفضة', 'Low'], ['NORMAL', 'عادية', 'Normal'], ['HIGH', 'عالية', 'High'], ['URGENT', 'عاجلة', 'Urgent'])),
            F::of('createdOn', 'تاريخ التقديم', 'Raised on', F::DATE), F::of('resolvedOn', 'تاريخ الحل', 'Resolved on', F::DATE),
            F::of('hoursToResolve', 'ساعات حتى الحل', 'Hours to resolve', F::NUMBER), F::of('overdue', 'متأخر', 'Overdue', F::NUMBER),
            F::of('satisfaction', 'الرضا (من 5)', 'Satisfaction (of 5)', F::NUMBER),
        ];
    }

    public function rows(DatasetQuery $query): array
    {
        $zone = $this->access->zone();
        $day = static fn (CarbonImmutable $d): CarbonImmutable => CarbonImmutable::parse($d->toDateString(), $zone)->utc();
        $local = static fn (?string $at): ?string => $at === null ? null : CarbonImmutable::parse($at)->setTimezone($zone)->toDateString();

        return array_map(static function (array $t) use ($local): array {
            $created = CarbonImmutable::parse((string) $t['createdAt']);
            $resolved = $t['resolvedAt'] === null ? null : CarbonImmutable::parse((string) $t['resolvedAt']);

            return [
                'number' => $t['number'], 'subject' => $t['subject'], 'category' => $t['category'], 'kind' => $t['kind'], 'status' => $t['status'], 'priority' => $t['priority'],
                'createdOn' => $local((string) $t['createdAt']), 'resolvedOn' => $local($t['resolvedAt'] === null ? null : (string) $t['resolvedAt']),
                'hoursToResolve' => $resolved === null ? null : round(floor($created->diffInMinutes($resolved, true)) / 60, 1),
                'overdue' => $t['overdue'] === true ? 1 : 0, 'satisfaction' => $t['satisfaction'],
            ];
        }, $this->tickets->between($day($query->from), $day($query->to->addDay()), $query->maxRows + 1));
    }
}
