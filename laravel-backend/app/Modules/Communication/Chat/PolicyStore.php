<?php

declare(strict_types=1);

namespace App\Modules\Communication\Chat;

use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;

/**
 * The tenant's chat policy (R24.1, Kotlin `PolicyStore`): the stored document, or the defaults until the owner saves one.
 *
 * @phpstan-import-type Policy from PolicyEngine
 * @phpstan-import-type Rule from PolicyEngine
 */
final readonly class PolicyStore
{
    public function __construct(private TenantContext $context, private AuditTrail $audit) {}

    /** @return Policy */
    public function current(): array
    {
        $row = TenantDB::table('communication_policy')->first(['doc', 'version']);
        if ($row === null) {
            return PolicyEngine::defaults();
        }
        $doc = json_decode((string) $row->doc, true, 64, JSON_THROW_ON_ERROR);

        return [...self::fromBody(is_array($doc) ? $doc : []), 'version' => (int) $row->version];
    }

    /**
     * @param  Policy  $p
     * @return Policy
     */
    public function save(array $p, ?int $expected): array
    {
        return TenantDB::transaction(function () use ($p, $expected): array {
            $problems = PolicyEngine::problems($p);
            if ($problems !== []) {
                throw new DomainProblem('invalid-policy', 'The chat policy has errors', ['errors' => $problems]);
            }
            $before = $this->current();
            if ($expected !== null) {
                Versioning::check($before['version'], $expected);
            }
            $terms = [];
            foreach ($p['profanityTerms'] as $t) {
                $t = trim($t);
                if ($t !== '') {
                    $terms[$t] = true;
                }
            }
            $doc = [...$p, 'version' => 0, 'profanityTerms' => array_map(strval(...), array_keys($terms))];
            $now = Instant::toDb(Instant::now());
            $user = $this->context->require()->userId;
            $json = json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (TenantDB::table('communication_policy')->exists()) {
                TenantDB::table('communication_policy')->update(['doc' => $json, 'version' => $before['version'] + 1, 'updated_at' => $now, 'updated_by' => $user]);
            } else {
                TenantDB::insert('communication_policy', ['doc' => $json, 'version' => 1, 'updated_at' => $now, 'updated_by' => $user]);
            }
            $this->audit->record('chat.policy.update', 'ChatPolicy', $this->context->tenantId(), ['version' => $before['version']],
                ['rules' => count($p['rules']), 'retentionDays' => $p['retentionDays']]);

            return $this->current();
        });
    }

    /**
     * A policy document from JSON, with the Kotlin defaults for what is missing (Jackson binding).
     *
     * @param  array<array-key, mixed>  $b
     * @return Policy
     */
    public static function fromBody(array $b): array
    {
        $quiet = null;
        if (isset($b['quietHours'])) {
            $q = Binding::object($b['quietHours']);
            $quiet = [
                'from' => Binding::optionalString($q['from'] ?? null), 'to' => Binding::optionalString($q['to'] ?? null),
                'appliesToRoles' => self::strings($q['appliesToRoles'] ?? []),
            ];
        }
        $rules = [];
        foreach (Binding::list($b['rules'] ?? []) as $r) {
            $r = Binding::object($r);
            if (! array_key_exists('senderRole', $r) || ! array_key_exists('recipientRole', $r) || ! array_key_exists('allowed', $r)) {
                throw new MalformedBodyProblem;
            }
            $rules[] = [
                'senderRole' => Binding::string($r['senderRole']), 'recipientRole' => Binding::string($r['recipientRole']), 'allowed' => Binding::bool($r['allowed']),
                'supervised' => Binding::optionalBool($r['supervised'] ?? null) ?? false, 'directAllowed' => Binding::optionalBool($r['directAllowed'] ?? null) ?? true,
                'fromTime' => Binding::optionalString($r['fromTime'] ?? null), 'toTime' => Binding::optionalString($r['toTime'] ?? null),
            ];
        }

        return [
            'enabled' => Binding::optionalBool($b['enabled'] ?? null) ?? true,
            'retentionDays' => Binding::optionalInt($b['retentionDays'] ?? null) ?? 365,
            'quietHours' => $quiet,
            'profanityTerms' => self::strings($b['profanityTerms'] ?? []),
            'profanityAction' => Binding::optionalString($b['profanityAction'] ?? null) ?? 'BLOCK',
            'rules' => $rules,
            'supervisorRoles' => array_key_exists('supervisorRoles', $b) && $b['supervisorRoles'] !== null ? self::strings($b['supervisorRoles']) : ['supervisor'],
            'version' => Binding::optionalInt($b['version'] ?? null) ?? 0,
        ];
    }

    /** @return list<string> */
    private static function strings(mixed $v): array
    {
        return array_map(Binding::string(...), $v === null ? [] : Binding::list($v));
    }
}
