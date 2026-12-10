package app.taallam.people.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import java.time.LocalDate
import java.util.HexFormat
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

/** Gap-tolerant per-tenant counters. One upsert both reserves and returns the value, so concurrent callers never collide. */
@Component
class CodeSequences(private val jdbc: JdbcTemplate) {
    fun next(scopeKey: String): Long = jdbc.queryForObject(
        """insert into people.code_sequence(tenant_id, scope_key, next_value) values (?, ?, 2)
           on conflict (tenant_id, scope_key) do update set next_value = people.code_sequence.next_value + 1
           returning next_value - 1""",
        Long::class.java, TaallamContext.require().requireTenant(), scopeKey,
    )!!

    /**
     * Expands a code pattern: `{YY}`, `{YYYY}`, `{BRANCH}` and one `{SEQ:n}` (zero-padded to n digits).
     * The sequence runs per expanded prefix, e.g. `{YY}{BRANCH}{SEQ:5}` → 26MAIN00001, 26MAIN00002 … and restarts next year.
     */
    fun generate(kind: String, pattern: String, branchCode: String, today: LocalDate): String {
        val seq = Regex("""\{SEQ:(\d)}""").find(pattern) ?: throw DomainException("invalid-pattern", "Code pattern needs {SEQ:n}")
        val width = seq.groupValues[1].toInt().coerceIn(1, 9)
        val expanded = pattern
            .replace("{YYYY}", today.year.toString())
            .replace("{YY}", (today.year % 100).toString().padStart(2, '0'))
            .replace("{BRANCH}", branchCode.uppercase().filter { it.isLetterOrDigit() })
        // The expanded pattern (with its {SEQ:n} token still in place) names the counter.
        val n = next("$kind:$expanded")
        return expanded.replace(seq.value, n.toString().padStart(width, '0'))
    }
}

/** Egyptian national IDs: 14 digits, century digit 2/3 and an embedded valid birth date. Stored encrypted plus a keyed hash. */
@Component
class NationalIds(private val enc: FieldEncryptor) {
    private val hashKey = enc.derivedKey("national-id")

    fun normalize(raw: String?): String? {
        val s = raw?.let { app.taallam.platform.imports.ImportChecks.latinDigits(it).filter { c -> !c.isWhitespace() } }?.takeIf { it.isNotEmpty() } ?: return null
        if (!Regex("^[0-9]{14}$").matches(s)) throw DomainException("invalid-national-id", "National ID must be 14 digits")
        val century = when (s[0]) { '2' -> 1900; '3' -> 2000; else -> throw DomainException("invalid-national-id", "National ID has an invalid century digit") }
        val ok = runCatching { LocalDate.of(century + s.substring(1, 3).toInt(), s.substring(3, 5).toInt(), s.substring(5, 7).toInt()) }.isSuccess
        if (!ok) throw DomainException("invalid-national-id", "National ID has an invalid birth date")
        return s
    }

    fun hash(nid: String): String = HexFormat.of().formatHex(Mac.getInstance("HmacSHA256").apply { init(SecretKeySpec(hashKey, "HmacSHA256")) }.doFinal(nid.toByteArray()))

    fun encrypt(nid: String): String = enc.encrypt(nid)!!

    fun mask(last4: String?): String? = last4?.let { "**********$it" }
}

/** Phone normalization shared by guardians and staff. */
object Phones {
    fun require(raw: String?, field: String): String =
        app.taallam.platform.imports.ImportChecks.normalizePhone(raw) ?: throw DomainException("invalid-phone", "$field must be a valid mobile number")

    fun optional(raw: String?, field: String): String? = if (raw.isNullOrBlank()) null else require(raw, field)
}
