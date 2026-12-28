<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The single exception → problem mapping (Kotlin `ProblemHandler`, 05 §5).
 *
 * {@see self::problem()} is pure, so the offline sync batch can reuse it for per-op
 * results; {@see self::render()} turns it into the HTTP response. Nothing here ever
 * exposes a stack trace or an exception message of an unexpected error.
 */
final readonly class ProblemRenderer
{
    public function __construct(private TenantContext $context) {}

    /** Null for exceptions that carry their own response ({@see HttpResponseException}). */
    public function render(Throwable $e, Request $request): ?Response
    {
        if ($e instanceof HttpResponseException) {
            return null;
        }

        try {
            $problem = $this->problem($e, $request);
        } catch (Throwable) {
            $problem = self::internalError();
        }

        return $problem->toResponse($request, $this->requestId($request));
    }

    public function problem(Throwable $e, ?Request $request = null): Problem
    {
        // Laravel's handler has already wrapped some exceptions (model not found → 404 …).
        $cause = $e instanceof HttpExceptionInterface && $e->getPrevious() !== null ? $e->getPrevious() : $e;

        return match (true) {
            $cause instanceof AccessDeniedProblem => $this->context->userIdOrNull() === null
                ? self::unauthenticated()
                : self::fromProblemException($cause),
            $cause instanceof ProblemException => self::fromProblemException($cause),
            $cause instanceof ValidationException => self::validation($cause),
            $cause instanceof ModelNotFoundException => self::modelNotFound($cause),
            $cause instanceof RecordNotFoundException,
            $cause instanceof RecordsNotFoundException => new Problem(404, 'not-found', 'Record not found'),
            $cause instanceof AuthenticationException => self::unauthenticated(),
            $cause instanceof AuthorizationException => new Problem(403, 'forbidden', $cause->getMessage() !== '' ? $cause->getMessage() : 'Forbidden'),
            $cause instanceof ThrottleRequestsException => self::rateLimited($cause),
            $cause instanceof QueryException && self::isIntegrityViolation($cause) => self::integrity($cause),
            $cause instanceof InvalidArgumentException => new Problem(400, 'invalid-request', $cause->getMessage() !== '' ? $cause->getMessage() : 'Bad Request'),
            $e instanceof HttpExceptionInterface => self::framework($e, $request),
            default => self::internalError(),
        };
    }

    public static function fromProblemException(ProblemException $e): Problem
    {
        return new Problem($e->status(), $e->problemCode(), $e->getMessage(), $e->properties(), $e->headers());
    }

    public static function internalError(): Problem
    {
        return new Problem(500, 'internal-error', 'An unexpected error occurred');
    }

    private static function unauthenticated(): Problem
    {
        return new Problem(401, 'unauthenticated', 'Authentication required');
    }

    private static function validation(ValidationException $e): Problem
    {
        if (BeanValidation::isMalformed($e->validator)) {
            return self::fromProblemException(new MalformedBodyProblem);
        }

        return new Problem(422, 'validation-failed', 'Validation failed', [
            'errors' => BeanValidation::errors($e->validator),
        ]);
    }

    /** @param ModelNotFoundException<Model> $e */
    private static function modelNotFound(ModelNotFoundException $e): Problem
    {
        $ids = $e->getIds();
        $entity = class_basename($e->getModel());
        $detail = $ids === [] ? "{$entity} not found" : $entity.' '.implode(', ', array_map(strval(...), $ids)).' not found';

        return new Problem(404, 'not-found', $detail);
    }

    private static function rateLimited(ThrottleRequestsException $e): Problem
    {
        /** @var array<string, string> $headers */
        $headers = array_map(strval(...), $e->getHeaders());

        return new Problem(429, 'rate-limited', 'Too many requests; try again later', [], $headers);
    }

    /** SQLSTATE class 23 (integrity) and 22 (data), as Spring's DataIntegrityViolationException. */
    private static function isIntegrityViolation(QueryException $e): bool
    {
        $state = is_array($e->errorInfo) ? (string) ($e->errorInfo[0] ?? '') : (string) $e->getCode();

        return str_starts_with($state, '23') || str_starts_with($state, '22');
    }

    private static function integrity(QueryException $e): Problem
    {
        Log::warning('Integrity violation', ['exception' => $e]);

        return new Problem(409, 'integrity-violation', 'The change conflicts with existing data');
    }

    /** Framework errors keep their status and Spring's `about:blank` shape (no `code`). */
    private static function framework(HttpExceptionInterface $e, ?Request $request): Problem
    {
        $status = $e->getStatusCode();
        if ($status >= 500) {
            return self::internalError();
        }

        /** @var array<string, string> $headers */
        $headers = array_map(strval(...), $e->getHeaders());
        $detail = match (true) {
            $e instanceof MethodNotAllowedHttpException && $request !== null => "Method '{$request->getMethod()}' is not supported.",
            $e instanceof NotFoundHttpException && $request !== null && str_starts_with($e->getMessage(), 'The route ') => 'No static resource '.ltrim($request->getPathInfo(), '/').'.',
            default => $e->getMessage() !== '' ? $e->getMessage() : Problem::reasonPhrase($status),
        };

        return new Problem($status, null, $detail, [], $headers);
    }

    private function requestId(Request $request): ?string
    {
        $id = $this->context->current()->requestId ?? $request->attributes->get('requestId');

        return is_string($id) && $id !== '' ? $id : null;
    }
}
