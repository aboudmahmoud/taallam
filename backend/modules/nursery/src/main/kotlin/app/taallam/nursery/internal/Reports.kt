package app.taallam.nursery.internal

import app.taallam.files.FileAccessResolver
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationPriority
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.InstitutionSeeder
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Date
import java.sql.Time
import java.sql.Timestamp
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.time.format.DateTimeFormatter
import java.util.UUID

data class ReportEntryDto(val id: UUID? = null, val kind: String, val at: String, val data: Map<String, Any?> = emptyMap(), val photoFileId: UUID? = null)

data class DailyReportDto(
    val id: UUID? = null, val studentId: UUID, val studentName: LocalizedText? = null, val day: LocalDate, val mood: String? = null, val notes: String? = null,
    val status: String? = null, val entries: List<ReportEntryDto> = emptyList(),
)

data class IncidentDto(
    val id: UUID? = null, val studentId: UUID, val kind: String, val description: String, val actionTaken: String? = null, val at: Instant, val notifyParentNow: Boolean = true,
)

data class NurserySettingsDto(val sendAt: String, val autoSend: Boolean)

/** R31.1 daily reports and R31.2 incidents. Families see a report once it is sent; staff keep working on it until then. */
@Service
@Transactional
class ReportService(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val access: NurseryAccess,
    private val files: FilesApi,
    private val people: PeopleApi,
    private val notifications: NotificationApi,
    private val audit: AuditTrail,
) {
    private val hm = DateTimeFormatter.ofPattern("HH:mm")

    @Transactional(readOnly = true)
    fun list(classId: UUID?, studentId: UUID?, day: LocalDate?): List<DailyReportDto> {
        val on = day ?: if (studentId == null) access.today() else null
        val students = when {
            studentId != null -> { access.requireChild(studentId); listOf(studentId) }
            classId != null -> access.classChildren(classId, on ?: access.today())
            else -> throw DomainException("filter-required", "Choose a class or a child")
        }
        if (students.isEmpty()) return emptyList()
        val rows = jdbc.query(
            """select id, student_id, day, mood, notes, status from nursery.daily_report where student_id in (${marks(students.size)}) and (?::date is null or day = ?::date)
                 and (status = 'SENT' or ?) order by day desc limit 400""",
            { rs, _ ->
                DailyReportDto(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), null, rs.getDate(3).toLocalDate(), rs.getString(4), rs.getString(5), rs.getString(6))
            },
            *students.toTypedArray(), on?.let(Date::valueOf), on?.let(Date::valueOf), !access.isFamily(),
        )
        return complete(rows)
    }

    private fun complete(rows: List<DailyReportDto>): List<DailyReportDto> {
        if (rows.isEmpty()) return rows
        val names = access.names(rows.map { it.studentId }.toSet())
        val entries = jdbc.query(
            "select report_id, id, kind, at, data::text, photo_file_id from nursery.report_entry where report_id in (${marks(rows.size)}) order by at, created_at",
            { rs, _ ->
                rs.getObject(1, UUID::class.java) to ReportEntryDto(
                    rs.getObject(2, UUID::class.java), rs.getString(3), rs.getTime(4).toLocalTime().format(hm), json.readValue(rs.getString(5)), rs.getObject(6, UUID::class.java),
                )
            },
            *rows.map { it.id }.toTypedArray(),
        ).groupBy({ it.first }, { it.second })
        return rows.map { it.copy(studentName = names[it.studentId], entries = entries[it.id].orEmpty()) }
    }

    /** Saves the child's report for a day: mood and notes replace, entries without an id are added. A sent report stays open for additions the same day. */
    fun save(b: DailyReportDto): DailyReportDto {
        access.requireChild(b.studentId)
        if (b.day.isAfter(access.today())) throw DomainException("future-day", "A report cannot be for a future day")
        if (b.mood != null && b.mood !in MOODS) throw DomainException("invalid-mood", "Unknown mood ${b.mood}")
        val now = Timestamp.from(access.now())
        jdbc.update(
            """insert into nursery.daily_report (id, tenant_id, student_id, day, mood, notes, updated_at, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?)
               on conflict (tenant_id, student_id, day) do update set mood = coalesce(excluded.mood, nursery.daily_report.mood),
                   notes = coalesce(excluded.notes, nursery.daily_report.notes), updated_at = excluded.updated_at, updated_by = excluded.updated_by""",
            Ids.newId(), tenant(), b.studentId, Date.valueOf(b.day), b.mood, b.notes?.trim()?.take(2000), now, user(),
        )
        val id = jdbc.queryForObject("select id from nursery.daily_report where student_id = ? and day = ?", UUID::class.java, b.studentId, Date.valueOf(b.day))!!
        b.entries.filter { it.id == null }.forEach { e ->
            if (e.kind !in KINDS) throw DomainException("invalid-entry", "Unknown entry ${e.kind}")
            val at = runCatching { LocalTime.parse(e.at, hm) }.getOrElse { throw DomainException("invalid-time", "Use HH:mm") }
            val data = json.writeValueAsString(e.data)
            if (data.length > 4000) throw DomainException("entry-too-long", "The entry is too long")
            if (e.kind == "PHOTO" && e.photoFileId == null) throw DomainException("photo-required", "Attach the photo")
            e.photoFileId?.let { files.requireOwnReadyFile(it, FilePurpose.NURSERY_PHOTO) }
            jdbc.update(
                "insert into nursery.report_entry (id, tenant_id, report_id, kind, at, data, photo_file_id, created_at, created_by) values (?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?)",
                Ids.newId(), tenant(), id, e.kind, Time.valueOf(at), data, e.photoFileId, now, user(),
            )
        }
        return complete(jdbc.query(
            "select id, student_id, day, mood, notes, status from nursery.daily_report where id = ?",
            { rs, _ -> DailyReportDto(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), null, rs.getDate(3).toLocalDate(), rs.getString(4), rs.getString(5), rs.getString(6)) }, id,
        )).single()
    }

    /** Sends the day's reports that are still drafts, for one class or for every child the caller may see. Returns how many. */
    fun send(day: LocalDate, classId: UUID?): Int {
        val drafts = jdbc.query(
            "select id, student_id from nursery.daily_report where day = ? and status = 'DRAFT' for update",
            { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getObject(2, UUID::class.java) }, Date.valueOf(day),
        )
        val wanted = if (classId != null) access.classChildren(classId, day).toSet().let { c -> drafts.filter { it.second in c } } else drafts.filter { access.sees(it.second) }
        if (wanted.isEmpty()) return 0
        val names = access.names(wanted.map { it.second })
        val families = people.guardianUsers(wanted.map { it.second })
        wanted.forEach { (id, student) ->
            jdbc.update("update nursery.daily_report set status = 'SENT', sent_at = ? where id = ?", Timestamp.from(access.now()), id)
            notifications.notify(
                NotificationRequest(
                    families[student].orEmpty(), "nursery.daily-report", NotificationCategory.NURSERY, mapOf("student.name" to (names[student]?.ar ?: ""), "date" to day.toString()),
                    "nursery-report:$id", deepLink = "/nursery/$student/$day", payload = mapOf("studentId" to student),
                ),
            )
        }
        audit.record("nursery.reports.send", "DailyReport", null, after = mapOf("day" to day, "classId" to classId, "count" to wanted.size))
        return wanted.size
    }

    /** The notification says only that there is a note: what happened is read inside the app, not on a lock screen. */
    fun incident(b: IncidentDto): IncidentDto {
        access.requireChild(b.studentId)
        if (b.kind !in INCIDENTS) throw DomainException("invalid-kind", "Unknown incident ${b.kind}")
        if (b.description.isBlank() || b.description.length > 2000) throw DomainException("description-required", "Describe what happened in up to 2000 characters")
        if (b.at.isAfter(access.now().plusSeconds(300))) throw DomainException("future-time", "The time is in the future")
        val id = Ids.newId()
        jdbc.update(
            "insert into nursery.incident (id, tenant_id, student_id, kind, description, action_taken, at, family_notified, created_at, created_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            id, tenant(), b.studentId, b.kind, b.description.trim(), b.actionTaken?.trim()?.take(2000), Timestamp.from(b.at), b.notifyParentNow, Timestamp.from(access.now()), user(),
        )
        if (b.notifyParentNow) {
            val name = access.names(listOf(b.studentId))[b.studentId]?.ar ?: ""
            notifications.notify(
                NotificationRequest(
                    people.guardianUsers(listOf(b.studentId))[b.studentId].orEmpty(), "nursery.incident", NotificationCategory.NURSERY,
                    mapOf("student.name" to name, "time" to b.at.atZone(access.zone()).format(hm)), "nursery-incident:$id", deepLink = "/nursery/${b.studentId}",
                    priority = if (b.kind in setOf("INJURY", "ILLNESS")) NotificationPriority.CRITICAL else NotificationPriority.NORMAL, payload = mapOf("studentId" to b.studentId),
                ),
            )
        }
        audit.record("nursery.incident.create", "Incident", id, after = mapOf("studentId" to b.studentId, "kind" to b.kind, "familyNotified" to b.notifyParentNow))
        return b.copy(id = id)
    }

    @Transactional(readOnly = true)
    fun incidents(studentId: UUID): List<IncidentDto> {
        access.requireChild(studentId)
        return jdbc.query(
            "select id, student_id, kind, description, action_taken, at, family_notified from nursery.incident where student_id = ? and (family_notified or ?) order by at desc limit 200",
            { rs, _ -> IncidentDto(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getString(3), rs.getString(4), rs.getString(5), rs.getTimestamp(6).toInstant(), rs.getBoolean(7)) },
            studentId, !access.isFamily(),
        )
    }

    @Transactional(readOnly = true)
    fun settings(): NurserySettingsDto =
        jdbc.query("select send_at, auto_send from nursery.setting", { rs, _ -> NurserySettingsDto(rs.getTime(1).toLocalTime().format(hm), rs.getBoolean(2)) }).firstOrNull() ?: NurserySettingsDto("15:00", true)

    fun saveSettings(b: NurserySettingsDto): NurserySettingsDto {
        val at = runCatching { LocalTime.parse(b.sendAt, hm) }.getOrElse { throw DomainException("invalid-time", "Use HH:mm") }
        jdbc.update(
            "insert into nursery.setting (tenant_id, send_at, auto_send) values (?, ?, ?) on conflict (tenant_id) do update set send_at = excluded.send_at, auto_send = excluded.auto_send",
            tenant(), Time.valueOf(at), b.autoSend,
        )
        audit.record("nursery.settings.update", "NurserySetting", null, after = mapOf("sendAt" to b.sendAt, "autoSend" to b.autoSend))
        return settings()
    }

    /** Children whose reports or authorizations use this file; null when none does. */
    @Transactional(readOnly = true)
    fun canReadPhoto(fileId: UUID): Boolean? {
        val uses = jdbc.query(
            """select r.student_id, r.status = 'SENT' from nursery.report_entry e join nursery.daily_report r on r.id = e.report_id where e.photo_file_id = ?
               union all select student_id, true from nursery.pickup_authorization where photo_file_id = ?""",
            { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getBoolean(2) }, fileId, fileId,
        )
        if (uses.isEmpty()) return null
        return uses.any { (student, sent) -> (sent || !access.isFamily()) && access.sees(student) }
    }

    companion object {
        private val MOODS = setOf("HAPPY", "CALM", "TIRED", "UPSET", "SICK")
        private val KINDS = setOf("MEAL", "NAP", "TOILET", "ACTIVITY", "PHOTO", "HEALTH", "INCIDENT")
        private val INCIDENTS = setOf("INJURY", "ILLNESS", "BEHAVIOR", "MEDICATION", "OTHER")
    }
}

@Component
class NurseryPhotoAccess(private val reports: ReportService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? = reports.canReadPhoto(fileId)
}

/** Sends each nursery's reports at its configured time. Reports written later go out on the next pass. */
@Component
class DailyReportSender(private val tenancy: TenancyApi, private val tx: TenantTransactions, private val reports: ReportService, private val access: NurseryAccess) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.nursery.sweep-interval-ms:300000}", initialDelayString = "\${taallam.nursery.sweep-interval-ms:300000}")
    fun sweep() {
        tenancy.activeTenantIds().forEach { t -> runCatching { sweep(t) }.onFailure { log.error("Could not send the daily reports of tenant {}", t, it) } }
    }

    fun sweep(tenantId: UUID): Int = tx.asSystem(tenantId) {
        if (tenancy.featureFlags()["nursery"] != true) return@asSystem 0
        val s = reports.settings()
        val local = access.now().atZone(access.zone())
        if (!s.autoSend || local.toLocalTime().isBefore(LocalTime.parse(s.sendAt))) 0 else reports.send(local.toLocalDate(), null)
    }
}

/** Seeds skill areas, milestones and the sending time from the institution template (R33.1). */
@Component
class NurserySeeder(private val jdbc: JdbcTemplate, private val json: JsonMapper) : InstitutionSeeder {
    override val section = "nursery"
    override val order = 40

    override fun seed(part: JsonNode, branchId: UUID) {
        if (jdbc.queryForObject("select count(*) from nursery.skill_area", Int::class.java)!! > 0) return
        jdbc.update("insert into nursery.setting (tenant_id, send_at) values (?, ?::time) on conflict do nothing", tenant(), part.get("sendAt").asString())
        part.get("skillAreas").values().forEachIndexed { i, a ->
            val area = Ids.newId()
            jdbc.update("insert into nursery.skill_area (id, tenant_id, name, ordinal) values (?, ?, ?::jsonb, ?)", area, tenant(), json.writeValueAsString(a.get("name")), i)
            a.get("milestones").values().forEachIndexed { k, m ->
                jdbc.update(
                    "insert into nursery.milestone (id, tenant_id, skill_area_id, description, age_from_months, age_to_months, ordinal) values (?, ?, ?, ?::jsonb, ?, ?, ?)",
                    Ids.newId(), tenant(), area, json.writeValueAsString(m.get("description")), m.get("from").asInt(), m.get("to").asInt(), k,
                )
            }
        }
    }
}
