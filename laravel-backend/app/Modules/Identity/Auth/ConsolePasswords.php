<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Users\IdentityService;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
use RuntimeException;
use SensitiveParameter;

/**
 * Sets a user's password from the server console (`identity:set-password`): a way in where no SMS provider delivers
 * the sign-in codes yet. Only who can run artisan on the server can use it; every use is audited.
 */
final readonly class ConsolePasswords
{
    public function __construct(
        private TenancyApi $tenancy,
        private SystemAccess $system,
        private IdentityService $identity,
        private PasswordHasher $passwords,
        private AuditTrail $audit,
    ) {}

    /**
     * Returns the user id. Throws a RuntimeException (unknown institution or phone) or a weak-password DomainProblem.
     */
    public function set(string $tenantCode, string $phoneE164, #[SensitiveParameter] string $password): string
    {
        PasswordPolicy::validate($password);
        $tenantId = $this->tenancy->findTenantIdByCode(mb_strtolower(trim($tenantCode)))
            ?? throw new RuntimeException("No institution has the code {$tenantCode}");

        return $this->system->asSystem($tenantId, 'console: identity:set-password', fn (): string => TenantDB::transaction(function () use ($phoneE164, $password): string {
            $user = $this->identity->findByLogin($phoneE164) ?? throw new RuntimeException("No account in this institution has the phone {$phoneE164}");
            $user->password_hash = $this->passwords->hash($password);
            $user->failed_logins = 0;
            $user->locked_until = null;
            $user->save();
            $this->audit->record('auth.password-set-by-console', 'User', $user->id);

            return $user->id;
        }));
    }
}
