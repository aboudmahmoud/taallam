<?php

declare(strict_types=1);

namespace App\Modules\Communication\Announcements;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/** The `announcement` job: sends now, or leaves a scheduled announcement for the sweep. */
final readonly class AnnouncementWork implements JobWork
{
    public function __construct(private string $announcementId, private ?string $scheduledAt) {}

    public function run(JobProgress $progress): JobOutcome
    {
        $recipients = $this->scheduledAt === null ? resolve(AnnouncementService::class)->deliver($this->announcementId) : null;

        return new JobOutcome(null, ['announcementId' => $this->announcementId, 'recipients' => $recipients, 'scheduledAt' => $this->scheduledAt]);
    }
}
