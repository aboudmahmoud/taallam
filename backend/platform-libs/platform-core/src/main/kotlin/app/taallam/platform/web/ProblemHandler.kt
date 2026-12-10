package app.taallam.platform.web

import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.NotFoundException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.AccessDeniedProblem
import app.taallam.platform.security.FeatureDisabledProblem
import jakarta.persistence.OptimisticLockException
import org.slf4j.LoggerFactory
import org.springframework.dao.DataIntegrityViolationException
import org.springframework.dao.OptimisticLockingFailureException
import org.springframework.http.HttpStatus
import org.springframework.http.ProblemDetail
import org.springframework.http.converter.HttpMessageNotReadableException
import org.springframework.web.bind.MethodArgumentNotValidException
import org.springframework.web.bind.annotation.ExceptionHandler
import org.springframework.web.bind.annotation.RestControllerAdvice
import java.net.URI

/** Maps exceptions to RFC 9457 problem details with a stable `code` (ADR-0005). */
@RestControllerAdvice
class ProblemHandler {
    private val log = LoggerFactory.getLogger(javaClass)

    @ExceptionHandler(NotFoundException::class)
    fun notFound(e: NotFoundException) = problem(HttpStatus.NOT_FOUND, "not-found", e.message)

    @ExceptionHandler(ConflictException::class)
    fun conflict(e: ConflictException) = problem(HttpStatus.CONFLICT, e.code, e.message).withProperties(e.properties)

    @ExceptionHandler(app.taallam.kernel.ForbiddenException::class)
    fun forbidden(e: app.taallam.kernel.ForbiddenException) = problem(HttpStatus.FORBIDDEN, e.code, e.message).withProperties(e.properties)

    @ExceptionHandler(DomainException::class)
    fun domain(e: DomainException) = problem(HttpStatus.UNPROCESSABLE_CONTENT, e.code, e.message).withProperties(e.properties)

    @ExceptionHandler(app.taallam.kernel.UnauthenticatedException::class)
    fun unauthenticated(e: app.taallam.kernel.UnauthenticatedException) = problem(HttpStatus.UNAUTHORIZED, e.code, e.message)

    @ExceptionHandler(AccessDeniedProblem::class)
    fun denied(e: AccessDeniedProblem) =
        if (TaallamContext.current()?.userId == null) problem(HttpStatus.UNAUTHORIZED, "unauthenticated", "Authentication required")
        else problem(HttpStatus.FORBIDDEN, "forbidden", e.message)

    @ExceptionHandler(FeatureDisabledProblem::class)
    fun feature(e: FeatureDisabledProblem) = problem(HttpStatus.NOT_FOUND, "feature-disabled", e.message)

    @ExceptionHandler(OptimisticLockingFailureException::class, OptimisticLockException::class)
    fun stale(e: Exception) = problem(HttpStatus.PRECONDITION_FAILED, "stale-version", "The record was changed by someone else; reload and retry")

    @ExceptionHandler(DataIntegrityViolationException::class)
    fun integrity(e: DataIntegrityViolationException): ProblemDetail {
        log.warn("Integrity violation", e)
        return problem(HttpStatus.CONFLICT, "integrity-violation", "The change conflicts with existing data")
    }

    @ExceptionHandler(IllegalArgumentException::class)
    fun illegalArgument(e: IllegalArgumentException) = problem(HttpStatus.BAD_REQUEST, "invalid-request", e.message)

    @ExceptionHandler(HttpMessageNotReadableException::class)
    fun unreadable(e: HttpMessageNotReadableException) = problem(HttpStatus.BAD_REQUEST, "malformed-body", "Request body is malformed")

    @ExceptionHandler(MethodArgumentNotValidException::class)
    fun invalid(e: MethodArgumentNotValidException): ProblemDetail {
        val p = problem(HttpStatus.UNPROCESSABLE_CONTENT, "validation-failed", "Validation failed")
        p.setProperty("errors", e.bindingResult.fieldErrors.map { mapOf("field" to it.field, "code" to it.code, "message" to it.defaultMessage) })
        return p
    }

    /** Framework errors keep their own status (404 unknown route, 405, 400 missing parameter…); anything else is a 500. */
    @ExceptionHandler(Exception::class)
    fun unexpected(e: Exception): ProblemDetail {
        if (e is org.springframework.web.ErrorResponse) return e.body.apply { TaallamContext.current()?.requestId?.let { setProperty("requestId", it) } }
        log.error("Unhandled error", e)
        return problem(HttpStatus.INTERNAL_SERVER_ERROR, "internal-error", "An unexpected error occurred")
    }

    private fun ProblemDetail.withProperties(extra: Map<String, Any?>) = apply { extra.forEach { (k, v) -> setProperty(k, v) } }

    private fun problem(status: HttpStatus, code: String, detail: String?): ProblemDetail =
        ProblemDetail.forStatusAndDetail(status, detail ?: status.reasonPhrase).apply {
            type = URI.create("https://taallam.app/problems/$code")
            title = status.reasonPhrase
            setProperty("code", code)
            TaallamContext.current()?.requestId?.let { setProperty("requestId", it) }
        }
}
