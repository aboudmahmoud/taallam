<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Onboarding;

use App\Modules\Backoffice\Plans\SubscriptionService;
use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\Api\ProvisionTenant;
use App\Modules\Tenancy\Api\TenantSettings;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/**
 * The `platform.onboarding` job (Kotlin `OnboardingService.start`): the tenant, the modules of the plan, the template and
 * the subscription. Each step can run again, so a failed onboarding is resumed by starting it again with the same code.
 */
final readonly class OnboardingWork implements JobWork
{
    /** @param array<string, string|null> $name */
    public function __construct(
        private string $code,
        private array $name,
        private InstitutionType $type,
        private TenantSettings $settings,
        private string $planId,
        private string $templateKey,
        private string $ownerName,
        private string $ownerPhone,
        private ?string $ownerEmail,
        private string $operatorId,
    ) {}

    public function run(JobProgress $progress): JobOutcome
    {
        $tenancy = resolve(TenancyApi::class);
        $plans = resolve(SubscriptionService::class);
        $plan = $plans->byId($this->planId);
        $existing = $tenancy->findTenantIdByCode($this->code);
        $info = $existing === null ? null : $tenancy->tenantInfo($existing);
        if ($info === null || $info->status === 'PROVISIONING') {
            $info = $tenancy->provision(new ProvisionTenant(
                $this->code, $this->name, $this->type, $this->ownerName, $this->ownerPhone, $this->ownerEmail,
                ['ar' => 'الفرع الرئيسي', 'en' => 'Main branch'], $this->settings, $plan->plan_key,
            ));
        }
        $progress->update(40);
        resolve(OnboardingService::class)->limitToPlan($info->id, $plan->modules);
        resolve(InstitutionSeeding::class)->seed($info->id, resolve(InstitutionTemplates::class)->get($this->templateKey), $this->operatorId);
        $progress->update(90);
        $plans->subscribe($info->id, $plan->id, $this->templateKey);

        return new JobOutcome(null, ['tenantId' => $info->id, 'code' => $this->code, 'template' => $this->templateKey]);
    }
}
