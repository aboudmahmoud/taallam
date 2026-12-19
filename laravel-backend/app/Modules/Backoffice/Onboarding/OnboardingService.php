<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Onboarding;

use App\Modules\Analytics\Api\PlatformFigures;
use App\Modules\Backoffice\Plans\SubscriptionService;
use App\Modules\Backoffice\Platform\PlatformContext;
use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\Api\TenantAdministration;
use App\Modules\Tenancy\Api\TenantSettings;
use App\Modules\Tenancy\Api\TenantSummary;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Tenancy\TenantContext;

/**
 * Institutions as the platform sees them (Kotlin `OnboardingService`, R33.1, R33.3): onboarding, status, plan and modules,
 * and the figures of the platform dashboard.
 *
 * @phpstan-type Onboarding array{code: string, name: array<string, string|null>, institutionType: InstitutionType, templateKey: string|null, settings: TenantSettings|null, ownerName: string, ownerPhone: string, ownerEmail: string|null, planId: string}
 */
final readonly class OnboardingService implements PlatformFigures
{
    private const array RESERVED = [TenancyApi::PLATFORM_CODE, 'platform', 'admin', 'api', 'www', 'support'];

    public function __construct(
        private PlatformContext $platform,
        private TenancyApi $tenancy,
        private TenantAdministration $tenants,
        private SubscriptionService $plans,
        private InstitutionTemplates $templates,
        private JobService $jobs,
        private TenantContext $context,
    ) {}

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function list(?string $q, ?string $cursor, ?int $limit): array
    {
        $this->platform->requireOperator();
        $n = max(1, min(200, $limit ?? 50));
        $rows = $this->tenants->list($q, $cursor, $n + 1);

        return [
            'items' => array_map(static fn (TenantSummary $t): array => $t->toArray(), array_slice($rows, 0, $n)),
            'nextCursor' => count($rows) > $n ? $rows[$n - 1]->id : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function templates(): array
    {
        $this->platform->requireOperator();

        return $this->templates->list();
    }

    /**
     * Checks the request now and sets the institution up in a job: tenant, modules of the plan, template, subscription.
     *
     * @param  Onboarding  $b
     */
    public function start(array $b): JobView
    {
        $this->platform->requireOperator();
        $code = strtolower(trim($b['code']));
        if (preg_match('/^[a-z0-9-]{3,40}$/', $code) !== 1) {
            throw new DomainProblem('invalid-code', 'A code is 3-40 lowercase letters, digits or dashes');
        }
        if (in_array($code, self::RESERVED, true)) {
            throw new ConflictProblem('tenant-code-taken', "Tenant code {$code} is taken");
        }
        if (trim((string) ($b['name']['ar'] ?? '')) === '') {
            throw new DomainProblem('name-required', "Enter the institution's name");
        }
        if (trim($b['ownerName']) === '') {
            throw new DomainProblem('owner-required', "Enter the owner's name");
        }
        if (preg_match('/^\+[1-9][0-9]{7,14}$/', $b['ownerPhone']) !== 1) {
            throw new DomainProblem('invalid-phone', 'Use the international form, like +201001234567');
        }
        $templateKey = $b['templateKey'] ?? $this->templates->defaultFor($b['institutionType']);
        $template = $this->templates->get($templateKey);
        if ($template['institutionType'] !== $b['institutionType']->value) {
            throw new DomainProblem('template-mismatch', "Template {$templateKey} is for another type of institution");
        }
        $plan = $this->plans->byId($b['planId']);
        $existing = $this->tenancy->findTenantIdByCode($code);
        // A finished institution has a subscription. Without one, an earlier attempt stopped half-way and may be resumed.
        if ($existing !== null && $this->plans->planOf($existing) !== null) {
            throw new ConflictProblem('tenant-code-taken', "Tenant code {$code} is taken");
        }

        return $this->jobs->start('platform.onboarding', new OnboardingWork(
            $code, $b['name'], $b['institutionType'], $b['settings'] ?? new TenantSettings, $plan->id, $templateKey, trim($b['ownerName']), $b['ownerPhone'], $b['ownerEmail'],
            $this->context->require()->requireUser(),
        ));
    }

    /**
     * @param  array{status: string|null, planId: string|null}  $p
     * @return array<string, mixed>
     */
    public function update(string $id, array $p): array
    {
        $this->platform->requireOperator();
        if ($this->tenants->summary($id) === null) {
            throw new NotFoundProblem('Tenant', $id);
        }
        if ($p['status'] !== null) {
            $this->tenants->setStatus($id, $p['status']);
        }
        if ($p['planId'] !== null) {
            $plan = $this->plans->byId($p['planId']);
            $this->tenants->setPlan($id, $plan->plan_key);
            $this->limitToPlan($id, $plan->modules);
            $this->plans->subscribe($id, $plan->id, null);
        }

        return ($this->tenants->summary($id) ?? throw new NotFoundProblem('Tenant', $id))->toArray();
    }

    /** @return array<string, bool> */
    public function flags(string $id): array
    {
        $this->platform->requireOperator();

        return $this->tenants->flags($id);
    }

    /** @param array<string, bool> $values */
    public function setFlags(string $id, array $values): void
    {
        $this->platform->requireOperator();
        $plan = $this->plans->planOf($id);
        foreach ($values as $key => $on) {
            if ($on && $plan !== null && $plan->modules !== [] && ! in_array($key, $plan->modules, true)) {
                throw new DomainProblem('not-in-plan', "The plan {$plan->plan_key} does not include {$key}");
            }
        }
        $this->tenants->setFlags($id, $values);
    }

    /**
     * Switches off what the plan does not include (an empty list of modules means every module).
     *
     * @param  list<string>  $modules
     */
    public function limitToPlan(string $tenantId, array $modules): void
    {
        if ($modules === []) {
            return;
        }
        $flags = $this->tenants->flags($tenantId);
        $this->tenants->setFlags($tenantId, array_combine(array_keys($flags), array_map(
            static fn (string $k, bool $on): bool => $on && in_array($k, $modules, true), array_keys($flags), array_values($flags),
        )));
    }

    public function figures(): array
    {
        $this->platform->requireOperator();
        $all = $this->tenants->list(null, null, PHP_INT_MAX);
        $latest = [];
        foreach ($this->plans->usage(null, $this->platform->today()->subDays(7), null) as $u) {
            $latest[$u['tenantId']] ??= $u; // newest day first
        }
        $overdue = count(array_filter($this->plans->invoices(null), static fn (array $i): bool => $i['status'] === 'OVERDUE'));
        $count = static fn (string $status): int => count(array_filter($all, static fn (TenantSummary $t): bool => $t->status === $status));

        return [
            ['key' => 'institutions', 'title' => ['ar' => 'المؤسسات النشطة', 'en' => 'Active institutions'], 'value' => $count('ACTIVE'), 'unit' => 'count'],
            ['key' => 'suspended', 'title' => ['ar' => 'المؤسسات الموقوفة', 'en' => 'Suspended institutions'], 'value' => $count('SUSPENDED'), 'unit' => 'count'],
            ['key' => 'students', 'title' => ['ar' => 'الطلاب النشطون', 'en' => 'Active students'], 'value' => array_sum(array_column($latest, 'activeStudents')), 'unit' => 'count'],
            ['key' => 'users', 'title' => ['ar' => 'المستخدمون في آخر يوم', 'en' => 'Users on the last day'], 'value' => array_sum(array_column($latest, 'activeUsers')), 'unit' => 'count'],
            ['key' => 'overdueInvoices', 'title' => ['ar' => 'الفواتير المتأخرة', 'en' => 'Overdue invoices'], 'value' => $overdue, 'unit' => 'count'],
        ];
    }
}
