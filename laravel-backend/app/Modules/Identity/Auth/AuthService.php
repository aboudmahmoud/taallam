<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Api\OtpSender;
use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Models\OtpPurpose;
use App\Modules\Identity\Models\RefreshToken;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserSession;
use App\Modules\Identity\Models\UserStatus;
use App\Modules\Identity\Tokens\Base64Url;
use App\Modules\Identity\Tokens\TokenService;
use App\Modules\Identity\Users\IdentityService;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\RunMode;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;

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

    private const int QUICK_PER_ROLE = 5;

    private const int OTP_PER_HOUR = 5;

    private const int RESEND_SECONDS = 60;

    private const int OTP_TTL_SECONDS = 5 * 60;

    private const int REFRESH_TTL_DAYS = 30;

    /** Verified when the account does not exist, so a wrong login takes as long as a wrong password. */
    private const string DUMMY_HASH = '$argon2id$v=19$m=16384,t=2,p=1$c29tZXNhbHRzb21lc2FsdA$dGhpc2lzbm90YXJlYWxoYXNodGhpc2lzbm90YXJlYWw';

    public function __construct(
        private TenancyApi $tenancy,
        private TenantContext $context,
        private RunMode $mode,
        private IdentityService $identity,
        private PasswordHasher $passwords,
        private TokenService $tokens,
        private OtpSender $otpSender,
        private AuditTrail $audit,
        private FieldEncryptor $encryptor,
        private StudentActivity $activity,
        private Totp $totp,
    ) {}

    public function loginWithPassword(string $tenantCode, string $login, #[SensitiveParameter] string $password, ?string $totpCode, DeviceInfo $device): TokenPair
    {
        return $this->inTenant($tenantCode, function (string $tenantId) use ($login, $password, $totpCode, $device): TokenPair {
            $now = CarbonImmutable::now();
            $user = $this->identity->findByLogin($login);
            if ($user === null) {
                $this->passwords->verify($password, self::DUMMY_HASH); // equalize timing
                throw new AuthenticationFailed;
            }
            if ($this->isBlocked($user, $now)) {
                throw new AuthenticationFailed('account-locked', 'Account is locked; try again later');
            }
            if (! $this->passwords->verify($password, $user->password_hash)) {
                if ($this->mode->guarded()) {
                    $user->registerFailedLogin($now);
                }
                $user->save();
                $this->audit->record('auth.login-failed', 'User', $user->id);
                throw new AuthenticationFailed;
            }
            $amr = ['pwd'];
            if ($user->mfa_enabled && $this->mode->guarded()) {
                if ($totpCode === null || trim($totpCode) === '') {
                    throw new AuthenticationFailed('mfa-required', 'Two-factor code required');
                }
                $secret = $this->encryptor->decrypt($user->totp_secret);
                if ($secret === null || ! $this->totp->verify($secret, $totpCode)) {
                    $user->registerFailedLogin($now);
                    $user->save();
                    throw new AuthenticationFailed('mfa-invalid', 'Invalid two-factor code');
                }
                $amr[] = 'otp';
            }
            $user->registerSuccessfulLogin($now);
            $user->save();

            return $this->startSession($tenantId, $user, $device, $amr, $now);
        });
    }

    /** Takes as long as a wrong password, for a login nobody has. */
    public function pretendPassword(#[SensitiveParameter] string $password): void
    {
        $this->passwords->verify($password, self::DUMMY_HASH);
    }

    public function requestOtp(string $tenantCode, string $destination, OtpPurpose $purpose, string $locale): OtpIssued
    {
        return $this->inTenant($tenantCode, fn (): OtpIssued => $this->issueOtp($destination, $purpose, $locale));
    }

    /** Issues and sends a code inside the context tenant (also for public flows of other modules). */
    public function issueOtp(string $destination, OtpPurpose $purpose, string $locale): OtpIssued
    {
        $now = CarbonImmutable::now();
        if (preg_match('/^\+[1-9][0-9]{7,14}$/', $destination) !== 1 && ! str_contains($destination, '@')) {
            throw new InvalidArgumentException('Destination must be an E.164 phone or an email');
        }
        if ($this->mode->guarded()
            && OtpChallenge::query()->where('destination', $destination)->where('created_at', '>', $now->subHour())->count() >= self::OTP_PER_HOUR) {
            throw new DomainProblem('rate-limited', 'Too many codes requested; try again later');
        }
        $code = (string) random_int(100000, 999999);
        $challenge = OtpChallenge::query()->create([
            'destination' => $destination,
            'purpose' => $purpose,
            'code_hash' => self::sha256($code),
            'expires_at' => $now->addSeconds(self::OTP_TTL_SECONDS),
        ]);
        // Login codes are sent only to known users, but the answer is the same, so accounts cannot be enumerated.
        $known = $purpose !== OtpPurpose::Login || $this->identity->findByLogin($destination) !== null;
        if ($known) {
            $this->otpSender->send($destination, $code, $purpose->value, $locale);
        }

        return $this->mode->guarded()
            ? new OtpIssued($challenge->id, $challenge->expires_at, self::RESEND_SECONDS)
            : new OtpIssued($challenge->id, $challenge->expires_at, 0, $known ? $code : null);
    }

    /**
     * The accounts the stage mode offers: the first few of every role in the demonstration institutions, owners first (a
     * school has hundreds; the others sign in with their phone). Empty in the other modes.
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
                $rank = array_flip(self::ROLE_PRIORITY);
                foreach (Role::query()->orderBy('id')->get()->sortBy(static fn (Role $r): int => $rank[$r->role_key] ?? count($rank)) as $role) {
                    $shown = 0;
                    // By phone: the people the demonstration is told about have the lowest numbers.
                    $users = UserAccount::query()->whereIn('id', RoleAssignment::query()->where('role_id', $role->id)->select('user_id'))
                        ->orderByRaw('phone_e164 is null, phone_e164')->orderBy('id')->limit(4 * self::QUICK_PER_ROLE)->get();
                    foreach ($users as $user) {
                        // A person with two roles is offered once, in the one a session starts in.
                        if ($this->isBlocked($user, $now) || $this->defaultAssignment($user->id)?->role_id !== $role->id) {
                            continue;
                        }
                        $found[] = new QuickAccount($code, $name, $user->id, $user->display_name, $role->role_key, $role->name);
                        if (++$shown === self::QUICK_PER_ROLE) {
                            break;
                        }
                    }
                }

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

    /** Signs in without credentials: only in the stage mode, and only to {@see self::quickAccounts()}. */
    public function loginQuick(string $tenantCode, string $userId, DeviceInfo $device): TokenPair
    {
        if ($this->mode !== RunMode::Stage || ! in_array($tenantCode, RunMode::stageTenants(), true)) {
            throw new AuthenticationFailed;
        }

        return $this->inTenant($tenantCode, function (string $tenantId) use ($userId, $device): TokenPair {
            $now = CarbonImmutable::now();
            $user = UserAccount::query()->find($userId);
            if ($user === null || $this->isBlocked($user, $now)) {
                throw new AuthenticationFailed;
            }
            $user->registerSuccessfulLogin($now);
            $user->save();

            return $this->startSession($tenantId, $user, $device, ['stage'], $now);
        });
    }

    /** The account as a choice on the sign-in screen, or null when it is closed or has no role `$audience`'s app serves. */
    public function accountIn(string $tenantId, string $userId, ?Audience $audience): ?QuickAccount
    {
        return $this->inTenantId($tenantId, function () use ($tenantId, $userId, $audience): ?QuickAccount {
            $tenant = $this->tenancy->tenantInfo($tenantId);
            $user = UserAccount::query()->find($userId);
            if ($tenant === null || $user === null || $this->isBlocked($user, CarbonImmutable::now())) {
                return null;
            }
            $role = $this->roleOf($this->defaultAssignment($user->id, $audience));

            return $role === null ? null : new QuickAccount($tenant->code, $tenant->name, $user->id, $user->display_name, $role->role_key, $role->name);
        });
    }

    /** Signs in a user whose phone {@see PhoneSignIn} has just proven, in the role `$audience`'s app is for. */
    public function loginProven(string $tenantCode, string $userId, ?Audience $audience, DeviceInfo $device): TokenPair
    {
        return $this->inTenant($tenantCode, function (string $tenantId) use ($userId, $audience, $device): TokenPair {
            $now = CarbonImmutable::now();
            $user = UserAccount::query()->find($userId) ?? throw new AuthenticationFailed;
            if ($this->isBlocked($user, $now)) {
                throw new AuthenticationFailed('account-locked', 'Account is locked; try again later');
            }
            if ($audience !== null && $this->defaultAssignment($user->id, $audience) === null) {
                throw new AuthenticationFailed;
            }
            $user->registerSuccessfulLogin($now);
            $user->save();

            return $this->startSession($tenantId, $user, $device, ['otp'], $now, $audience);
        });
    }

    /** Issues tokens, in the context tenant, for a user another flow has just verified (external learner signup). */
    public function issueInTenant(string $userId, DeviceInfo $device): TokenPair
    {
        $user = UserAccount::query()->find($userId) ?? throw new AuthenticationFailed;

        return $this->startSession($this->context->require()->requireTenant(), $user, $device, ['otp'], CarbonImmutable::now());
    }

    /** Verifies and consumes a code in the context tenant; returns the destination it was sent to. */
    public function verifyOtp(string $challengeId, string $code, OtpPurpose $purpose): string
    {
        $now = CarbonImmutable::now();
        $challenge = OtpChallenge::query()->find($challengeId);
        if ($challenge === null || $challenge->purpose !== $purpose || ! $challenge->usable($now)) {
            throw new AuthenticationFailed('otp-invalid', 'Invalid or expired code');
        }
        $challenge->attempts++;
        if (! hash_equals($challenge->code_hash, self::sha256($code))) {
            $challenge->save();
            throw new AuthenticationFailed('otp-invalid', 'Invalid or expired code');
        }
        $challenge->consumed_at = $now;
        $challenge->save();

        return $challenge->destination;
    }

    public function loginWithOtp(string $tenantCode, string $challengeId, string $code, DeviceInfo $device): TokenPair
    {
        return $this->inTenant($tenantCode, function (string $tenantId) use ($challengeId, $code, $device): TokenPair {
            $destination = $this->verifyOtp($challengeId, $code, OtpPurpose::Login);
            $user = $this->identity->findByLogin($destination) ?? throw new AuthenticationFailed;
            $now = CarbonImmutable::now();
            if ($this->isBlocked($user, $now)) {
                throw new AuthenticationFailed('account-locked', 'Account is locked; try again later');
            }
            $user->registerSuccessfulLogin($now);
            $user->save();

            return $this->startSession($tenantId, $user, $device, ['otp'], $now);
        });
    }

    /** Rotates a refresh token; a token used twice means it was stolen, so the whole session ends. */
    public function refresh(string $tenantCode, #[SensitiveParameter] string $refreshToken): TokenPair
    {
        return $this->inTenant($tenantCode, function (string $tenantId) use ($refreshToken): TokenPair {
            $now = CarbonImmutable::now();
            $stored = RefreshToken::query()->where('token_hash', self::sha256($refreshToken))->first()
                ?? throw new AuthenticationFailed('invalid-grant', 'Invalid refresh token');
            $session = UserSession::query()->find($stored->session_id) ?? throw new AuthenticationFailed('invalid-grant', 'Invalid refresh token');
            if ($stored->used_at !== null) {
                // Reuse of a rotated token: assume theft and revoke the whole session family.
                $session->revoke($now);
                $session->save();
                $this->audit->record('auth.refresh-reuse-detected', 'UserSession', $session->id);
                throw new AuthenticationFailed('invalid-grant', 'Invalid refresh token');
            }
            if (! $session->isValid($now) || $stored->expires_at->isBefore($now)) {
                throw new AuthenticationFailed('invalid-grant', 'Invalid refresh token');
            }
            $stored->used_at = $now;
            $stored->save();
            $session->last_seen_at = $now;
            $session->expires_at = $now->addDays(self::REFRESH_TTL_DAYS);
            $user = UserAccount::withTrashed()->find($session->user_id) ?? throw new AuthenticationFailed;
            if ($user->status === UserStatus::Disabled) {
                throw new AuthenticationFailed('account-locked', 'Account is disabled');
            }
            $active = $session->active_assignment_id === null ? null : RoleAssignment::query()->find($session->active_assignment_id);
            $assignment = $active !== null && $active->isActiveOn($now) ? $active : $this->defaultAssignment($user->id);
            $session->active_assignment_id = $assignment?->id;
            $session->save();

            return $this->issuePair($tenantId, $user, $session, $stored->family_id, ['rt'], $now);
        });
    }

    /** Switches the session to another role assignment of the caller and issues tokens for it. */
    public function switchContext(string $assignmentId): TokenPair
    {
        $context = $this->context->require();

        return TenantDB::transaction(function () use ($context, $assignmentId): TokenPair {
            $now = CarbonImmutable::now();
            $session = ($context->sessionId === null ? null : UserSession::query()->find($context->sessionId)) ?? throw new AuthenticationFailed;
            $assignment = RoleAssignment::query()->find($assignmentId);
            if ($assignment === null || $assignment->user_id !== $context->requireUser() || ! $assignment->isActiveOn($now)) {
                throw new DomainProblem('not-found', 'Assignment not found');
            }
            $session->active_assignment_id = $assignment->id;
            $session->save();
            $user = UserAccount::query()->findOrFail($context->requireUser());
            $this->audit->record('auth.context-switched', 'RoleAssignment', $assignment->id);

            return $this->issuePair($context->requireTenant(), $user, $session, (string) Str::uuid7(), ['ctx'], $now);
        });
    }

    /** Ends one of the caller's own sessions (another device). */
    public function revokeSession(string $sessionId): void
    {
        $userId = $this->context->require()->requireUser();
        TenantDB::transaction(static function () use ($sessionId, $userId): void {
            $session = UserSession::query()->find($sessionId);
            if ($session === null || $session->user_id !== $userId) {
                throw new DomainProblem('not-found', 'Session not found');
            }
            $session->revoke(CarbonImmutable::now());
            $session->save();
        });
    }

    /** @return list<UserSession> the caller's open sessions */
    public function mySessions(): array
    {
        return array_values(UserSession::query()
            ->where('user_id', $this->context->require()->requireUser())
            ->whereNull('revoked_at')->where('expires_at', '>', CarbonImmutable::now())
            ->orderBy('id')->get()->all());
    }

    /** Ends the caller's session (its access token stops working at once). */
    public function logout(): void
    {
        $sessionId = $this->context->require()->sessionId;
        if ($sessionId === null) {
            return;
        }
        TenantDB::transaction(static function () use ($sessionId): void {
            $session = UserSession::query()->find($sessionId);
            if ($session !== null) {
                $session->revoke(CarbonImmutable::now());
                $session->save();
            }
        });
    }

    public function changePassword(#[SensitiveParameter] string $current, #[SensitiveParameter] string $new): void
    {
        TenantDB::transaction(function () use ($current, $new): void {
            $user = $this->identity->getUser($this->context->require()->requireUser());
            if (! $this->passwords->verify($current, $user->password_hash)) {
                throw new AuthenticationFailed;
            }
            PasswordPolicy::validate($new);
            $user->password_hash = $this->passwords->hash($new);
            $user->save();
            $this->audit->record('auth.password-changed', 'User', $user->id);
        });
    }

    /**
     * Opens a session for a verified user and issues its first tokens.
     *
     * @param  list<string>  $amr
     */
    private function startSession(string $tenantId, UserAccount $user, DeviceInfo $device, array $amr, CarbonImmutable $now, ?Audience $audience = null): TokenPair
    {
        $assignment = $this->defaultAssignment($user->id, $audience);
        $session = UserSession::query()->create([
            'user_id' => $user->id,
            'device_id' => $device->deviceId,
            'device_name' => $device->deviceName,
            'ip' => $device->ip,
            'active_assignment_id' => $assignment?->id,
            'expires_at' => $now->addDays(self::REFRESH_TTL_DAYS),
            'last_seen_at' => $now,
        ]);
        $this->audit->record('auth.login', 'User', $user->id, after: ['amr' => $amr, 'device' => $device->deviceName]);
        $pair = $this->issuePair($tenantId, $user, $session, (string) Str::uuid7(), $amr, $now);
        $needsMfa = $this->mode->guarded() && ! $user->mfa_enabled && $assignment !== null
            && (Role::withTrashed()->find($assignment->role_id)->requires_mfa ?? false);

        return $pair->withMfaEnrollmentRequired($needsMfa);
    }

    /** @param list<string> $amr */
    private function issuePair(string $tenantId, UserAccount $user, UserSession $session, string $familyId, array $amr, CarbonImmutable $now): TokenPair
    {
        $active = $session->active_assignment_id === null ? null : RoleAssignment::withTrashed()->find($session->active_assignment_id);
        if ($active?->scope_id !== null && Role::withTrashed()->find($active->role_id)?->role_key === 'student') {
            $this->activity->record($tenantId, $active->scope_id, $now);
        }
        $refresh = Base64Url::encode(random_bytes(32));
        RefreshToken::query()->create([
            'session_id' => $session->id,
            'family_id' => $familyId,
            'token_hash' => self::sha256($refresh),
            'expires_at' => $now->addDays(self::REFRESH_TTL_DAYS),
        ]);
        $access = $this->tokens->issueAccessToken($user->id, $tenantId, $session->active_assignment_id, $session->id, $amr, $now->toDateTimeImmutable());

        return new TokenPair($access->value, $refresh, $access->expiresInSeconds, $session->active_assignment_id);
    }

    /** Lowercase hex SHA-256 of the UTF-8 text, as Kotlin `AuthService.sha256` (codes, refresh tokens, phones). */
    public static function sha256(string $text): string
    {
        return hash('sha256', $text);
    }

    private function roleOf(?RoleAssignment $assignment): ?Role
    {
        return $assignment === null ? null : Role::withTrashed()->find($assignment->role_id);
    }

    /**
     * Resolves the tenant from its public code and runs `$block` in it; a suspended or archived
     * institution cannot sign in.
     *
     * @template T
     *
     * @param  Closure(string): T  $block
     * @return T
     */
    private function inTenant(string $tenantCode, Closure $block): mixed
    {
        $tenantId = $this->tenancy->findTenantIdByCode($tenantCode) ?? throw new AuthenticationFailed;
        if (in_array($this->tenancy->tenantInfo($tenantId)?->status, ['SUSPENDED', 'ARCHIVED'], true)) {
            throw new AuthenticationFailed('tenant-suspended', "This institution's access is suspended");
        }

        return $this->inTenantId($tenantId, $block);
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
