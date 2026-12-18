<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserStatus;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\RunMode;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use Closure;

/**
 * First-party token service (ADR-0013, Kotlin `AuthService`): password (+TOTP), phone OTP,
 * rotating refresh tokens with reuse detection, role-context switching, and the stage mode's
 * one-tap accounts.
 *
 * Allow-listed in `tenancy.system_callers`: sign-in starts before there is a request context, so
 * it opens one in the tenant named by the request.
 */
final readonly class AuthService
{
    /** Order in which a user's roles are preferred for the first context of a session. */
    public const array ROLE_PRIORITY = ['owner', 'branch-manager', 'supervisor', 'accountant', 'registrar', 'teacher', 'parent', 'student', 'external-learner'];

    public function __construct(
        private TenancyApi $tenancy,
        private TenantContext $context,
        private RunMode $mode,
    ) {}

    /**
     * The accounts the stage mode offers: everyone with a role in the demonstration institutions,
     * owners first. Empty in the other modes.
     *
     * @return list<QuickAccount>
     */
    public function quickAccounts(): array
    {
        if ($this->mode !== RunMode::Stage) {
            return [];
        }

        $accounts = [];
        foreach (RunMode::stageTenants() as $code) {
            $tenantId = $this->tenancy->findTenantIdByCode($code);
            $name = $tenantId === null ? null : $this->tenancy->tenantInfo($tenantId)?->name;
            if ($tenantId === null || $name === null) {
                continue;
            }
            $inTenant = $this->inTenantId($tenantId, function () use ($code, $name): array {
                $now = CarbonImmutable::now();
                $found = [];
                foreach (UserAccount::query()->orderBy('id')->get() as $user) {
                    if ($this->isBlocked($user, $now)) {
                        continue;
                    }
                    $role = $this->roleOf($this->defaultAssignment($user->id));
                    if ($role !== null) {
                        $found[] = new QuickAccount($code, $name, $user->id, $user->display_name, $role->role_key, $role->name);
                    }
                }
                usort($found, static fn (QuickAccount $a, QuickAccount $b): int => ($b->roleKey === 'owner') <=> ($a->roleKey === 'owner'));

                return $found;
            });
            array_push($accounts, ...$inTenant);
        }

        return $accounts;
    }

    /** A lock after wrong passwords counts in production only; an account closed by the institution stays closed everywhere. */
    public function isBlocked(UserAccount $user, CarbonImmutable $now): bool
    {
        return $user->status === UserStatus::Disabled
            || $user->status === UserStatus::Locked
            || ($this->mode->guarded() && $user->isLocked($now));
    }

    /**
     * The assignment a new session starts in: the user's active assignment whose role comes first
     * in {@see self::ROLE_PRIORITY} (unknown roles last), limited to what `$audience`'s app serves.
     */
    public function defaultAssignment(string $userId, ?Audience $audience = null): ?RoleAssignment
    {
        $today = CarbonImmutable::now();
        $active = RoleAssignment::query()->where('user_id', $userId)->orderBy('id')->get()
            ->filter(static fn (RoleAssignment $a): bool => $a->isActiveOn($today))->values();
        if ($active->isEmpty()) {
            return null;
        }
        /** @var array<string, string> $keys */
        $keys = Role::withTrashed()->whereIn('id', $active->pluck('role_id'))->pluck('role_key', 'id')->all();
        $rank = static function (RoleAssignment $a) use ($keys): int {
            $index = array_search($keys[$a->role_id] ?? null, self::ROLE_PRIORITY, true);

            return $index === false ? count(self::ROLE_PRIORITY) : $index;
        };

        $best = null;
        foreach ($active as $assignment) {
            if ($audience !== null && ! in_array($keys[$assignment->role_id] ?? null, $audience->roleKeys(), true)) {
                continue;
            }
            if ($best === null || $rank($assignment) < $rank($best)) {
                $best = $assignment;
            }
        }

        return $best;
    }

    private function roleOf(?RoleAssignment $assignment): ?Role
    {
        return $assignment === null ? null : Role::withTrashed()->find($assignment->role_id);
    }

    /**
     * Runs `$block` in a new transaction in `$tenantId`. Authentication failures are committed
     * (failed-login counters, OTP attempts) and then rethrown, as in Kotlin.
     *
     * @template T
     *
     * @param  Closure(string): T  $block
     * @return T
     */
    private function inTenantId(string $tenantId, Closure $block): mixed
    {
        $current = $this->context->current();
        $context = new RequestContext(tenantId: $tenantId, locale: $current->locale ?? 'ar', requestId: $current?->requestId);

        $outcome = $this->context->runWith($context, static fn (): array => TenantDB::transaction(static function () use ($block, $tenantId): array {
            try {
                return [$block($tenantId), null];
            } catch (AuthenticationFailed $failed) {
                return [null, $failed];
            }
        }));

        if ($outcome[1] !== null) {
            throw $outcome[1];
        }

        return $outcome[0];
    }
}
