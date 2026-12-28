<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Auth\Audience;
use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Auth\DeviceInfo;
use App\Modules\Identity\Auth\PhoneSignIn;
use App\Modules\Identity\Auth\TokenPair;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Users\ContextView;
use App\Modules\Identity\Users\IdentityService;
use App\Modules\Identity\Users\UserView;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Input;
use App\Platform\RunMode;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Sign-in endpoints (Kotlin `AuthController`). */
final readonly class AuthController
{
    public function __construct(
        private AuthService $auth,
        private IdentityService $identity,
        private TenancyApi $tenancy,
        private TenantContext $context,
        private RunMode $mode,
        private PhoneSignIn $phones,
    ) {}

    /**
     * `GET /api/v1/public/sign-in-mode`: what the sign-in screen has to know about the server
     * (contract `SignInMode`).
     *
     * @return array{mode: string, accounts: list<mixed>}
     */
    public function signInMode(): array
    {
        return ['mode' => strtoupper($this->mode->value), 'accounts' => $this->auth->quickAccounts()];
    }

    /** `POST /api/v1/auth/token` (ADR-0013): password | otp | refresh_token, phone (ADR-0025), quick in stage (ADR-0024). */
    public function token(Request $request): TokenPair
    {
        $body = $request->validate([
            'grantType' => ['required', 'string', 'regex:/^(password|otp|refresh_token|phone|quick)$/'],
            // Only a password may leave the institution out: its phone tells it.
            'tenantCode' => ['required_unless:grantType,password', 'nullable', 'string'],
            'login' => ['nullable', 'string'],
            'password' => ['nullable', 'string'],
            'totpCode' => ['nullable', 'string'],
            'challengeId' => ['nullable', 'uuid'],
            'code' => ['nullable', 'string'],
            'refreshToken' => ['nullable', 'string'],
            'userId' => ['nullable', 'uuid'],
            'audience' => ['nullable', Rule::in(array_column(Audience::cases(), 'value'))],
            'deviceId' => ['nullable', 'string'],
            'deviceName' => ['nullable', 'string'],
        ]);
        $userAgent = $request->userAgent();
        $device = new DeviceInfo(
            Input::string($body, 'deviceId'),
            Input::string($body, 'deviceName') ?? ($userAgent === null ? null : mb_substr($userAgent, 0, 120)),
            $request->ip(),
        );
        $tenant = Input::string($body, 'tenantCode') ?? '';
        $required = static fn (string $key): string => Input::string($body, $key) ?? throw new InvalidArgumentException("{$key} is required");

        return match ($body['grantType']) {
            'password' => $tenant === '' ? $this->phones->withPassword($required('login'), $required('password'), Input::string($body, 'totpCode'), $device) : $this->auth->loginWithPassword($tenant, $required('login'), $required('password'), Input::string($body, 'totpCode'), $device),
            'otp' => $this->auth->loginWithOtp($tenant, strtolower($required('challengeId')), $required('code'), $device),
            'quick' => $this->auth->loginQuick($tenant, strtolower($required('userId')), $device),
            'phone' => $this->phoneGrant($body, $tenant, $device),
            default => $this->auth->refresh($tenant, $required('refreshToken')),
        };
    }

    /** `POST /api/v1/auth/logout` → 204. */
    public function logout(): Response
    {
        $this->auth->logout();

        return response()->noContent();
    }

    /**
     * `GET /api/v1/auth/me` (contract `Me`).
     *
     * @return array<string, mixed>
     */
    public function me(): array
    {
        $context = $this->context->require();
        $user = $this->identity->getUser($context->requireUser());
        $tenant = $this->tenancy->tenantInfo($context->requireTenant()) ?? throw new InvalidArgumentException('Unknown tenant');
        $today = CarbonImmutable::now();
        $assignments = RoleAssignment::query()->where('user_id', $user->id)->orderBy('id')->get()
            ->filter(static fn (RoleAssignment $a): bool => $a->isActiveOn($today));
        $roles = Role::withTrashed()->whereIn('id', $assignments->pluck('role_id'))->get()->keyBy('id');
        $contexts = [];
        foreach ($assignments as $assignment) {
            $role = $roles->get($assignment->role_id);
            if ($role instanceof Role) {
                $contexts[] = new ContextView($assignment, $role);
            }
        }
        $active = array_find($contexts, static fn (ContextView $c): bool => $c->assignmentId() === $context->assignmentId);
        $s = $tenant->settings;
        $permissions = $context->permissions;
        sort($permissions);

        return [
            'user' => new UserView($user),
            'tenant' => [
                'tenantCode' => $tenant->code,
                'name' => $tenant->name,
                'primaryColor' => $s->primaryColor,
                'secondaryColor' => $s->secondaryColor,
                'defaultLocale' => $s->defaultLocale,
                'loginMethods' => $s->loginMethods,
                'logoFileId' => $s->logoFileId,
                'institutionType' => $tenant->institutionType->value,
                'currency' => $s->currency,
                'timeZone' => $s->timeZone,
            ],
            'activeContext' => $active,
            'contexts' => $contexts,
            'permissions' => $permissions,
            'features' => $this->tenancy->featureFlags(),
        ];
    }

    /** `POST /api/v1/auth/password/change` {currentPassword, newPassword} → 204. */
    public function changePassword(Request $request): Response
    {
        $body = $request->validate(['currentPassword' => ['nullable', 'string'], 'newPassword' => ['nullable', 'string']]);
        $this->auth->changePassword(
            Input::string($body, 'currentPassword') ?? throw new InvalidArgumentException('currentPassword is required'),
            Input::string($body, 'newPassword') ?? throw new InvalidArgumentException('newPassword is required'),
        );

        return response()->noContent();
    }

    /** @param array<string, mixed> $body */
    private function phoneGrant(array $body, string $tenant, DeviceInfo $device): TokenPair
    {
        $required = static fn (string $key): string => Input::string($body, $key) ?? throw new InvalidArgumentException("{$key} is required");

        return $this->phones->signIn(
            strtolower($required('challengeId')), $required('code'), $tenant, strtolower($required('userId')),
            Audience::tryFrom(Input::string($body, 'audience') ?? ''), $device,
        );
    }
}
