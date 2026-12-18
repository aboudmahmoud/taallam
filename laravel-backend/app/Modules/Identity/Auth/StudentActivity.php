<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Events\StudentActive;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Throwable;

/**
 * Notes the days on which a student used the app (R27.1, Kotlin `StudentActivity`). An access
 * token lives ten minutes, so any use of the app on a day passes through a sign-in or a refresh.
 * Only the day is kept (in the tenant's time zone), and only for students.
 */
final readonly class StudentActivity
{
    public const string TABLE = 'identity_student_activity';

    public function __construct(private OutboxWriter $outbox, private TenancyApi $tenancy) {}

    public function record(string $tenantId, string $studentId, CarbonImmutable $now): void
    {
        $zone = $this->tenancy->tenantInfo($tenantId)->settings->timeZone ?? 'Africa/Cairo';
        try {
            $day = $now->setTimezone(new DateTimeZone($zone))->toDateString();
        } catch (Throwable) {
            $day = $now->setTimezone(new DateTimeZone('Africa/Cairo'))->toDateString();
        }

        $first = TenantDB::insertOrIgnore(self::TABLE, ['student_id' => $studentId, 'on_date' => $day]);
        if ($first > 0) {
            $this->outbox->record(new StudentActive($tenantId, $studentId, $day, $now->toDateTimeImmutable()));
        }
    }
}
