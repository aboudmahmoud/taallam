<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Http\Controllers;

use App\Modules\Backoffice\Onboarding\OnboardingService;
use App\Modules\Backoffice\Plans\RebuildWork;
use App\Modules\Backoffice\Plans\SubscriptionService;
use App\Modules\Backoffice\Platform\PlatformContext;
use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\Api\TenantAdministration;
use App\Modules\Tenancy\Api\TenantSettings;
use App\Modules\Tenancy\Api\TenantSummary;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Jobs\JobService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M33 platform administration (Kotlin `PlatformController`). */
final readonly class PlatformController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private OnboardingService $onboarding,
        private SubscriptionService $plans,
        private PlatformContext $platform,
        private TenantAdministration $tenants,
        private JobService $jobs,
    ) {}

    public function tenants(Request $request): JsonResponse
    {
        $limit = self::query($request, 'limit');

        return self::json($this->onboarding->list(self::query($request, 'q'), self::uuidQuery($request, 'cursor'),
            $limit === null ? null : Binding::int(is_numeric($limit) ? (int) $limit : $limit)));
    }

    public function templates(): JsonResponse
    {
        return self::json($this->onboarding->templates());
    }

    public function onboard(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['code'], $b['name'], $b['institutionType'], $b['ownerName'], $b['ownerPhone'], $b['planId'])) {
            throw new MalformedBodyProblem;
        }
        $settings = $b['settings'] ?? null;

        $job = $this->onboarding->start([
            'code' => Binding::string($b['code']), 'name' => Binding::text($b['name']),
            'institutionType' => InstitutionType::from(Binding::enum($b['institutionType'], array_column(InstitutionType::cases(), 'value'))),
            'templateKey' => Binding::optionalString($b['templateKey'] ?? null), 'settings' => $settings === null ? null : TenantSettings::fromArray(Binding::object($settings)),
            'ownerName' => Binding::string($b['ownerName']), 'ownerPhone' => Binding::string($b['ownerPhone']), 'ownerEmail' => Binding::optionalString($b['ownerEmail'] ?? null),
            'planId' => Binding::uuid($b['planId']),
        ]);

        return response()->json($job, 202, [], self::JSON)->header('Location', "/api/v1/jobs/{$job->id}");
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->onboarding->update(Binding::uuid($id), [
            'status' => Binding::optionalString($b['status'] ?? null), 'planId' => Binding::optionalUuid($b['planId'] ?? null),
        ]));
    }

    public function flags(string $id): JsonResponse
    {
        return self::json((object) $this->onboarding->flags(Binding::uuid($id)));
    }

    public function setFlags(Request $request, string $id): Response
    {
        $values = [];
        foreach (Binding::object($request->json()->all()) as $k => $v) {
            $values[(string) $k] = Binding::bool($v);
        }
        $this->onboarding->setFlags(Binding::uuid($id), $values);

        return response()->noContent();
    }

    public function plans(): JsonResponse
    {
        return self::json($this->plans->list());
    }

    public function createPlan(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['key'], $b['name'], $b['pricing'], $b['price'])) {
            throw new MalformedBodyProblem;
        }
        $price = Binding::object($b['price']);
        if (! isset($price['amountMinor'], $price['currency'])) {
            throw new MalformedBodyProblem;
        }
        $limits = [];
        foreach (isset($b['limits']) ? Binding::object($b['limits']) : [] as $k => $v) {
            $limits[(string) $k] = Binding::int($v);
        }

        return self::json($this->plans->create([
            'key' => Binding::string($b['key']), 'name' => Binding::text($b['name']), 'pricing' => Binding::string($b['pricing']),
            'priceMinor' => Binding::int($price['amountMinor']), 'currency' => Binding::string($price['currency']),
            'billingCycle' => isset($b['billingCycle']) ? Binding::string($b['billingCycle']) : 'MONTHLY',
            'modules' => array_map(Binding::string(...), isset($b['modules']) ? Binding::list($b['modules']) : []), 'limits' => $limits,
        ]), 201);
    }

    public function usage(Request $request): JsonResponse
    {
        $from = self::query($request, 'from');
        $to = self::query($request, 'to');

        return self::json($this->plans->usage(self::uuidQuery($request, 'tenantId'), $from === null ? null : Binding::date($from), $to === null ? null : Binding::date($to)));
    }

    public function invoices(Request $request): JsonResponse
    {
        $this->platform->requireOperator();

        return self::json($this->plans->invoices(self::uuidQuery($request, 'tenantId')));
    }

    public function settle(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['status'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->plans->settle(Binding::uuid($id), Binding::string($b['status'])));
    }

    public function rebuild(Request $request, string $name): JsonResponse
    {
        $this->platform->requireOperator();
        if ($name !== 'analytics') {
            throw new DomainProblem('unknown-projection', "Unknown projection {$name}");
        }
        $tenantId = self::uuidQuery($request, 'tenantId');
        if ($tenantId !== null) {
            $ids = [($this->tenants->summary($tenantId) ?? throw new NotFoundProblem('Tenant', $tenantId))->id];
        } else {
            $ids = array_map(static fn (TenantSummary $t): string => $t->id, $this->tenants->list(null, null, PHP_INT_MAX));
        }

        $job = $this->jobs->start('platform.rebuild', new RebuildWork($ids));

        return response()->json($job, 202, [], self::JSON)->header('Location', "/api/v1/jobs/{$job->id}");
    }

    private static function query(Request $request, string $name): ?string
    {
        $v = $request->query($name);
        if ($v !== null && ! is_string($v)) {
            throw new MalformedBodyProblem;
        }

        return $v;
    }

    private static function uuidQuery(Request $request, string $name): ?string
    {
        $v = self::query($request, $name);

        return $v === null ? null : Binding::uuid($v);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
