<?php

declare(strict_types=1);

namespace App\Platform\Sync;

use App\Platform\Http\Problems\AccessDeniedProblem;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\InvalidRequestProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Http\Problems\ProblemException;
use App\Platform\Http\Problems\StaleVersionProblem;
use App\Platform\Security\PermissionMatcher;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Runs pulls and op batches (Kotlin `SyncService`). Each op runs in its own transaction, is authorized with its handler's
 * permission and is recorded per (tenant, user, op id): a replay returns DUPLICATE with the first outcome, whatever
 * happened since.
 *
 * @phpstan-type OpResult array{opId: string, status: string, result: mixed, problem: array{status: int, code: string, detail: string|null}|null, serverVersion: mixed}
 */
final readonly class SyncService
{
    public const string TABLE = 'platform_sync_op';

    /** @var array<string, SyncCollection> */
    private array $collections;

    /** @var array<string, SyncOpHandler> */
    private array $handlers;

    /**
     * @param  iterable<SyncCollection>  $collections
     * @param  iterable<SyncOpHandler>  $handlers
     */
    public function __construct(iterable $collections, iterable $handlers, private TenantContext $context)
    {
        $c = [];
        foreach ($collections as $collection) {
            $c[$collection->name()] = $collection;
        }
        $h = [];
        foreach ($handlers as $handler) {
            $h[$handler->type()] = $handler;
        }
        $this->collections = $c;
        $this->handlers = $h;
    }

    public function pull(string $collection, ?string $since, int $limit): SyncPage
    {
        $c = $this->collections[$collection] ?? throw new DomainProblem('unsupported-collection', "Collection {$collection} is not available for sync yet");
        $permission = $c->permission();
        if ($permission !== null && ! PermissionMatcher::anyMatches($this->context->require()->permissions, $permission)) {
            throw new AccessDeniedProblem($permission);
        }

        return $c->pull($since, max(1, min(500, $limit)));
    }

    /**
     * @param  list<SyncOpCommand>  $ops
     * @return list<OpResult>
     */
    public function push(array $ops): array
    {
        if (count($ops) > 100) {
            throw new DomainProblem('too-many-ops', 'Send at most 100 operations per batch');
        }
        $user = $this->context->require()->requireUser();
        $out = [];
        foreach ($ops as $op) {
            $previous = $this->previous($user, $op->opId);
            if ($previous !== null) {
                $out[] = $previous;

                continue;
            }
            $result = $this->run($op);
            TenantDB::insertOrIgnore(self::TABLE, [
                'user_id' => $user, 'op_id' => $op->opId, 'op_type' => mb_substr($op->type, 0, 100), 'status' => $result['status'],
                'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            ]);
            $out[] = $result;
        }

        return $out;
    }

    /** @return OpResult */
    private function run(SyncOpCommand $op): array
    {
        $handler = $this->handlers[$op->type] ?? null;
        if ($handler === null) {
            return self::rejected($op, 422, 'unsupported-op', "Operation {$op->type} is not supported");
        }
        if (! PermissionMatcher::anyMatches($this->context->require()->permissions, $handler->permission())) {
            return self::rejected($op, 403, 'forbidden', "Missing permission {$handler->permission()}");
        }
        try {
            $outcome = TenantDB::transaction(static fn (): SyncOutcome => $handler->apply($op));

            return $outcome->applied
                ? ['opId' => $op->opId, 'status' => 'APPLIED', 'result' => $outcome->value, 'problem' => null, 'serverVersion' => null]
                : ['opId' => $op->opId, 'status' => 'CONFLICT', 'result' => null, 'problem' => null, 'serverVersion' => $outcome->value];
        } catch (NotFoundProblem $e) {
            return self::rejected($op, 404, 'not-found', $e->getMessage());
        } catch (AccessDeniedProblem $e) {
            return self::rejected($op, 403, 'forbidden', $e->getMessage());
        } catch (StaleVersionProblem) {
            return self::rejected($op, 412, 'stale-version', 'The record was changed by someone else');
        } catch (MalformedBodyProblem) {
            return self::rejected($op, 400, 'malformed-payload', 'The operation payload is malformed');
        } catch (InvalidRequestProblem $e) {
            return self::rejected($op, 400, 'invalid-request', $e->getMessage());
        } catch (ConflictProblem $e) {
            return self::rejected($op, 409, $e->problemCode(), $e->getMessage());
        } catch (DomainProblem $e) {
            // As in Kotlin, every other domain rule (ForbiddenProblem included) rejects with 422 and its code.
            return self::rejected($op, 422, $e->problemCode(), $e->getMessage());
        } catch (ProblemException $e) {
            return self::rejected($op, $e->status(), $e->problemCode(), $e->getMessage());
        } catch (UniqueConstraintViolationException) {
            return self::rejected($op, 409, 'integrity-violation', 'The change conflicts with existing data');
        }
    }

    /** @return OpResult */
    private static function rejected(SyncOpCommand $op, int $status, string $code, ?string $detail): array
    {
        return ['opId' => $op->opId, 'status' => 'REJECTED', 'result' => null, 'problem' => ['status' => $status, 'code' => $code, 'detail' => $detail], 'serverVersion' => null];
    }

    /** @return OpResult|null */
    private function previous(string $user, string $opId): ?array
    {
        $stored = TenantDB::table(self::TABLE)->where('user_id', $user)->where('op_id', $opId)->value('result');
        if (! is_string($stored)) {
            return null;
        }
        /** @var OpResult $result */
        $result = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);

        return [...$result, 'status' => 'DUPLICATE'];
    }
}
