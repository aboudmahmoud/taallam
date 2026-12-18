<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Modules\Tenancy\Api\TenantSettings;
use App\Modules\Tenancy\Models\Branch;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenancyService;
use App\Platform\Http\Input;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** The institution's own settings, branches and flags (Kotlin `TenancyController`). */
final readonly class TenancyController
{
    public function __construct(private TenancyService $service) {}

    /** `GET /api/v1/tenant` with `ETag: "version"`. */
    public function getTenant(): JsonResponse
    {
        $view = self::tenantView($this->service->currentTenant());

        return response()->json($view)->setEtag((string) $view['version']);
    }

    /** @return array<string, mixed> */
    public function updateTenant(Request $request): array
    {
        $body = $request->validate(['name' => ['nullable', 'array'], 'name.*' => ['nullable', 'string'], 'settings' => ['required', 'array']]);
        try {
            /** @var array<string, mixed> $raw */
            $raw = $body['settings'];
            $settings = TenantSettings::fromArray($raw);
        } catch (InvalidArgumentException) {
            // Jackson fails to build the settings, so Kotlin answers that the body is unreadable.
            throw new MalformedBodyProblem;
        }
        /** @var array<string, string|null>|null $name */
        $name = $body['name'] ?? null;

        return self::tenantView($this->service->updateSettings($name, $settings, Versioning::expected($request)));
    }

    /**
     * `GET /api/v1/public/tenants/{code}/branding` (contract `Branding`).
     *
     * @return array<string, mixed>
     */
    public function branding(string $code): array
    {
        $id = $this->service->tenancy->findTenantIdByCode($code) ?? throw new NotFoundProblem('Tenant', $code);
        $t = $this->service->tenancy->tenantInfo($id) ?? throw new NotFoundProblem('Tenant', $code);
        $s = $t->settings;

        return [
            'tenantCode' => $t->code, 'name' => $t->name, 'primaryColor' => $s->primaryColor, 'secondaryColor' => $s->secondaryColor,
            'defaultLocale' => $s->defaultLocale, 'loginMethods' => $s->loginMethods, 'logoFileId' => $s->logoFileId, 'timeZone' => $s->timeZone,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function branches(): array
    {
        return array_map(self::branchView(...), $this->service->listBranches());
    }

    public function createBranch(Request $request): JsonResponse
    {
        $b = self::branchBody($request);

        return response()->json(self::branchView($this->service->createBranch($b['code'], $b['name'], $b['address'], $b['phone'])), 201);
    }

    /** @return array<string, mixed> */
    public function updateBranch(Request $request, string $id): array
    {
        $b = self::branchBody($request);

        return self::branchView($this->service->updateBranch(strtolower($id), $b['code'], $b['name'], $b['address'], $b['phone'], Versioning::expected($request)));
    }

    /** @return array<string, bool> */
    public function featureFlags(): array
    {
        return $this->service->tenancy->featureFlags();
    }

    /**
     * @return array{code: string, name: array<string, string|null>, address: array<string, string|null>|null, phone: string|null}
     */
    private static function branchBody(Request $request): array
    {
        $body = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,20}$/'],
            'name' => ['required', 'array'],
            'name.*' => ['nullable', 'string'],
            'address' => ['nullable', 'array'],
            'address.*' => ['nullable', 'string'],
            'phone' => ['nullable', 'string'],
        ]);
        /** @var array<string, string|null> $name */
        $name = $body['name'];
        /** @var array<string, string|null>|null $address */
        $address = $body['address'] ?? null;

        return ['code' => (string) $body['code'], 'name' => $name, 'address' => $address, 'phone' => Input::string($body, 'phone')];
    }

    /** @return array<string, mixed> contract `Tenant` */
    private static function tenantView(Tenant $t): array
    {
        return [
            'id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'institutionType' => $t->institution_type->value,
            'status' => $t->status, 'deployment' => $t->deployment, 'settings' => $t->settings, 'planKey' => $t->plan_key,
            'version' => $t->currentVersion(),
        ];
    }

    /** @return array<string, mixed> contract `Branch` */
    private static function branchView(Branch $b): array
    {
        return ['id' => $b->id, 'code' => $b->code, 'name' => $b->name, 'address' => $b->address, 'phone' => $b->phone, 'version' => $b->currentVersion()];
    }
}
