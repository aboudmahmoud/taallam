<?php

declare(strict_types=1);

namespace App\Modules\Nursery\Pickups;

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\Identity\Api\OtpSender;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\Nursery\Support\NurseryAccess;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use stdClass;

/**
 * R31.2 pickup verification (Kotlin `PickupService`): the authorized list, plus a one-time code or the person's photo,
 * checked by staff at the gate.
 *
 * @phpstan-type Person array{id: string, studentId: string, fullName: string, relation: string|null, phone: string, photoFileId: string|null, validTo: string|null, source: string}
 * @phpstan-type AuthorizationInput array{studentId: string, fullName: string, relation: string|null, phone: string, photoFileId: string|null, validTo: CarbonImmutable|null}
 * @phpstan-type PickupInput array{studentId: string, authorizationId: string|null, method: string, code: string|null}
 */
final readonly class PickupService
{
    public const int CODE_MINUTES = 30;

    private string $key;

    public function __construct(
        private NurseryAccess $access,
        private PeopleApi $people,
        private FilesApi $files,
        private OtpSender $otp,
        private NotificationApi $notifications,
        private TenantContext $context,
        private AuditTrail $audit,
        FieldEncryptor $enc,
    ) {
        $this->key = $enc->derivedKey('nursery-pickup');
    }

    /** @return list<Person> */
    public function list(string $studentId): array
    {
        $this->access->requireChild($studentId);

        return $this->authorized($studentId);
    }

    /**
     * @param  AuthorizationInput  $b
     * @return Person
     */
    public function add(array $b): array
    {
        $this->access->requireChild($b['studentId']);
        $name = trim($b['fullName']);
        if ($name === '' || mb_strlen($b['fullName']) > 120) {
            throw new DomainProblem('name-required', "Enter the person's name");
        }
        if (preg_match('/^\+[1-9][0-9]{7,14}$/', $b['phone']) !== 1) {
            throw new DomainProblem('invalid-phone', 'Use the international form, like +201001234567');
        }
        if ($b['validTo'] !== null && $b['validTo']->lessThan($this->access->today())) {
            throw new DomainProblem('invalid-dates', 'The date is in the past');
        }
        if ($b['photoFileId'] !== null) {
            $this->files->requireOwnReadyFile($b['photoFileId'], FilePurpose::NurseryPhoto);
        }
        $id = (string) Str::uuid7();
        $relation = $b['relation'] === null ? null : trim($b['relation']);
        TenantDB::transaction(function () use ($b, $id, $name, $relation): void {
            TenantDB::insert('nursery_pickup_authorization', [
                'id' => $id, 'student_id' => $b['studentId'], 'full_name' => $name, 'relation' => $relation, 'phone' => $b['phone'], 'photo_file_id' => $b['photoFileId'],
                'valid_to' => $b['validTo']?->toDateString(), 'created_at' => Instant::toDb($this->access->now()), 'created_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('nursery.pickup.authorize', 'PickupAuthorization', $id, after: ['studentId' => $b['studentId'], 'fullName' => $name, 'validTo' => $b['validTo']?->toDateString()]);
        });

        return [
            'id' => $id, 'studentId' => $b['studentId'], 'fullName' => $b['fullName'], 'relation' => $b['relation'], 'phone' => $b['phone'], 'photoFileId' => $b['photoFileId'],
            'validTo' => $b['validTo']?->toDateString(), 'source' => 'ADDED',
        ];
    }

    public function revoke(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $student = TenantDB::table('nursery_pickup_authorization')->where('id', $id)->whereNull('revoked_at')->value('student_id');
            if (! is_string($student)) {
                throw new NotFoundProblem('PickupAuthorization', $id);
            }
            $this->access->requireChild($student);
            TenantDB::table('nursery_pickup_authorization')->where('id', $id)->update(['revoked_at' => Instant::toDb($this->access->now())]);
            $this->audit->record('nursery.pickup.revoke', 'PickupAuthorization', $id, after: ['studentId' => $student]);
        });
    }

    /**
     * Sends a six-digit code to the authorized person's own phone. A new code replaces the last one. The code is shown only
     * to the guardian who asked for it; everyone else learns only that it was sent.
     *
     * @return array{expiresAt: string, code: string|null}
     */
    public function sendCode(string $studentId, string $authorizationId): array
    {
        [$person, $code, $expires] = TenantDB::transaction(function () use ($studentId, $authorizationId): array {
            $this->access->requireChild($studentId);
            $person = $this->person($studentId, $authorizationId) ?? throw new NotFoundProblem('PickupAuthorization', $authorizationId);
            $now = $this->access->now();
            $recent = TenantDB::table('nursery_pickup_code')->where('student_id', $studentId)->where('created_at', '>', Instant::toDb($now->subHour()))->count();
            if ($recent >= 5) {
                throw new DomainProblem('too-many-codes', 'Too many codes were requested. Try again later');
            }
            $code = sprintf('%06d', random_int(0, 999_999));
            $expires = $now->addMinutes(self::CODE_MINUTES);
            TenantDB::table('nursery_pickup_code')->where('student_id', $studentId)->where('authorization_id', $authorizationId)->whereNull('used_at')
                ->where('expires_at', '>', Instant::toDb($now))->update(['expires_at' => Instant::toDb($now)]);
            TenantDB::insert('nursery_pickup_code', [
                'id' => (string) Str::uuid7(), 'student_id' => $studentId, 'authorization_id' => $authorizationId, 'code_hash' => $this->hash($studentId, $authorizationId, $code),
                'expires_at' => Instant::toDb($expires), 'created_at' => Instant::toDb($now),
            ]);
            $this->audit->record('nursery.pickup.code-sent', 'Student', $studentId, after: ['authorizationId' => $authorizationId]);

            return [$person, $code, $expires];
        });
        $this->otp->send($person['phone'], $code, 'PICKUP', 'ar');

        return ['expiresAt' => Instant::toJson($expires), 'code' => $this->access->isFamily() ? $code : null];
    }

    /**
     * Releases the child to an authorized person. OTP and QR check the one-time code (the QR carries the same code); PHOTO
     * is the staff member's word that the person matches the photo on file. Refusals are recorded.
     *
     * @param  PickupInput  $b
     * @return array{id: string, studentId: string, personName: string, method: string, at: string}
     */
    public function verify(array $b): array
    {
        // A wrong code is counted in a transaction of its own, which commits before the refusal.
        $refusal = TenantDB::transaction(fn (): ?array => $this->check($b));
        if ($refusal !== null) {
            $this->audit->record('nursery.pickup.refused', 'Student', $b['studentId'], after: ['authorizationId' => $b['authorizationId'], 'method' => $b['method'], 'reason' => $refusal[0]]);
            throw new ForbiddenProblem($refusal[0], $refusal[1]);
        }

        return TenantDB::transaction(fn (): array => $this->release($b));
    }

    /** @return list<array{id: string, studentId: string, personName: string, method: string, at: string}> */
    public function pickups(?CarbonImmutable $day): array
    {
        $rows = TenantDB::table('nursery_pickup')->where('on_day', ($day ?? $this->access->today())->toDateString())->orderByDesc('at')->get()->all();

        return array_values(array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'studentId' => (string) $r->student_id, 'personName' => (string) $r->person_name, 'method' => (string) $r->method,
            'at' => Instant::toJson(CarbonImmutable::parse((string) $r->at, 'UTC')),
        ], array_filter($rows, fn (stdClass $r): bool => $this->access->sees((string) $r->student_id))));
    }

    /** @return list<Person> */
    private function authorized(string $studentId): array
    {
        $out = array_map(static fn (array $g): array => [
            'id' => $g['guardianId'], 'studentId' => $studentId, 'fullName' => (string) ($g['fullName']['ar'] ?? ''), 'relation' => $g['relation'], 'phone' => $g['phone'],
            'photoFileId' => null, 'validTo' => null, 'source' => 'GUARDIAN',
        ], $this->people->pickupGuardians($studentId));
        $added = TenantDB::table('nursery_pickup_authorization')->where('student_id', $studentId)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $this->access->today()->toDateString()))->oldest()->get()->all();
        foreach ($added as $r) {
            $out[] = [
                'id' => (string) $r->id, 'studentId' => $studentId, 'fullName' => (string) $r->full_name, 'relation' => $r->relation, 'phone' => (string) $r->phone,
                'photoFileId' => $r->photo_file_id === null ? null : (string) $r->photo_file_id, 'validTo' => $r->valid_to === null ? null : substr((string) $r->valid_to, 0, 10),
                'source' => 'ADDED',
            ];
        }

        return $out;
    }

    /** @return Person|null */
    private function person(string $studentId, ?string $authorizationId): ?array
    {
        foreach ($this->authorized($studentId) as $p) {
            if ($p['id'] === $authorizationId) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Why the pickup is refused, or null.
     *
     * @param  PickupInput  $b
     * @return array{0: string, 1: string}|null
     */
    private function check(array $b): ?array
    {
        $this->access->requireChild($b['studentId']);
        if (! in_array($b['method'], ['OTP', 'QR', 'PHOTO'], true)) {
            throw new DomainProblem('invalid-method', 'OTP, QR or PHOTO');
        }
        $person = $this->person($b['studentId'], $b['authorizationId']);
        if ($person === null || $b['authorizationId'] === null) {
            return ['not-authorized', 'This person is not authorized to collect the child'];
        }
        if ($b['method'] === 'PHOTO') {
            return $person['photoFileId'] === null ? ['no-photo', 'There is no photo of this person on file; use a code'] : null;
        }
        $row = TenantDB::table('nursery_pickup_code')->where('student_id', $b['studentId'])->where('authorization_id', $b['authorizationId'])->whereNull('used_at')
            ->where('expires_at', '>', Instant::toDb($this->access->now()))->latest()->limit(1)->lockForUpdate()->first();
        if ($row === null) {
            return ['code-expired', 'There is no valid code. Send a new one'];
        }
        if ((int) $row->attempts >= 5) {
            return ['code-locked', 'Too many wrong codes. Send a new one'];
        }
        if (! hash_equals((string) $row->code_hash, $this->hash($b['studentId'], $b['authorizationId'], trim((string) $b['code'])))) {
            TenantDB::table('nursery_pickup_code')->where('id', $row->id)->increment('attempts');

            return ['wrong-code', 'The code is not correct'];
        }

        return null;
    }

    /**
     * @param  PickupInput  $b
     * @return array{id: string, studentId: string, personName: string, method: string, at: string}
     */
    private function release(array $b): array
    {
        $person = $this->person($b['studentId'], $b['authorizationId']) ?? throw new NotFoundProblem('PickupAuthorization', (string) $b['authorizationId']);
        $now = $this->access->now();
        if ($b['method'] !== 'PHOTO' && TenantDB::table('nursery_pickup_code')->where('student_id', $b['studentId'])->where('authorization_id', $b['authorizationId'])
            ->whereNull('used_at')->where('expires_at', '>', Instant::toDb($now))->where('code_hash', $this->hash($b['studentId'], (string) $b['authorizationId'], trim((string) $b['code'])))
            ->update(['used_at' => Instant::toDb($now)]) === 0) {
            throw new ConflictProblem('code-used', 'The code was just used');
        }
        $id = (string) Str::uuid7();
        $added = TenantDB::insertOrIgnore('nursery_pickup', [
            'id' => $id, 'student_id' => $b['studentId'], 'authorization_id' => $b['authorizationId'], 'person_name' => $person['fullName'], 'method' => $b['method'],
            'on_day' => $this->access->today()->toDateString(), 'at' => Instant::toDb($now), 'verified_by' => $this->context->require()->requireUser(),
        ]);
        if ($added === 0) {
            throw new ConflictProblem('already-picked-up', 'The child was already collected today');
        }
        $name = (string) ($this->access->names([$b['studentId']])[$b['studentId']]['ar'] ?? '');
        $this->notifications->notify(new NotificationRequest(
            $this->people->guardianUsers([$b['studentId']])[$b['studentId']] ?? [], 'nursery.picked-up', NotificationCategory::Nursery,
            ['student.name' => $name, 'person' => $person['fullName'], 'time' => $now->setTimezone($this->access->zone())->format('H:i')], "nursery-pickup:{$id}",
            deepLink: "/nursery/{$b['studentId']}", payload: ['studentId' => $b['studentId']],
        ));
        $this->audit->record('nursery.pickup.release', 'Student', $b['studentId'], after: ['pickupId' => $id, 'person' => $person['fullName'], 'method' => $b['method']]);

        return ['id' => $id, 'studentId' => $b['studentId'], 'personName' => $person['fullName'], 'method' => $b['method'], 'at' => Instant::toJson($now)];
    }

    private function hash(string $student, string $authorization, string $code): string
    {
        return hash_hmac('sha256', "{$student}|{$authorization}|{$code}", $this->key);
    }
}
