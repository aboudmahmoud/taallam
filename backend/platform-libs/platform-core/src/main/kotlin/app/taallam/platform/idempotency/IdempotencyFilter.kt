package app.taallam.platform.idempotency

import app.taallam.platform.context.TaallamContext
import jakarta.servlet.FilterChain
import jakarta.servlet.http.HttpServletRequest
import jakarta.servlet.http.HttpServletResponse
import org.springframework.dao.DuplicateKeyException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.web.filter.OncePerRequestFilter
import org.springframework.web.util.ContentCachingRequestWrapper
import org.springframework.web.util.ContentCachingResponseWrapper
import java.security.MessageDigest
import java.util.HexFormat

/**
 * Honors the `Idempotency-Key` header on unsafe methods (ADR-0005): the first response is stored for 24 h and
 * replayed for retries with the same key and body. The same key with a different body is rejected.
 */
class IdempotencyFilter(private val jdbc: JdbcTemplate) : OncePerRequestFilter() {

    override fun shouldNotFilter(request: HttpServletRequest): Boolean =
        request.method !in setOf("POST", "PUT", "PATCH", "DELETE") || request.getHeader(HEADER).isNullOrBlank()

    override fun doFilterInternal(request: HttpServletRequest, response: HttpServletResponse, chain: FilterChain) {
        val ctx = TaallamContext.current()
        val tenant = ctx?.tenantId
        val user = ctx?.userId
        if (tenant == null || user == null) {
            chain.doFilter(request, response); return
        }
        val key = request.getHeader(HEADER).take(64)
        val cachedRequest = ContentCachingRequestWrapper(request, 1_048_576)
        val body = cachedRequest.inputStream.readAllBytes()
        val hash = sha256(request.method + " " + request.requestURI + "\n" + String(body))

        val existing = jdbc.query(
            "select request_hash, status, response_body, content_type from platform.idempotency_key where tenant_id=? and user_id=? and key=?",
            { rs, _ -> Stored(rs.getString(1), rs.getInt(2), rs.getString(3), rs.getString(4)) }, tenant, user, key,
        ).firstOrNull()
        if (existing != null) {
            replayOrReject(existing, hash, response); return
        }
        try {
            jdbc.update(
                "insert into platform.idempotency_key(tenant_id, user_id, key, request_hash, status) values (?,?,?,?,0)",
                tenant, user, key, hash,
            )
        } catch (e: DuplicateKeyException) {
            response.sendError(HttpServletResponse.SC_CONFLICT, "Request with this Idempotency-Key is in progress"); return
        }

        val wrappedResponse = ContentCachingResponseWrapper(response)
        try {
            chain.doFilter(ReplayableRequest(cachedRequest, body), wrappedResponse)
        } finally {
            val status = wrappedResponse.status
            if (status in 200..499 && status != 409) {
                jdbc.update(
                    "update platform.idempotency_key set status=?, response_body=?, content_type=? where tenant_id=? and user_id=? and key=?",
                    status, String(wrappedResponse.contentAsByteArray), wrappedResponse.contentType, tenant, user, key,
                )
            } else {
                jdbc.update("delete from platform.idempotency_key where tenant_id=? and user_id=? and key=?", tenant, user, key)
            }
            wrappedResponse.copyBodyToResponse()
        }
    }

    private fun replayOrReject(stored: Stored, hash: String, response: HttpServletResponse) {
        when {
            stored.requestHash != hash -> {
                response.status = 422
                response.contentType = "application/problem+json"
                response.writer.write("""{"type":"https://taallam.app/problems/idempotency-key-reused","title":"Unprocessable Content","status":422,"code":"idempotency-key-reused"}""")
            }
            stored.status == 0 -> response.sendError(HttpServletResponse.SC_CONFLICT, "Request with this Idempotency-Key is in progress")
            else -> {
                response.status = stored.status
                stored.contentType?.let { response.contentType = it }
                response.setHeader("Idempotent-Replayed", "true")
                stored.body?.let { response.writer.write(it) }
            }
        }
    }

    private data class Stored(val requestHash: String, val status: Int, val body: String?, val contentType: String?)

    private fun sha256(s: String) = HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256").digest(s.toByteArray()))

    companion object {
        const val HEADER = "Idempotency-Key"
    }
}
