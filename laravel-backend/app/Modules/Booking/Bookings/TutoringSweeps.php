<?php

declare(strict_types=1);

namespace App\Modules\Booking\Bookings;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every minute: expire holds, promote waitlists, close finished sessions, in each active tenant that uses tutoring
 * (Kotlin `TutoringSweeper`). Allow-listed in `tenancy.system_callers`.
 */
final readonly class TutoringSweeps
{
    public function __construct(private TenancyApi $tenancy, private SystemAccess $system, private BookingService $bookings) {}

    public function sweep(): int
    {
        $n = 0;
        foreach ($this->tenancy->activeTenantIds() as $tenant) {
            try {
                $n += $this->system->asSystem($tenant, 'tutoring sweep', fn (): int => $this->tenancy->isEnabled('tutoring') ? $this->bookings->sweep() : 0);
            } catch (Throwable $e) {
                Log::warning("Tutoring sweep failed for tenant {$tenant}: ".$e->getMessage());
            }
        }

        return $n;
    }
}
