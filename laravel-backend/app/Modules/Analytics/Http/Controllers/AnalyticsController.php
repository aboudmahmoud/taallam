<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Projections\AnalyticsRebuild;
use Illuminate\Http\JsonResponse;

/** M27–M30 analytics endpoints (Kotlin `AnalyticsController`). */
final readonly class AnalyticsController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private AnalyticsRebuild $rebuild) {}

    public function rebuild(): JsonResponse
    {
        $job = $this->rebuild->start();

        return response()->json($job, 202, [], self::JSON)->header('Location', "/api/v1/jobs/{$job->id}");
    }
}
