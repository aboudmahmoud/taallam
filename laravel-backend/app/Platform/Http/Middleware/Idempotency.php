<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Honours `Idempotency-Key` on POST/PUT/PATCH/DELETE (Kotlin `IdempotencyFilter`, 05 §7).
 *
 *  - only for requests with a tenant and a user; keys are scoped by (tenant, user, key) and
 *    cut to 64 characters;
 *  - request fingerprint: sha256 of `METHOD path\nbody`;
 *  - first request: a row with status 0 (in progress), then the response is stored when its
 *    status is 200–499 except 409, otherwise the row is removed so the client may retry;
 *  - same key, same fingerprint → the stored status, content type and body, with
 *    `Idempotent-Replayed: true`; different fingerprint → 422 `idempotency-key-reused`;
 *  - a request with the same key still running → 409 `idempotency-in-progress`.
 *
 * Concurrent duplicates are serialised by a cache lock on the database store (Redis is not
 * part of this deployment). Holding the lock also tells that a leftover in-progress row
 * belongs to a request that died, which is then taken over instead of blocking the key
 * until the purge. Rows older than 24 h are treated as absent (the purge removes them).
 */
final readonly class Idempotency
{
    public const string HEADER = 'Idempotency-Key';

    public const string REPLAYED_HEADER = 'Idempotent-Replayed';

    public const int TTL_HOURS = 24;

    private const string TABLE = 'platform_idempotency_key';

    private const array METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** Longer than any request may run. */
    private const int LOCK_SECONDS = 300;

    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->headers->get(self::HEADER);
        $tenant = $this->context->tenantIdOrNull();
        $user = $this->context->userIdOrNull();
        if (! in_array($request->getMethod(), self::METHODS, true) || $header === null || trim($header) === ''
            || $tenant === null || $user === null) {
            return $next($request);
        }

        $key = mb_substr($header, 0, 64);
        $hash = hash('sha256', $request->getMethod().' '.$request->getBaseUrl().$request->getPathInfo()."\n".$request->getContent());

        $store = Cache::store('database')->getStore();
        if (! $store instanceof LockProvider) {
            throw new LogicException('The database cache store must provide locks');
        }
        $lock = $store->lock('idempotency:'.hash('sha256', "{$tenant}|{$user}|{$key}"), self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw self::inProgress();
        }

        try {
            $stored = $this->row($user, $key)->first(['request_hash', 'status', 'response_body', 'content_type', 'created_at']);
            if ($stored !== null && self::expired((string) $stored->created_at)) {
                $this->row($user, $key)->delete();
                $stored = null;
            }
            if ($stored !== null) {
                if (! hash_equals((string) $stored->request_hash, $hash)) {
                    throw new DomainProblem('idempotency-key-reused', 'This Idempotency-Key was used for a different request');
                }
                if ((int) $stored->status !== 0) {
                    return self::replay((int) $stored->status, $stored->response_body, $stored->content_type);
                }
                // In progress, but we hold the lock: the request that wrote it is gone.
                $this->row($user, $key)->delete();
            }

            try {
                TenantDB::insert(self::TABLE, [
                    'user_id' => $user,
                    'key' => $key,
                    'request_hash' => $hash,
                    'status' => 0,
                    'created_at' => now()->utc()->format('Y-m-d H:i:s.u'),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw self::inProgress();
            }

            $response = $next($request);
            $this->complete($user, $key, $response);

            return $response;
        } finally {
            $lock->release();
        }
    }

    private function complete(string $user, string $key, Response $response): void
    {
        $status = $response->getStatusCode();
        $body = $response instanceof StreamedResponse || $response instanceof BinaryFileResponse ? false : $response->getContent();

        if ($status >= 200 && $status <= 499 && $status !== 409 && $body !== false) {
            $this->row($user, $key)->update([
                'status' => $status,
                'response_body' => $body,
                'content_type' => $response->headers->get('Content-Type'),
            ]);
        } else {
            $this->row($user, $key)->delete();
        }
    }

    private function row(string $user, string $key): Builder
    {
        return TenantDB::table(self::TABLE)->where('user_id', $user)->where('key', $key);
    }

    private static function replay(int $status, mixed $body, mixed $contentType): Response
    {
        $response = new Response(is_string($body) ? $body : '', $status, [self::REPLAYED_HEADER => 'true']);
        if (is_string($contentType) && $contentType !== '') {
            $response->headers->set('Content-Type', $contentType);
        }

        return $response;
    }

    private static function expired(string $createdAt): bool
    {
        return now()->utc()->subHours(self::TTL_HOURS)->greaterThan($createdAt);
    }

    private static function inProgress(): ConflictProblem
    {
        return new ConflictProblem('idempotency-in-progress', 'Request with this Idempotency-Key is in progress');
    }
}
