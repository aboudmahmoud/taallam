<?php

declare(strict_types=1);

namespace App\Modules\Communication\Moderation;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;
use Carbon\CarbonImmutable;

/** The `chat.export` job: the chosen conversations as JSON and PDF, for the person who asked. */
final readonly class ChatExportWork implements JobWork
{
    /** @param list<string> $conversations */
    public function __construct(private string $exportId, private array $conversations, private ?string $from, private ?string $to, private string $reason) {}

    public function run(JobProgress $progress): JobOutcome
    {
        return resolve(ModerationService::class)->runExport(
            $this->exportId, $this->conversations, $this->from === null ? null : CarbonImmutable::parse($this->from)->utc(),
            $this->to === null ? null : CarbonImmutable::parse($this->to)->utc(), $this->reason, $progress->update(...),
        );
    }
}
