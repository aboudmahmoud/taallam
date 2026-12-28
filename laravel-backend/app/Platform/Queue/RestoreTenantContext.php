<?php

declare(strict_types=1);

namespace App\Platform\Queue;

use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use ReflectionClass;

/**
 * Tenant awareness of queued jobs (03 §5.2, P01-T05).
 *
 * Dispatch: application jobs must be TenantAware (context captured into the payload; needs a tenant)
 * or #[SystemJob] (no context); anything else throws {@see MissingJobContext}.
 *
 * Processing: before the job the captured context is set (a system job runs with none); after it,
 * on failure too, the previous context is restored: empty in a worker, the dispatching request's
 * own context for the sync queue. Workers also forget scoped instances between jobs.
 */
final class RestoreTenantContext
{
    public const string CONTEXT_KEY = 'taallamContext';

    public const string SYSTEM_KEY = 'taallamSystemJob';

    /** @var array<string, RequestContext|null> previous context by job id */
    private array $previous = [];

    public function register(Dispatcher $events): void
    {
        Queue::createPayloadUsing(fn (?string $connection, ?string $queue, array $payload): array => $this->capture($payload));

        $events->listen(JobProcessing::class, fn (JobProcessing $event) => $this->before($event->job));
        $events->listen(JobProcessed::class, fn (JobProcessed $event) => $this->after($event->job));
        $events->listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => $this->after($event->job));
        $events->listen(JobFailed::class, fn (JobFailed $event) => $this->after($event->job));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function capture(array $payload): array
    {
        // At this point `commandName` still holds the job object (it becomes the class name later).
        $data = $payload['data'] ?? null;
        $command = is_array($data) ? ($data['commandName'] ?? null) : null;
        $class = is_object($command) ? $command::class : (is_string($command) ? $command : null);
        if ($class === null || ! self::checked($class) || ! class_exists($class)) {
            return [];
        }

        $system = (new ReflectionClass($class))->getAttributes(SystemJob::class)[0] ?? null;
        if ($system !== null) {
            return [self::SYSTEM_KEY => $system->newInstance()->reason];
        }

        if (! in_array(TenantAware::class, class_uses_recursive($class), true)) {
            throw new MissingJobContext(sprintf('%s must use TenantAware or declare #[SystemJob(reason)]', $class));
        }

        $context = resolve(TenantContext::class)->current();
        if ($context?->tenantId === null) {
            throw new MissingJobContext(sprintf('%s is TenantAware but was dispatched without a tenant in context', $class));
        }

        return [self::CONTEXT_KEY => $context->toArray()];
    }

    private function before(Job $job): void
    {
        $payload = $job->payload();
        $context = resolve(TenantContext::class);
        $this->previous[self::key($job)] = $context->current();

        $captured = $payload[self::CONTEXT_KEY] ?? null;
        if (is_array($captured)) {
            /** @var array<string, mixed> $captured */
            $context->set(RequestContext::fromArray($captured));

            return;
        }

        $context->clear();
    }

    private function after(Job $job): void
    {
        $key = self::key($job);
        if (! array_key_exists($key, $this->previous)) {
            return;
        }

        $previous = $this->previous[$key];
        unset($this->previous[$key]);

        $context = resolve(TenantContext::class);
        $previous === null ? $context->clear() : $context->set($previous);
    }

    private static function key(Job $job): string
    {
        return $job->getConnectionName().':'.$job->getJobId().':'.spl_object_id($job);
    }

    private static function checked(string $class): bool
    {
        /** @var list<string> $namespaces */
        $namespaces = config('tenancy.checked_job_namespaces', ['App\\']);
        foreach ($namespaces as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return true;
            }
        }

        return false;
    }
}
