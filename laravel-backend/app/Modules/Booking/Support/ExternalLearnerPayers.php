<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Finance\Api\ExternalPayer;
use App\Modules\Finance\Api\ExternalPayers;
use App\Platform\Tenancy\TenantDB;

/** Finance bills external learners as payers of their current branch (Kotlin `ExternalLearnerPayers`, R26.3). */
final readonly class ExternalLearnerPayers implements ExternalPayers
{
    public function find(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (TenantDB::table('booking_external_learner')->whereNull('deleted_at')->whereIn('id', $ids)->get(['id', 'home_branch_id', 'full_name', 'user_id']) as $r) {
            $out[(string) $r->id] = new ExternalPayer((string) $r->id, (string) $r->home_branch_id, (string) $r->full_name, $r->user_id === null ? null : (string) $r->user_id);
        }

        return $out;
    }
}
