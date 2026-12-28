<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;
use App\Platform\Tenancy\TenantContext;
use RuntimeException;

/** Job work for tests: reports progress, records its context, then succeeds or fails. */
final class ExampleWork implements JobWork
{
    /** @var list<array{tenant: ?string, user: ?string}> */
    public static array $contexts = [];

    public function __construct(private readonly string $outcome = 'ok') {}

    public function run(JobProgress $progress): JobOutcome
    {
        $context = resolve(TenantContext::class);
        self::$contexts[] = ['tenant' => $context->tenantIdOrNull(), 'user' => $context->userIdOrNull()];
        $progress->update(150);

        return match ($this->outcome) {
            'domain' => throw new DomainProblem('rollover-blocked', 'Close the year first'),
            'crash' => throw new RuntimeException('database password in message'),
            default => new JobOutcome('0190a4c2-0000-7000-8000-00000000f11e', ['imported' => 3, 'report' => ['rows' => []]]),
        };
    }
}
