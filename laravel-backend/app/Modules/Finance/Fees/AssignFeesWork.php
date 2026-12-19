<?php

declare(strict_types=1);

namespace App\Modules\Finance\Fees;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;
use App\Platform\Tenancy\TenantDB;

/** The `finance.assign-fees` job: one transaction per student, so one failure does not undo the others. */
final readonly class AssignFeesWork implements JobWork
{
    /**
     * @param  list<string>  $studentIds
     * @param  list<string>  $optionalItems
     */
    public function __construct(private string $structureId, private string $planId, private array $studentIds, private array $optionalItems) {}

    public function run(JobProgress $progress): JobOutcome
    {
        $fees = resolve(FeeService::class);
        $assigned = 0;
        $skipped = 0;
        $invoices = 0;
        $total = count($this->studentIds);
        foreach ($this->studentIds as $i => $studentId) {
            $n = TenantDB::transaction(fn (): ?int => $fees->assignOne($this->structureId, $this->planId, $studentId, $this->optionalItems));
            if ($n === null) {
                $skipped++;
            } else {
                $assigned++;
                $invoices += $n;
            }
            $progress->update(intdiv(($i + 1) * 100, $total));
        }

        return new JobOutcome(result: ['assigned' => $assigned, 'skipped' => $skipped, 'invoices' => $invoices]);
    }
}
