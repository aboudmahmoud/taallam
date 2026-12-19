<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Support;

use App\Modules\Backoffice\Platform\PlatformContext;
use App\Modules\Identity\Api\SupportAccessResolver;
use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\Tenancy\Api\TenantAdministration;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

/**
 * Support access with consent (Kotlin `SupportAccessService`, R33.3). An operator asks; someone of the institution who holds
 * `tenancy:support:consent` approves, and only then can the operator open the institution, for the minutes agreed, with a
 * token that is checked against this table on every request. The institution can end it at any moment.
 *
 * The rows carry the institution's tenant_id. The institution reads and decides them in its own context; the operator's
 * side (asking, listing its platform's requests, opening) runs on the audited platform path, always narrowed to the
 * operator's platform tenant. Allow-listed in `tenancy.system_callers`.
 */
final readonly class SupportAccessService implements SupportAccessResolver
{
    private const string TABLE = 'backoffice_support_session';

    public function __construct(
        private PlatformContext $platform,
        private TenantAdministration $tenants,
        private IdentityApi $identity,
        private NotificationApi $notifications,
        private SystemAccess $system,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /**
     * An institution sees the requests about itself, an operator their platform's.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $rows = $this->platform->isOperator()
            ? $this->operatorRows(static fn ($q) => $q)
            : TenantDB::table(self::TABLE)->latest('requested_at')->limit(200)->get()->all();

        return array_values(array_map($this->dto(...), $rows));
    }

    /**
     * @param  array{tenantId: string, reason: string, durationMinutes: int}  $b
     * @return array<string, mixed>
     */
    public function request(array $b): array
    {
        $this->platform->requireOperator();
        $reason = trim($b['reason']);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw new DomainProblem('reason-required', 'Explain the reason in 10 to 500 characters');
        }
        if ($b['durationMinutes'] < 5 || $b['durationMinutes'] > 240) {
            throw new DomainProblem('invalid-duration', 'Between 5 and 240 minutes');
        }
        if ($this->tenants->summary($b['tenantId']) === null) {
            throw new NotFoundProblem('Tenant', $b['tenantId']);
        }
        $ctx = $this->context->require();
        $me = $ctx->requireUser();
        $id = (string) Str::uuid7();
        $name = mb_substr($this->identity->displayName($me) ?? 'Support', 0, 200);
        $this->system->asPlatform('support access request', fn (): bool => TenantDB::insert(self::TABLE, [
            'id' => $id, 'tenant_id' => $b['tenantId'], 'operator_tenant_id' => $ctx->requireTenant(), 'operator_user_id' => $me, 'operator_name' => $name,
            'reason' => $reason, 'duration_minutes' => $b['durationMinutes'], 'status' => 'PENDING', 'requested_at' => Instant::toDb($this->platform->now()),
        ]));
        $this->audit->record('support-access.request', 'SupportSession', $id, after: ['tenantId' => $b['tenantId'], 'reason' => $reason]);
        $this->system->asSystem($b['tenantId'], 'support access request', function () use ($id, $name, $reason, $b): void {
            $this->audit->record('support-access.requested', 'SupportSession', $id, after: ['operator' => $name, 'reason' => $reason, 'minutes' => $b['durationMinutes']]);
            $this->notifications->notify(new NotificationRequest(
                $this->identity->usersWithRoles(['owner'], null), 'platform.support-requested', NotificationCategory::System,
                ['operator' => $name, 'reason' => $reason, 'minutes' => (string) $b['durationMinutes']], "support-request:{$id}", deepLink: '/support-access',
            ));
        }, $me);

        return $this->dto($this->operatorRow($id) ?? throw new NotFoundProblem('SupportSession', $id));
    }

    /**
     * Approves or rejects a request about the caller's own institution.
     *
     * @return array<string, mixed>
     */
    public function decide(string $id, string $decision, ?string $comment): array
    {
        return TenantDB::transaction(function () use ($id, $decision, $comment): array {
            $s = $this->own($id);
            if ($this->status($s) !== 'PENDING') {
                throw new ConflictProblem('already-decided', 'The request was already decided');
            }
            $approve = match ($decision) {
                'APPROVE' => true,
                'REJECT', 'RETURN' => false,
                default => throw new DomainProblem('invalid-decision', 'APPROVE or REJECT'),
            };
            $now = $this->platform->now();
            TenantDB::table(self::TABLE)->where('id', $id)->where('status', 'PENDING')->update([
                'status' => $approve ? 'APPROVED' : 'REJECTED', 'decided_by' => $this->context->require()->requireUser(),
                'decision_comment' => $comment === null ? null : mb_substr(trim($comment), 0, 500),
                'starts_at' => $approve ? Instant::toDb($now) : null, 'ends_at' => $approve ? Instant::toDb($now->addMinutes((int) $s->duration_minutes)) : null,
            ]);
            $this->audit->record($approve ? 'support-access.approve' : 'support-access.reject', 'SupportSession', $id, after: [
                'operator' => (string) $s->operator_name, 'minutes' => (int) $s->duration_minutes,
            ]);

            return $this->dto($this->own($id));
        });
    }

    /** @return array<string, mixed> */
    public function revoke(string $id): array
    {
        return TenantDB::transaction(function () use ($id): array {
            $s = $this->own($id);
            if ($this->status($s) !== 'ACTIVE') {
                throw new ConflictProblem('not-active', 'Support access is not active');
            }
            TenantDB::table(self::TABLE)->where('id', $id)->update(['status' => 'REVOKED', 'ends_at' => Instant::toDb($this->platform->now())]);
            $this->audit->record('support-access.revoke', 'SupportSession', $id, after: ['operator' => (string) $s->operator_name]);

            return $this->dto($this->own($id));
        });
    }

    /**
     * Opens the institution for the operator who asked. Each call is recorded where the institution can see it.
     *
     * @return array{accessToken: string, expiresIn: int}
     */
    public function open(string $id): array
    {
        $this->platform->requireOperator();
        $me = $this->context->require()->requireUser();
        $s = $this->operatorRow($id);
        if ($s === null || (string) $s->operator_user_id !== $me) {
            throw new NotFoundProblem('SupportSession', $id);
        }
        $status = $this->status($s);
        if ($status === 'PENDING') {
            throw new ForbiddenProblem('consent-required', 'The institution has not approved this request yet');
        }
        if ($status !== 'ACTIVE') {
            throw new ForbiddenProblem('support-access-ended', 'This support access is '.strtolower($status));
        }
        $tenantId = (string) $s->tenant_id;
        $this->context->runWith(new RequestContext(tenantId: $tenantId, userId: $me, supportSessionId: $id), function () use ($id, $s): void {
            $this->audit->record('support-access.open', 'SupportSession', $id, after: ['operator' => (string) $s->operator_name]);
        });

        return $this->identity->issueSupportToken($me, $tenantId, $id, self::instant((string) $s->ends_at), $this->platform->now());
    }

    /** {@see SupportAccessResolver}: the support permissions while the session is approved and not over, else null. */
    public function permissions(string $tenantId, string $supportSessionId, string $operatorUserId): ?array
    {
        $now = Instant::toDb($this->platform->now());
        $active = $this->context->runWith(new RequestContext(tenantId: $tenantId), static fn (): bool => TenantDB::table(self::TABLE)
            ->where('id', $supportSessionId)->where('operator_user_id', $operatorUserId)->where('status', 'APPROVED')
            ->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->exists());

        return $active ? $this->identity->supportPermissions() : null;
    }

    /** A request about the caller's own institution; an operator never decides their own from the platform tenant. */
    private function own(string $id): stdClass
    {
        return TenantDB::table(self::TABLE)->where('id', $id)->first() ?? throw new NotFoundProblem('SupportSession', $id);
    }

    private function operatorRow(string $id): ?stdClass
    {
        return $this->operatorRows(static fn ($q) => $q->where('id', $id))[0] ?? null;
    }

    /**
     * Rows the operator's platform asked for.
     *
     * @param  \Closure(Builder): Builder  $narrow
     * @return list<stdClass>
     */
    private function operatorRows(\Closure $narrow): array
    {
        $platform = $this->context->require()->requireTenant();

        return $this->system->asPlatform('support access', static fn (): array => array_values($narrow(TenantDB::table(self::TABLE)
            ->where('operator_tenant_id', $platform))->latest('requested_at')->limit(200)->get()->all()));
    }

    private function status(stdClass $s): string
    {
        $status = (string) $s->status;
        if ($status !== 'APPROVED') {
            return $status;
        }

        return self::instant((string) $s->ends_at)->greaterThan($this->platform->now()) ? 'ACTIVE' : 'EXPIRED';
    }

    /** @return array<string, mixed> */
    private function dto(stdClass $s): array
    {
        return [
            'id' => (string) $s->id, 'tenantId' => (string) $s->tenant_id, 'platformUserId' => (string) $s->operator_user_id, 'operatorName' => (string) $s->operator_name,
            'reason' => (string) $s->reason, 'durationMinutes' => (int) $s->duration_minutes, 'status' => $this->status($s),
            'approvedBy' => $s->status === 'REJECTED' || $s->decided_by === null ? null : (string) $s->decided_by,
            'requestedAt' => Instant::toJson(self::instant((string) $s->requested_at)),
            'startsAt' => $s->starts_at === null ? null : Instant::toJson(self::instant((string) $s->starts_at)),
            'endsAt' => $s->ends_at === null ? null : Instant::toJson(self::instant((string) $s->ends_at)),
        ];
    }

    private static function instant(string $db): CarbonImmutable
    {
        return CarbonImmutable::parse($db, 'UTC');
    }
}
