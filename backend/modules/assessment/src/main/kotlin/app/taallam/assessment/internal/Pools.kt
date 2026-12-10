package app.taallam.assessment.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.persistence.dbJson
import app.taallam.platform.search.SearchHit
import app.taallam.platform.search.SearchProvider
import app.taallam.platform.search.inLocale
import app.taallam.platform.security.Authz
import org.springframework.dao.OptimisticLockingFailureException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.util.UUID

/** Contract schema QuestionPool. [questionIds] lists the questions the caller may see; [approved] counts those an exam can draw. */
data class QuestionPoolDto(
    val id: UUID? = null,
    val subjectId: UUID,
    val name: LocalizedText,
    val questionIds: List<UUID> = emptyList(),
    val approved: Int? = null,
    val canEdit: Boolean? = null,
    val version: Long? = null,
)

/**
 * Question pools (R14.4): named sets of questions of one subject. A blueprint rule with a pool draws only from it, so
 * each exam copy or make-up attempt can take different questions of equal standing. Whoever may see the subject's bank
 * sees its pools; the author and the department change them.
 */
@Service
class QuestionPoolService(
    private val questions: QuestionRepository,
    private val access: AssessmentAccess,
    private val academic: AcademicApi,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
) {
    private data class Row(val id: UUID, val subjectId: UUID, val name: LocalizedText, val createdBy: UUID?, val version: Long)

    @Transactional(readOnly = true)
    fun list(subjectId: UUID?): List<QuestionPoolDto> {
        val rows = rows("deleted_at is null and (?::uuid is null or subject_id = ?::uuid) order by created_at, id", subjectId, subjectId).filter(::visible)
        val items = items(rows.map { it.id })
        val byId = questions.findAllByIdInAndDeletedAtIsNull(items.values.flatten().toSet()).associateBy { it.id }
        return rows.map { r -> dto(r, items[r.id].orEmpty().mapNotNull { byId[it] }) }
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): QuestionPoolDto = load(id).let { r -> dto(r, questionsOf(r.id)) }

    @Transactional
    fun create(b: QuestionPoolDto): QuestionPoolDto {
        academic.subject(b.subjectId) ?: throw DomainException("invalid-pool", "Unknown subject", mapOf("field" to "subjectId"))
        if (!access.seesSubject(b.subjectId)) throw DomainException("subject-not-taught", "You can add pools only for subjects you teach")
        val ids = check(b.subjectId, b, emptySet())
        val id = Ids.newId()
        val now = Timestamp.from(access.now())
        jdbc.update(
            "insert into assessment.question_pool (id, tenant_id, subject_id, name, created_at, created_by, updated_at, updated_by) values (?, ?, ?, ?::jsonb, ?, ?, ?, ?)",
            id, TaallamContext.require().requireTenant(), b.subjectId, dbJson.writeValueAsString(b.name.toMap()), now, access.userId(), now, access.userId(),
        )
        write(id, ids)
        audit.record("question-pool.create", "QuestionPool", id, after = mapOf("questions" to ids.size))
        return get(id)
    }

    /** Replaces the name and the questions. Questions of the pool the caller may not see stay in it. */
    @Transactional
    fun update(id: UUID, b: QuestionPoolDto, ifMatch: String?): QuestionPoolDto {
        val r = load(id)
        requireEditable(r)
        if (b.subjectId != r.subjectId) throw DomainException("invalid-pool", "A pool keeps its subject", mapOf("field" to "subjectId"))
        val current = questionsOf(id)
        val ids = check(r.subjectId, b, current.map { it.id }.toSet())
        val hidden = current.filterNot(::sees).map { it.id }
        val expected = Versioning.parse(ifMatch) ?: r.version
        val changed = jdbc.update(
            "update assessment.question_pool set name = ?::jsonb, version = version + 1, updated_at = ?, updated_by = ? where id = ? and version = ? and deleted_at is null",
            dbJson.writeValueAsString(b.name.toMap()), Timestamp.from(access.now()), access.userId(), id, expected,
        )
        if (changed == 0) throw OptimisticLockingFailureException("Version $expected is stale")
        jdbc.update("delete from assessment.question_pool_item where pool_id = ?", id)
        write(id, (ids + hidden).distinct())
        audit.record("question-pool.update", "QuestionPool", id, after = mapOf("questions" to ids.size))
        return get(id)
    }

    @Transactional
    fun delete(id: UUID) {
        requireEditable(load(id))
        jdbc.update("update assessment.question_pool set deleted_at = ?, version = version + 1 where id = ?", Timestamp.from(access.now()), id)
        audit.record("question-pool.delete", "QuestionPool", id)
    }

    /** The question ids of each pool, for a blueprint of an exam in [subjectId]; unknown or foreign pools are refused. */
    internal fun forBlueprint(ids: Set<UUID>, subjectId: UUID): Map<UUID, Set<UUID>> = ids.associateWith { id ->
        val r = load(id)
        if (r.subjectId != subjectId) throw DomainException("invalid-blueprint", "The pool belongs to another subject")
        items(listOf(id))[id].orEmpty().toSet()
    }

    private fun check(subjectId: UUID, b: QuestionPoolDto, present: Set<UUID>): List<UUID> {
        val ids = b.questionIds.distinct()
        if (ids.size > MAX) throw DomainException("invalid-pool", "A pool has at most $MAX questions", mapOf("field" to "questionIds"))
        val found = questions.findAllByIdInAndDeletedAtIsNull(ids).associateBy { it.id }
        ids.forEach { id ->
            val q = found[id]?.takeIf { sees(it) || it.id in present } ?: throw NotFoundException("Question", id)
            if (q.subjectId != subjectId) throw DomainException("invalid-pool", "Every question belongs to the pool's subject", mapOf("field" to "questionIds"))
        }
        return ids
    }

    private fun write(pool: UUID, ids: List<UUID>) {
        val tenant = TaallamContext.require().requireTenant()
        jdbc.batchUpdate("insert into assessment.question_pool_item (tenant_id, pool_id, question_id, ordinal) values (?, ?, ?, ?)", ids.mapIndexed { i, q -> arrayOf<Any>(tenant, pool, q, i) })
    }

    private fun load(id: UUID): Row = rows("id = ? and deleted_at is null", id).firstOrNull()?.takeIf(::visible) ?: throw NotFoundException("QuestionPool", id)

    private fun visible(r: Row) = r.createdBy == access.userId() || access.seesSubject(r.subjectId)

    /** The rule of the question list: your own, the approved ones of subjects you teach, or everything in an office's scope. */
    private fun sees(q: Question) = q.createdBy == access.userId() || (access.seesSubject(q.subjectId) && (!access.isTeacher() || q.status == QuestionStatus.APPROVED))

    private fun canEdit(r: Row) = r.createdBy == access.userId() || (!access.isTeacher() && Authz.has("questions:question:update") && access.seesSubject(r.subjectId))

    private fun requireEditable(r: Row) {
        if (!canEdit(r)) throw DomainException("pool-read-only", "Only the author or the department can change this pool")
    }

    private fun questionsOf(pool: UUID): List<Question> {
        val ids = items(listOf(pool))[pool].orEmpty()
        val byId = questions.findAllByIdInAndDeletedAtIsNull(ids).associateBy { it.id }
        return ids.mapNotNull { byId[it] }
    }

    private fun items(pools: List<UUID>): Map<UUID, List<UUID>> {
        if (pools.isEmpty()) return emptyMap()
        return jdbc.query(
            "select pool_id, question_id from assessment.question_pool_item where pool_id in (${pools.joinToString(",") { "?" }}) order by ordinal",
            { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getObject(2, UUID::class.java) }, *pools.toTypedArray(),
        ).groupBy({ it.first }, { it.second })
    }

    private fun rows(where: String, vararg args: Any?): List<Row> = jdbc.query(
        "select id, subject_id, name::text n, created_by, version from assessment.question_pool where $where",
        { rs, _ -> Row(rs.getObject("id", UUID::class.java), rs.getObject("subject_id", UUID::class.java), dbJson.readValue(rs.getString("n")), rs.getObject("created_by", UUID::class.java), rs.getLong("version")) },
        *args,
    )

    private fun dto(r: Row, qs: List<Question>): QuestionPoolDto {
        val shown = qs.filter(::sees)
        return QuestionPoolDto(r.id, r.subjectId, r.name, shown.map { it.id }, qs.count { it.status == QuestionStatus.APPROVED }, canEdit(r), r.version)
    }

    companion object {
        const val MAX = 500
    }
}

/** Bank questions in the global search, under the same rule as the question list. */
@Component
class QuestionSearch(private val jdbc: JdbcTemplate, private val access: AssessmentAccess, private val academic: AcademicApi) : SearchProvider {
    override val types = setOf("QUESTION")

    override fun search(type: String, q: String, limit: Int): List<SearchHit> {
        if (!Authz.has("questions:question:view")) return emptyList()
        val args = ArrayList<Any>(listOf(q, access.userId()))
        val scope = when (val s = access.scope()) {
            AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches -> "true"
            is AccessScope.Department -> subjects(s.subjectIds, args)
            is AccessScope.Assignments -> "status = 'APPROVED' and " + subjects(access.teacherSubjects().orEmpty(), args)
            else -> return emptyList()
        }
        val rows = jdbc.query(
            """select id, subject_id, search_text from assessment.question
               where deleted_at is null and platform.search_vector(search_text) @@ platform.search_query(?) and (created_by = ? or ($scope)) order by updated_at desc limit ?""",
            { rs, _ -> Triple(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getString(3)) }, *(args + limit).toTypedArray(),
        )
        val names = academic.subjects(rows.map { it.second }.toSet())
        val locale = TaallamContext.require().locale
        return rows.map { (id, subject, text) -> SearchHit("QUESTION", id, text.take(120), names[subject]?.name?.inLocale(locale), "/questions?id=$id", 0.4) }
    }

    private fun subjects(ids: Set<UUID>, args: MutableList<Any>): String {
        if (ids.isEmpty()) return "false"
        args.addAll(ids)
        return "subject_id in (${ids.joinToString(",") { "?" }})"
    }
}
