<?php

declare(strict_types=1);

namespace App\Demo;

use Carbon\CarbonImmutable;

/** Fees of the demonstration institutions: most families pay about when an installment is due, some late, a few not at all. */
trait DemoFees
{
    /** @var array<string, list<array{student: string, amount: int}>> day => what is paid on it */
    private array $payments = [];

    /**
     * Charges the groups of one grade.
     *
     * @param  list<DemoGroup>  $groups
     * @param  array<string, int>  $lines  fee item code => piastres
     * @param  list<array{0: CarbonImmutable, 1: int}>  $installments  due on, share in percent
     */
    protected function charge(string $node, array $groups, string $ar, string $en, array $lines, string $planAr, string $planEn, array $installments): void
    {
        $items = $this->get('/fee-items')->idsBy('code');
        $fees = $this->send('/fee-structures', [
            'academicYearId' => $this->year, 'gradeNodeId' => $this->nodes[$node], 'name' => self::name($ar, $en), 'currency' => 'EGP',
            'lines' => array_map(static fn (string $code, int $amount): array => ['feeItemId' => $items[$code], 'amount' => self::money($amount)], array_keys($lines), array_values($lines)),
            'installmentPlans' => [[
                'name' => self::name($planAr, $planEn), 'isDefault' => true,
                'installments' => array_map(static fn (array $i): array => ['dueOn' => $i[0]->toDateString(), 'sharePct' => $i[1]], $installments),
            ]],
        ]);
        $this->api->job($this->owner(), $this->send("/fee-structures/{$fees->id()}/assign", [
            'installmentPlanId' => $fees->text('installmentPlans.0.id'), 'studentIds' => [], 'classIds' => array_map(static fn (DemoGroup $g): string => $g->id, $groups),
        ]));
        foreach ($groups as $g) {
            foreach ($g->pupils as $p) {
                $this->plan($p->id);
            }
        }
    }

    /** Decides when the family pays each of the student's invoices. */
    private function plan(string $student): void
    {
        $habit = mt_rand(1, 100);
        foreach ($this->get("/invoices?studentId={$student}&limit=50")->items() as $n => $i) {
            if ($habit > 93 || ($habit > 80 && $n > 1)) {
                continue;
            }
            $day = CarbonImmutable::parse($i->text('dueOn'), 'UTC')->addDays($habit > 60 ? mt_rand(3, 30) : mt_rand(-6, 3));
            $day = $this->nextOpenDay($day->max($this->start));
            $this->payments[$day->toDateString()][] = ['student' => $student, 'amount' => $i->int('total.amountMinor')];
        }
    }

    /** Takes the day's payments at the desk. */
    protected function collect(string $accountant, CarbonImmutable $day, ?string $shift = null): void
    {
        foreach ($this->payments[$day->toDateString()] ?? [] as $n => $p) {
            $method = ['CASH', 'CASH', 'CARD', 'TRANSFER'][mt_rand(0, 3)];
            if ($method === 'CASH' && $shift === null) {
                $method = 'TRANSFER';
            }
            $this->api->post($accountant, '/payments', [
                'studentId' => $p['student'], 'method' => $method, 'amount' => self::money($p['amount']),
                ...($method === 'CASH' ? ['shiftId' => $shift] : ['reference' => 'TRX-'.$day->format('md').str_pad((string) $n, 3, '0', STR_PAD_LEFT)]),
            ]);
        }
    }
}
