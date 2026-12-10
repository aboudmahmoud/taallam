package app.taallam.addons.internal

import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.files.FileAccessResolver
import app.taallam.files.FilesApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.platform.security.Authz
import org.apache.poi.xssf.usermodel.XSSFWorkbook
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.io.ByteArrayOutputStream
import java.time.Instant
import java.time.LocalDate
import java.util.HexFormat
import java.util.UUID
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

data class FormFieldDto(val key: String, val type: String, val label: LocalizedText, val required: Boolean = false, val options: List<LocalizedText> = emptyList(), val weightKey: String? = null)

data class FormDto(
    val id: UUID? = null, val kind: String? = null, val title: LocalizedText, val anonymous: Boolean = false, val audience: List<String> = emptyList(), val opensAt: Instant? = null, val closesAt: Instant? = null,
    val fields: List<FormFieldDto>, val open: Boolean? = null, val answered: Boolean? = null, val responses: Int? = null, val canSeeResponses: Boolean? = null,
)

data class AnswersBody(val answers: Map<String, Any?>)
data class FormColumn(val key: String, val label: LocalizedText, val type: String)
data class FormReport(val columns: List<FormColumn>, val rows: List<Map<String, Any?>>, val totals: Map<String, Any?>, val currency: String)

/** Checks answers against the form's fields; keeps known fields only. */
object FormRules {
    val TYPES = setOf("TEXT", "TEXTAREA", "NUMBER", "DATE", "SINGLE", "MULTI", "RATING", "LIKERT", "FILE")
    private val KEY = Regex("[A-Za-z][A-Za-z0-9_-]{0,39}")

    fun checkFields(fields: List<FormFieldDto>) {
        if (fields.isEmpty() || fields.size > 100) throw DomainException("fields-required", "A form has 1 to 100 fields")
        if (fields.any { !KEY.matches(it.key) } || fields.map { it.key }.toSet().size != fields.size) throw DomainException("invalid-field-key", "Each field needs its own key")
        fields.forEach {
            if (it.type !in TYPES) throw DomainException("invalid-field-type", "Unknown field type ${it.type}")
            if (it.type in setOf("SINGLE", "MULTI") && it.options.size < 2) throw DomainException("options-required", "A choice needs at least two options", mapOf("field" to it.key))
        }
    }

    fun check(fields: List<FormFieldDto>, answers: Map<String, Any?>): Map<String, Any?> {
        val out = LinkedHashMap<String, Any?>()
        fields.forEach { f ->
            val v = answers[f.key]?.takeIf { it != "" && it != emptyList<Any?>() }
            if (v == null) {
                if (f.required) bad(f, "required", "Answer every required question")
                return@forEach
            }
            out[f.key] = when (f.type) {
                "TEXT" -> text(f, v, 500)
                "TEXTAREA" -> text(f, v, 5000)
                "NUMBER" -> (v as? Number)?.toDouble()?.takeIf { it.isFinite() } ?: bad(f, "invalid-answer", "Enter a number")
                "DATE" -> runCatching { LocalDate.parse(v as String).toString() }.getOrElse { bad(f, "invalid-answer", "Enter a date") }
                // Choices are stored by position, so the answer survives a different language.
                "SINGLE" -> index(v, f.options.size) ?: bad(f, "invalid-answer", "Choose one of the options")
                "MULTI" -> ((v as? List<*>)?.map { index(it, f.options.size) ?: bad(f, "invalid-answer", "Choose from the options") }?.distinct()?.sorted()) ?: bad(f, "invalid-answer", "Choose from the options")
                "RATING", "LIKERT" -> index(v, 6)?.takeIf { it >= 1 } ?: bad(f, "invalid-answer", "Choose 1 to 5")
                else -> runCatching { UUID.fromString(v as String).toString() }.getOrElse { bad(f, "invalid-answer", "Attach a file") }
            }
        }
        return out
    }

    private fun text(f: FormFieldDto, v: Any, max: Int): String = (v as? String)?.trim()?.takeIf { it.length <= max } ?: bad(f, "invalid-answer", "The answer is too long")
    private fun index(v: Any?, size: Int): Int? = (v as? Number)?.takeIf { it.toDouble() == it.toInt().toDouble() }?.toInt()?.takeIf { it in 0 until size }
    private fun bad(f: FormFieldDto, code: String, message: String): Nothing = throw DomainException(code, message, mapOf("field" to f.key))
}

/**
 * M34 forms and surveys. One answer per person. For an anonymous form nothing links a person to an answer: who took part
 * is a keyed hash, the answer has no person or time, and answers stay hidden until five people have answered.
 */
@Service
@Transactional
class FormService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val identity: IdentityApi, private val files: FilesApi, private val documents: DocumentsApi,
    private val audit: AuditTrail, enc: FieldEncryptor,
) {
    private val key = enc.derivedKey("form-participation")

    private fun hash(formId: UUID, userId: UUID): String =
        HexFormat.of().formatHex(Mac.getInstance("HmacSHA256").apply { init(SecretKeySpec(key, "HmacSHA256")) }.doFinal("$formId:$userId".toByteArray()))

    private fun rows(tail: String, vararg args: Any): List<FormDto> = jdbc.query(
        "select id, kind, title::text as title, anonymous, audience::text as audience, opens_at, closes_at, fields::text as fields from addon_forms.form $tail",
        { rs, _ ->
            FormDto(
                rs.uuid("id"), rs.getString("kind"), json.text(rs.getString("title")), rs.getBoolean("anonymous"), json.strings(rs.getString("audience")), rs.at("opens_at"), rs.at("closes_at"),
                json.readValue<List<FormFieldDto>>(rs.getString("fields")),
            )
        },
        *args,
    )

    /** What the caller is to a form's audience. */
    private fun callerKind(): String = when (access.scope()) {
        is AccessScope.Children -> "PARENT"
        is AccessScope.Self -> "STUDENT"
        is AccessScope.Assignments -> "TEACHER"
        else -> "STAFF"
    }

    private fun isFor(f: FormDto): Boolean = f.audience.isEmpty() || callerKind() in f.audience || "STAFF" in f.audience && callerKind() == "TEACHER"
    private fun isOpen(f: FormDto): Boolean = access.now().let { now -> (f.opensAt == null || !now.isBefore(f.opensAt)) && (f.closesAt == null || now.isBefore(f.closesAt)) }
    private fun count(id: UUID): Int = jdbc.queryForObject("select count(*) from addon_forms.response where form_id = ?", Int::class.java, id)!!

    private fun view(f: FormDto, manager: Boolean): FormDto {
        val answered = jdbc.queryForObject("select count(*) from addon_forms.participation where form_id = ? and person_hash = ?", Int::class.java, f.id, hash(f.id!!, user()))!! > 0
        return f.copy(open = isOpen(f), answered = answered, responses = if (manager) count(f.id) else null, canSeeResponses = manager)
    }

    /** Managers see every form; others those meant for them that have opened. */
    @Transactional(readOnly = true)
    fun list(): List<FormDto> {
        val manager = Authz.has("addons:forms:manage")
        return rows("where deleted_at is null order by created_at desc limit 300")
            .filter { manager || isFor(it) && (it.opensAt == null || !it.opensAt.isAfter(access.now())) }.map { view(it, manager) }
    }

    fun create(b: FormDto): FormDto {
        val kind = b.kind ?: "FORM"
        if (kind !in setOf("FORM", "SURVEY", "TEACHER_FEEDBACK", "OBSERVATION")) throw DomainException("invalid-kind", "Unknown form kind $kind")
        if (b.audience.any { it !in setOf("STUDENT", "PARENT", "TEACHER", "STAFF") }) throw DomainException("invalid-audience", "The audience is students, parents, teachers or staff")
        if (b.opensAt != null && b.closesAt != null && !b.closesAt.isAfter(b.opensAt)) throw DomainException("invalid-range", "The form closes before it opens")
        FormRules.checkFields(b.fields)
        if (b.anonymous && b.fields.any { it.type == "FILE" }) throw DomainException("anonymous-file", "An attachment would reveal who answered")
        val id = Ids.newId()
        jdbc.update(
            "insert into addon_forms.form (id, tenant_id, kind, title, anonymous, audience, opens_at, closes_at, fields, created_at, created_by) values (?, ?, ?, ?::jsonb, ?, ?::jsonb, ?, ?, ?::jsonb, ?, ?)",
            id, tenant(), kind, json.writeValueAsString(b.title), b.anonymous, json.writeValueAsString(b.audience.distinct()), b.opensAt?.let(::ts), b.closesAt?.let(::ts), json.writeValueAsString(b.fields), ts(access.now()), user(),
        )
        audit.record("forms.form.create", "Form", id, after = mapOf("kind" to kind, "anonymous" to b.anonymous))
        return view(rows("where id = ?", id).single(), true)
    }

    fun close(id: UUID): FormDto {
        rows("where id = ? and deleted_at is null", id).firstOrNull() ?: throw NotFoundException("Form", id)
        jdbc.update("update addon_forms.form set closes_at = ? where id = ? and (closes_at is null or closes_at > ?)", ts(access.now()), id, ts(access.now()))
        audit.record("forms.form.close", "Form", id)
        return view(rows("where id = ?", id).single(), true)
    }

    fun submit(id: UUID, b: AnswersBody) {
        val f = rows("where id = ? and deleted_at is null", id).firstOrNull()?.takeIf(::isFor) ?: throw NotFoundException("Form", id)
        if (!isOpen(f)) throw ConflictException("form-closed", "The form is not open")
        val answers = FormRules.check(f.fields, b.answers)
        f.fields.filter { it.type == "FILE" }.mapNotNull { answers[it.key] as String? }.forEach { files.requireOwnReadyFile(UUID.fromString(it)) }
        val first = jdbc.update("insert into addon_forms.participation (tenant_id, form_id, person_hash) values (?, ?, ?) on conflict do nothing", tenant(), id, hash(id, user()))
        if (first == 0) throw ConflictException("already-answered", "You have already answered")
        jdbc.update(
            "insert into addon_forms.response (id, tenant_id, form_id, user_id, answers, submitted_at) values (?, ?, ?, ?, ?::jsonb, ?)",
            // A time-ordered id would tell when an anonymous answer came in.
            if (f.anonymous) UUID.randomUUID() else Ids.newId(), tenant(), id, if (f.anonymous) null else user(), json.writeValueAsString(answers), if (f.anonymous) null else ts(access.now()),
        )
        // The audit trail names its actor, so an anonymous answer leaves none.
        if (!f.anonymous) audit.record("forms.response.submit", "Form", id)
    }

    /** Everyone's answers, for managers; choices are shown as text, and the last row averages ratings and numbers. */
    @Transactional(readOnly = true)
    fun report(id: UUID): Pair<FormDto, FormReport> {
        Authz.require("addons:forms:manage")
        val f = rows("where id = ?", id).firstOrNull() ?: throw NotFoundException("Form", id)
        val english = TaallamContext.require().locale.language == "en"
        fun pick(t: LocalizedText) = if (english) t.en ?: t.ar else t.ar
        data class R(val user: UUID?, val at: Instant?, val answers: Map<String, Any?>)
        val list = jdbc.query("select user_id, submitted_at, answers::text as answers from addon_forms.response where form_id = ? order by submitted_at, id", { rs, _ ->
            R(rs.uuid("user_id"), rs.at("submitted_at"), json.readValue<Map<String, Any?>>(rs.getString("answers")))
        }, id)
        if (f.anonymous && list.size < MIN_ANONYMOUS) {
            throw DomainException("too-few-responses", "Anonymous answers show after $MIN_ANONYMOUS people have answered", mapOf("responses" to list.size, "needed" to MIN_ANONYMOUS))
        }
        val names = identity.contacts(list.mapNotNull { it.user }.distinct())
        val columns = (if (f.anonymous) emptyList() else listOf(FormColumn("_name", LocalizedText("الاسم", "Name"), "STRING"), FormColumn("_at", LocalizedText("وقت الإرسال", "Submitted"), "STRING"))) +
            f.fields.map { FormColumn(it.key, it.label, if (it.type in NUMERIC) "NUMBER" else if (it.type == "DATE") "DATE" else "STRING") }
        val out = list.map { r ->
            buildMap<String, Any?> {
                if (!f.anonymous) { put("_name", names[r.user]?.displayName); put("_at", r.at?.let(access::shown)) }
                f.fields.forEach { field ->
                    val v = r.answers[field.key]
                    put(
                        field.key,
                        when (field.type) {
                            "SINGLE" -> (v as Number?)?.let { pick(field.options[it.toInt()]) }
                            "MULTI" -> (v as List<*>?)?.joinToString("، ") { pick(field.options[(it as Number).toInt()]) }
                            else -> v
                        },
                    )
                }
            }
        }
        val totals = f.fields.filter { it.type in NUMERIC }.mapNotNull { field ->
            list.mapNotNull { (it.answers[field.key] as Number?)?.toDouble() }.takeIf { it.isNotEmpty() }?.let { field.key to Math.round(it.average() * 100) / 100.0 }
        }.toMap()
        return f to FormReport(columns, out, totals, access.currency())
    }

    fun xlsx(f: FormDto, r: FormReport): ByteArray = XSSFWorkbook().use { wb ->
        val english = TaallamContext.require().locale.language == "en"
        val sheet = wb.createSheet("responses")
        sheet.isRightToLeft = !english
        val bold = wb.createCellStyle().apply { setFont(wb.createFont().apply { this.bold = true }) }
        sheet.createRow(0).let { row -> r.columns.forEachIndexed { i, c -> row.createCell(i).apply { setCellValue(if (english) c.label.en ?: c.label.ar else c.label.ar); cellStyle = bold } } }
        (r.rows + r.totals).forEachIndexed { n, data ->
            val row = sheet.createRow(n + 1)
            r.columns.forEachIndexed { i, c ->
                when (val v = data[c.key]) {
                    null -> Unit
                    is Number -> row.createCell(i).setCellValue(v.toDouble())
                    else -> row.createCell(i).setCellValue(v.toString())
                }
            }
        }
        ByteArrayOutputStream().also { wb.write(it) }.toByteArray()
    }

    fun pdf(f: FormDto, r: FormReport): ByteArray {
        val english = TaallamContext.require().locale.language == "en"
        fun pick(t: LocalizedText) = if (english) t.en ?: t.ar else t.ar
        fun line(d: Map<String, Any?>, tag: String) = r.columns.joinToString("", "<tr>", "</tr>") { "<$tag>${Html.esc(d[it.key]?.toString())}</$tag>" }
        val body = "<h1>${Html.esc(pick(f.title))}</h1><table><thead>${line(r.columns.associate { it.key to pick(it.label) }, "th")}</thead><tbody>${r.rows.joinToString("") { line(it, "td") }}${line(r.totals, "th")}</tbody></table>"
        return documents.renderPdf(documents.page(pick(f.title), if (english) "en" else "ar", body, "h1{font-size:16pt}table{width:100%;border-collapse:collapse;font-size:9pt}th,td{border:1px solid #999;padding:4px;text-align:start}", landscape = true))
    }

    /** A file answered to a form is readable by those who read its answers. */
    @Transactional(readOnly = true)
    fun canRead(fileId: UUID): Boolean? {
        val n = jdbc.queryForObject("select count(*) from addon_forms.response r where exists (select 1 from jsonb_each_text(r.answers) a where a.value = ?)", Int::class.java, fileId.toString())!!
        return if (n == 0) null else Authz.has("addons:forms:manage")
    }

    private companion object {
        const val MIN_ANONYMOUS = 5
        val NUMERIC = setOf("NUMBER", "RATING", "LIKERT")
    }
}

@Component
class FormFileAccess(private val service: FormService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? = service.canRead(fileId)
}
