package app.taallam.notification.internal

import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.notification.NotificationChannel
import app.taallam.platform.context.TaallamContext
import org.springframework.core.io.ClassPathResource
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.time.Instant
import java.util.UUID

/** Contract schema NotificationTemplate. */
data class TemplateDto(
    val id: UUID? = null,
    val eventKey: String,
    val channel: NotificationChannel,
    val locale: String,
    val subject: String? = null,
    val body: String,
    val isOverride: Boolean = false,
)

/**
 * `{{name}}` placeholders, filled from a flat map (keys may contain dots: `student.name`). Unknown names render empty, so
 * a template edited by a tenant never shows raw braces to parents.
 */
object TemplateRenderer {
    private val placeholder = Regex("""\{\{\s*([A-Za-z0-9_.]+)\s*}}""")

    fun render(template: String, variables: Map<String, String>): String = placeholder.replace(template) { variables[it.groupValues[1]].orEmpty() }

    /** Rejects templates with broken braces before they are stored. */
    fun validate(template: String) {
        val stripped = placeholder.replace(template, "")
        if (stripped.contains("{{") || stripped.contains("}}")) throw DomainException("invalid-template", "Placeholders look like {{student.name}}")
    }
}

/** Built-in templates (resource notification/default-templates.json) overlaid with the tenant's overrides. */
@Component
class TemplateStore(private val jdbc: JdbcTemplate, json: JsonMapper) {
    private val defaults: List<TemplateDto> =
        ClassPathResource("notification/default-templates.json").inputStream.use { json.readValue<List<TemplateDto>>(it) }

    @Transactional(readOnly = true)
    fun list(): List<TemplateDto> {
        val overrides = overrides().associateBy { Triple(it.eventKey, it.channel, it.locale) }
        val merged = defaults.map { d -> overrides[Triple(d.eventKey, d.channel, d.locale)] ?: d }
        val extra = overrides.values.filter { o -> defaults.none { it.eventKey == o.eventKey && it.channel == o.channel && it.locale == o.locale } }
        return (merged + extra).sortedWith(compareBy({ it.eventKey }, { it.channel }, { it.locale }))
    }

    /**
     * The template for [channel] in [locale], falling back to Arabic (the default language), and for PUSH to the IN_APP
     * text. Null when the event has no template for the channel (the channel is then skipped).
     */
    fun find(eventKey: String, channel: NotificationChannel, locale: String): TemplateDto? {
        val all = list().filter { it.eventKey == eventKey }
        fun pick(c: NotificationChannel) = all.firstOrNull { it.channel == c && it.locale == locale } ?: all.firstOrNull { it.channel == c && it.locale == "ar" }
        return pick(channel) ?: if (channel == NotificationChannel.PUSH) pick(NotificationChannel.IN_APP) else null
    }

    @Transactional
    fun upsert(t: TemplateDto): TemplateDto {
        if (t.locale !in setOf("ar", "en")) throw DomainException("invalid-locale", "Locale must be ar or en")
        if (t.body.isBlank()) throw DomainException("invalid-template", "The body is required")
        TemplateRenderer.validate(t.body)
        t.subject?.let { TemplateRenderer.validate(it) }
        val tenant = TaallamContext.require().requireTenant()
        val now = Timestamp.from(Instant.now())
        jdbc.update(
            """insert into notification.template(id, tenant_id, event_key, channel, locale, subject, body, created_at, created_by, updated_at, updated_by)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
               on conflict (tenant_id, event_key, channel, locale)
               do update set subject = excluded.subject, body = excluded.body, updated_at = excluded.updated_at, updated_by = excluded.updated_by,
                             version = notification.template.version + 1""",
            Ids.newId(), tenant, t.eventKey.trim(), t.channel.name, t.locale, t.subject?.takeIf { it.isNotBlank() }, t.body, now,
            TaallamContext.require().userId, now, TaallamContext.require().userId,
        )
        return overrides().single { it.eventKey == t.eventKey.trim() && it.channel == t.channel && it.locale == t.locale }
    }

    private fun overrides(): List<TemplateDto> = jdbc.query("select id, event_key, channel, locale, subject, body from notification.template") { rs, _ ->
        TemplateDto(
            rs.getObject("id", UUID::class.java), rs.getString("event_key"), NotificationChannel.valueOf(rs.getString("channel")),
            rs.getString("locale"), rs.getString("subject"), rs.getString("body"), isOverride = true,
        )
    }
}
