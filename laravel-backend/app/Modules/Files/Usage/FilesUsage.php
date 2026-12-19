<?php

declare(strict_types=1);

namespace App\Modules\Files\Usage;

use App\Modules\Tenancy\Api\UsageMeter;
use App\Modules\Tenancy\Api\UsageMetric;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/** This module's part of a tenant's daily usage (Kotlin `FilesUsage`, R33.2): storage and generated PDFs. Counts only. */
final readonly class FilesUsage implements UsageMeter
{
    public function measure(CarbonImmutable $day): array
    {
        [$from, $to] = [$day->toDateString(), $day->addDay()->toDateString()];

        return [
            UsageMetric::StorageBytes->value => (int) TenantDB::table('files_file_object')->where('status', 'READY')->where('created_at', '<', $to)->sum('size'),
            UsageMetric::PdfRendered->value => TenantDB::table('files_file_object')->where('purpose', 'GENERATED')->where('mime', 'application/pdf')->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
        ];
    }
}
