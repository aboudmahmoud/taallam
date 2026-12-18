<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Platform\Queue\TenantAware;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Records the tenant and user it ran in. */
final class RecordTenant implements ShouldQueue
{
    use Queueable;
    use TenantAware;

    /** @var list<array{tenant: ?string, user: ?string, label: string}> */
    public static array $seen = [];

    public function __construct(public string $label = '', public bool $fail = false) {}

    public function handle(TenantContext $context): void
    {
        self::$seen[] = ['tenant' => $context->tenantIdOrNull(), 'user' => $context->userIdOrNull(), 'label' => $this->label];

        if ($this->fail) {
            throw new \RuntimeException('job failed on purpose');
        }
    }
}
