package app.taallam.reporting.internal

import app.taallam.identity.IdentityApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.persistence.dbJson
import org.springframework.dao.OptimisticLockingFailureException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.time.Clock
import java.util.UUID

/** Contract schema ReportDefinition. */
data class ReportDefinitionDto(
    val id: UUID? = null,
    val name: LocalizedText? = null,
    val source: String,
    val columns: List<ReportColumn>,
    val filters: List<ReportFilter> = emptyList(),
    val groupBy: List<String> = emptyList(),
    val sort: List<ReportSort> = emptyList(),
    val sharedWithRoles: List<String> = emptyList(),
    val mine: Boolean? = null,
    val ownerName: String? = null,
    val version: Long? = null,
)

internal fun ReportDefinitionDto.spec() = ReportSpec(source, columns, filters, groupBy, sort)

/**
 * Saved reports. Their owner changes them; people whose active role is in `sharedWithRoles` run them. Sharing hands
 * over the layout only: rows are always read with the permissions and scope of whoever runs it.
 */
@Service
class SavedReports(private val jdbc: JdbcTemplate, private val engine: ReportEngine, private val identity: IdentityApi, private val audit: AuditTrail, private val clock: Clock) {
    private data class Row(val id: UUID, val owner: UUID, val name: LocalizedText, val spec: ReportSpec, val roles: List<String>, val version: Long)

    @Transactional(readOnly = true)
    fun list(): List<ReportDefinitionDto> {
        val role = role()
        val rows = rows("deleted_at is null order by created_at").filter { visible(it, role) && engine.canRead(it.spec.source) }
        val names = rows.map { it.owner }.toSet().associateWith { identity.displayName(it) }
        return rows.map { dto(it, names[it.owner]) }
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): ReportDefinitionDto = load(id).let { dto(it, identity.displayName(it.owner)) }

    @Transactional
    fun create(b: ReportDefinitionDto): ReportDefinitionDto {
        val name = check(b)
        val ctx = TaallamContext.require()
        val id = Ids.newId()
        val now = Timestamp.from(clock.instant())
        jdbc.update(
            """insert into reporting.report (id, tenant_id, owner_id, name, source, definition, shared_with_roles, created_at, updated_at)
               values (?, ?, ?, ?::jsonb, ?, ?::jsonb, ?::jsonb, ?, ?)""",
            id, ctx.requireTenant(), ctx.requireUser(), name, b.source, dbJson.writeValueAsString(b.spec()), dbJson.writeValueAsString(b.sharedWithRoles.distinct()), now, now,
        )
        audit.record("common.report.create", "Report", id, after = mapOf("source" to b.source, "sharedWithRoles" to b.sharedWithRoles))
        return get(id)
    }

    @Transactional
    fun update(id: UUID, b: ReportDefinitionDto, ifMatch: String?): ReportDefinitionDto {
        val r = own(id)
        val name = check(b)
        val expected = Versioning.parse(ifMatch) ?: r.version
        val changed = jdbc.update(
            """update reporting.report set name = ?::jsonb, source = ?, definition = ?::jsonb, shared_with_roles = ?::jsonb, version = version + 1, updated_at = ?
               where id = ? and version = ? and deleted_at is null""",
            name, b.source, dbJson.writeValueAsString(b.spec()), dbJson.writeValueAsString(b.sharedWithRoles.distinct()), Timestamp.from(clock.instant()), id, expected,
        )
        if (changed == 0) throw OptimisticLockingFailureException("Version $expected is stale")
        audit.record("common.report.update", "Report", id, after = mapOf("source" to b.source, "sharedWithRoles" to b.sharedWithRoles))
        return get(id)
    }

    @Transactional
    fun delete(id: UUID) {
        own(id)
        jdbc.update("update reporting.report set deleted_at = ?, version = version + 1 where id = ?", Timestamp.from(clock.instant()), id)
        audit.record("common.report.delete", "Report", id)
    }

    /** The report with filters given for this run only: they replace the saved filters on the same fields, and null removes them. */
    @Transactional(readOnly = true)
    fun forRun(id: UUID, overrides: Map<String, Any?>): Pair<ReportDefinitionDto, ReportSpec> {
        val d = get(id)
        return d to d.spec().copy(filters = d.filters.filter { it.field !in overrides } + filters(overrides))
    }

    /** Returns the name as JSON. */
    private fun check(b: ReportDefinitionDto): String {
        val name = b.name?.takeIf { it.ar.length <= 120 && (it.en?.length ?: 0) <= 120 }
            ?: throw DomainException("invalid-report", "Give the report a name of up to 120 characters", mapOf("field" to "name"))
        if (b.sharedWithRoles.size > 20 || b.sharedWithRoles.any { !ROLE_KEY.matches(it) }) throw DomainException("invalid-report", "Roles are given by their keys", mapOf("field" to "sharedWithRoles"))
        engine.validate(b.spec())
        return dbJson.writeValueAsString(name.toMap())
    }

    private fun load(id: UUID): Row = rows("id = ? and deleted_at is null", id).firstOrNull()?.takeIf { visible(it, role()) } ?: throw NotFoundException("Report", id)

    private fun own(id: UUID): Row = load(id).also {
        if (it.owner != TaallamContext.require().userId) throw DomainException("report-read-only", "Only its owner can change this report; save a copy instead")
    }

    private fun role(): String? = TaallamContext.require().assignmentId?.let { identity.roleKeyOf(it) }

    private fun visible(r: Row, role: String?): Boolean = r.owner == TaallamContext.require().userId || role in r.roles

    private fun rows(where: String, vararg args: Any?): List<Row> = jdbc.query(
        "select id, owner_id, name::text n, definition::text d, shared_with_roles::text r, version from reporting.report where $where",
        { rs, _ ->
            Row(
                rs.getObject("id", UUID::class.java), rs.getObject("owner_id", UUID::class.java), dbJson.readValue(rs.getString("n")),
                dbJson.readValue(rs.getString("d")), dbJson.readValue(rs.getString("r")), rs.getLong("version"),
            )
        },
        *args,
    )

    private fun dto(r: Row, ownerName: String?) = ReportDefinitionDto(
        r.id, r.name, r.spec.source, r.spec.columns, r.spec.filters, r.spec.groupBy, r.spec.sort, r.roles, r.owner == TaallamContext.require().userId, ownerName, r.version,
    )

    companion object {
        private val ROLE_KEY = Regex("[a-z0-9-]{1,60}")

        /** `{field: value}`, `{field: [values]}` or `{field: {op, value}}`; null values are left out. */
        fun filters(m: Map<String, Any?>): List<ReportFilter> = m.mapNotNull { (field, v) ->
            when (v) {
                null -> null
                is Map<*, *> -> ReportFilter(
                    field,
                    FilterOp.entries.firstOrNull { it.name == v["op"] } ?: throw DomainException("invalid-report", "Unknown comparison ${v["op"]}", mapOf("field" to "filters")),
                    v["value"],
                )
                is List<*> -> ReportFilter(field, FilterOp.IN, v)
                else -> ReportFilter(field, FilterOp.EQ, v)
            }
        }
    }
}
