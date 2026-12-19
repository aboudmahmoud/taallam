<?php

declare(strict_types=1);

namespace App\Modules\Addons\Certificates;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/**
 * Issues a batch of certificates, one stored PDF each (the Kotlin `CERTIFICATES` job).
 *
 * @phpstan-import-type Template from CertificateService
 * @phpstan-import-type Recipient from CertificateService
 */
final readonly class CertificateWork implements JobWork
{
    /**
     * @param  Template  $template
     * @param  list<Recipient>  $recipients
     * @param  array<string, string>  $fields
     */
    public function __construct(private array $template, private array $recipients, private array $fields) {}

    public function run(JobProgress $progress): JobOutcome
    {
        $service = resolve(CertificateService::class);
        $issued = [];
        foreach ($this->recipients as $i => $r) {
            $issued[] = $service->issueOne($this->template, $r, $this->fields);
            $progress->update(intdiv(($i + 1) * 99, count($this->recipients)));
        }

        return new JobOutcome(null, ['certificates' => $issued]);
    }
}
