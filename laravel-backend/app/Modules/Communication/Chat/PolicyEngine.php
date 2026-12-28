<?php

declare(strict_types=1);

namespace App\Modules\Communication\Chat;

/**
 * The chat policy engine (R24.1, Kotlin `PolicyEngine`, pure). Roles are role keys; `*` in a rule matches any role. A
 * pair of users may talk when some rule for the sender's role and one of the recipient's roles allows it at the given
 * school-local time; with no matching rule the answer is no. Time windows may cross midnight ("21:00"–"07:00").
 *
 * @phpstan-type Rule array{senderRole: string, recipientRole: string, allowed: bool, supervised: bool, directAllowed: bool, fromTime: string|null, toTime: string|null}
 * @phpstan-type QuietHours array{from: string|null, to: string|null, appliesToRoles: list<string>}
 * @phpstan-type Policy array{enabled: bool, retentionDays: int, quietHours: QuietHours|null, profanityTerms: list<string>, profanityAction: string, rules: list<Rule>, supervisorRoles: list<string>, version: int}
 */
final class PolicyEngine
{
    public const array STAFF = ['owner', 'branch-manager', 'supervisor', 'teacher', 'accountant', 'registrar'];

    public const array PROFANITY_ACTIONS = ['BLOCK', 'MASK', 'FLAG'];

    private const string TIME = '/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d)(?:\.\d{1,9})?)?$/';

    /**
     * The defaults every school starts with; the owner edits them (R24.1).
     *
     * @return Policy
     */
    public static function defaults(): array
    {
        $rules = [];
        foreach (self::STAFF as $s) {
            foreach (self::STAFF as $r) {
                $rules[] = self::rule($s, $r);
            }
        }
        foreach (self::STAFF as $s) {
            $rules[] = self::rule($s, 'parent');
            $rules[] = self::rule($s, 'student', supervised: $s === 'teacher');
            $rules[] = self::rule($s, 'external-learner', supervised: $s === 'teacher');
        }
        $rules[] = self::rule('parent', 'teacher', from: '07:00', to: '21:00');
        foreach (['owner', 'branch-manager', 'supervisor', 'accountant', 'registrar'] as $r) {
            $rules[] = self::rule('parent', $r);
        }
        $rules[] = self::rule('student', 'teacher', supervised: true, from: '07:00', to: '21:00');
        $rules[] = self::rule('student', 'supervisor');
        $rules[] = self::rule('external-learner', 'teacher', supervised: true, from: '07:00', to: '21:00');
        // Classmates meet in class groups, not in private.
        $rules[] = self::rule('student', 'student', direct: false);
        $rules[] = self::rule('parent', 'parent', direct: false);

        return [
            'enabled' => true, 'retentionDays' => 365, 'quietHours' => ['from' => '22:00', 'to' => '06:00', 'appliesToRoles' => ['student']],
            'profanityTerms' => [], 'profanityAction' => 'BLOCK', 'rules' => $rules, 'supervisorRoles' => ['supervisor'], 'version' => 0,
        ];
    }

    /**
     * May a user with $senderRole write directly (one to one) to a user holding $recipientRoles?
     *
     * @param  Policy  $policy
     * @param  list<string>  $recipientRoles
     * @param  int  $now  seconds since midnight, school time
     */
    public static function direct(array $policy, string $senderRole, array $recipientRoles, int $now): Decision
    {
        return self::pair($policy, $senderRole, $recipientRoles, $now, true);
    }

    /**
     * May the sender be in a group with this member (R24.1 still applies, but direct-only limits do not)?
     *
     * @param  Policy  $policy
     * @param  list<string>  $recipientRoles
     */
    public static function group(array $policy, string $senderRole, array $recipientRoles, int $now): Decision
    {
        return self::pair($policy, $senderRole, $recipientRoles, $now, false);
    }

    /**
     * Whether the sender may post at all now (quiet hours for their role).
     *
     * @param  Policy  $policy
     */
    public static function canPostNow(array $policy, string $senderRole, int $now): Decision
    {
        if (! $policy['enabled']) {
            return Decision::denied('chat-disabled');
        }

        return self::quiet($policy, $senderRole, $now) ?? new Decision(true);
    }

    /** $from inclusive, $to exclusive; a window that ends before it starts crosses midnight; no window means always. */
    public static function within(?string $from, ?string $to, int $now): bool
    {
        if ($from === null || trim($from) === '' || $to === null || trim($to) === '') {
            return true;
        }
        $f = self::seconds($from);
        $t = self::seconds($to);

        return $f <= $t ? $now >= $f && $now < $t : $now >= $f || $now < $t;
    }

    /** "HH:mm[:ss[.fff]]" as seconds since midnight. */
    public static function seconds(string $time): int
    {
        if (preg_match(self::TIME, $time, $m) !== 1) {
            throw new \InvalidArgumentException("Invalid time {$time}");
        }

        return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ($m[3] ?? 0);
    }

    public static function validTime(string $time): bool
    {
        return preg_match(self::TIME, $time) === 1;
    }

    /**
     * Problems of a policy document before it is saved, as field → code.
     *
     * @param  Policy  $p
     * @return array<string, string>
     */
    public static function problems(array $p): array
    {
        $out = [];
        if ($p['retentionDays'] < 30) {
            $out['retentionDays'] = 'too-short';
        }
        if (! in_array($p['profanityAction'], self::PROFANITY_ACTIONS, true)) {
            $out['profanityAction'] = 'invalid';
        }
        $time = static function (string $field, ?string $v) use (&$out): void {
            if ($v !== null && ! self::validTime($v)) {
                $out[$field] = 'invalid-time';
            }
        };
        $time('quietHours.from', $p['quietHours']['from'] ?? null);
        $time('quietHours.to', $p['quietHours']['to'] ?? null);
        foreach ($p['rules'] as $i => $r) {
            if (trim($r['senderRole']) === '' || trim($r['recipientRole']) === '') {
                $out["rules[{$i}]"] = 'role-required';
            }
            $time("rules[{$i}].fromTime", $r['fromTime']);
            $time("rules[{$i}].toTime", $r['toTime']);
        }
        if (count($p['profanityTerms']) > 2000) {
            $out['profanityTerms'] = 'too-many';
        }

        return $out;
    }

    /**
     * @param  Policy  $policy
     * @param  list<string>  $recipientRoles
     */
    private static function pair(array $policy, string $senderRole, array $recipientRoles, int $now, bool $direct): Decision
    {
        if (! $policy['enabled']) {
            return Decision::denied('chat-disabled');
        }
        $quiet = self::quiet($policy, $senderRole, $now);
        if ($quiet !== null) {
            return $quiet;
        }
        $candidates = array_values(array_filter($policy['rules'], static function (array $r) use ($senderRole, $recipientRoles): bool {
            if (! self::matches($r['senderRole'], $senderRole)) {
                return false;
            }

            return array_any($recipientRoles, fn (string $role): bool => self::matches($r['recipientRole'], $role));
        }));
        if ($candidates === []) {
            return Decision::denied();
        }
        $usable = array_values(array_filter($candidates, static fn (array $r): bool => $r['allowed'] && (! $direct || $r['directAllowed'])));
        if ($usable === []) {
            $anyAllowed = array_filter($candidates, static fn (array $r): bool => $r['allowed']) !== [];

            return Decision::denied($direct && $anyAllowed ? 'chat-direct-not-allowed' : 'chat-policy-denied');
        }
        $inHours = array_values(array_filter($usable, static fn (array $r): bool => self::within($r['fromTime'], $r['toTime'], $now)));
        if ($inHours === []) {
            return Decision::denied('chat-outside-hours');
        }

        // Prefer an unsupervised permission; supervision applies when every usable rule asks for it.
        return new Decision(true, array_filter($inHours, static fn (array $r): bool => ! $r['supervised']) === []);
    }

    /** @param Policy $policy */
    private static function quiet(array $policy, string $role, int $now): ?Decision
    {
        $q = $policy['quietHours'];
        if ($q === null || $q['from'] === null || $q['to'] === null) {
            return null;
        }
        if (array_filter($q['appliesToRoles'], static fn (string $r): bool => self::matches($r, $role)) === []) {
            return null;
        }

        return self::within($q['from'], $q['to'], $now) ? Decision::denied('chat-quiet-hours') : null;
    }

    private static function matches(string $pattern, string $role): bool
    {
        return $pattern === '*' || $pattern === $role;
    }

    /** @return Rule */
    private static function rule(string $s, string $r, bool $supervised = false, bool $direct = true, ?string $from = null, ?string $to = null): array
    {
        return ['senderRole' => $s, 'recipientRole' => $r, 'allowed' => true, 'supervised' => $supervised, 'directAllowed' => $direct, 'fromTime' => $from, 'toTime' => $to];
    }
}
