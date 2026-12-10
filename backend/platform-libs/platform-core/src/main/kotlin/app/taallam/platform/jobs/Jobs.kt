package app.taallam.platform.jobs

import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import org.slf4j.LoggerFactory
import org.springframework.jdbc.core.JdbcTemplate
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.time.Instant
import java.util.UUID
import java.util.concurrent.ExecutorService

enum class JobStatus { QUEUED, RUNNING, SUCCEEDED, FAILED, CANCELLED }

/** Contract schema Job, plus [result] for jobs whose outcome is a document (e.g. an import report). */
data class JobView(
    val id: UUID,
    val kind: String,
    val status: JobStatus,
    val progress: Int,
    val resultFileId: UUID?,
    val error: Map<String, Any?>?,
    val result: Map<String, Any?>?,
    @com.fasterxml.jackson.annotation.JsonIgnore val createdBy: UUID? = null,
)

/** Handed to running work: its own job id, and a way to report progress. */
interface JobProgress {
    val jobId: UUID

    fun update(percent: Int)
}

/** Outcome of a job: an optional generated file and an optional JSON-able result document. */
data class JobOutcome(val resultFileId: UUID? = null, val result: Any? = null)

/**
 * Runs long work (imports, exports, bulk generation) outside the request, in the caller's tenant and identity.
 * State is persisted so clients poll `GET /api/v1/jobs/{id}`. Running work refreshes `updated_at` on every progress
 * report; a QUEUED/RUNNING job silent for [STALE_MINUTES] (its process stopped) is reported as FAILED "interrupted".
 */
class JobService(
    private val jdbc: JdbcTemplate,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
    private val executor: ExecutorService,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    fun start(kind: String, work: (JobProgress) -> JobOutcome): JobView {
        val ctx = TaallamContext.require()
        val tenant = ctx.requireTenant()
        val id = Ids.newId()
        val now = Timestamp.from(Instant.now())
        tx.newTransaction {
            jdbc.update(
                "insert into platform.job(id, tenant_id, kind, status, progress, created_by, created_at, updated_at) values (?, ?, ?, 'QUEUED', 0, ?, ?, ?)",
                id, tenant, kind, ctx.userId, now, now,
            )
        }
        executor.submit {
            TaallamContext.runWith(ctx) {
                set(id, "status = 'RUNNING'")
                try {
                    val progress = object : JobProgress {
                        override val jobId = id

                        override fun update(percent: Int) = set(id, "progress = ?", percent.coerceIn(0, 99))
                    }
                    val outcome = work(progress)
                    set(
                        id, "status = 'SUCCEEDED', progress = 100, result_file_id = ?, result = ?::jsonb",
                        outcome.resultFileId, outcome.result?.let { json.writeValueAsString(it) },
                    )
                } catch (e: Exception) {
                    log.error("Job {} ({}) failed", id, kind, e)
                    val code = (e as? app.taallam.kernel.DomainException)?.code ?: "job-failed"
                    val detail = (e as? app.taallam.kernel.DomainException)?.message ?: "The job failed"
                    set(id, "status = 'FAILED', error = ?::jsonb", json.writeValueAsString(mapOf("status" to 422, "code" to code, "detail" to detail)))
                }
            }
        }
        return JobView(id, kind, JobStatus.QUEUED, 0, null, null, null)
    }

    fun get(id: UUID): JobView = tx.newTransaction {
        jdbc.query(
            """select id, kind, progress, result_file_id, result::text r, created_by,
                      case when status in ('QUEUED', 'RUNNING') and updated_at < now() - make_interval(mins => $STALE_MINUTES) then 'FAILED' else status end status,
                      case when status in ('QUEUED', 'RUNNING') and updated_at < now() - make_interval(mins => $STALE_MINUTES)
                           then '{"status":500,"code":"interrupted","detail":"The job was interrupted"}' else error::text end e
               from platform.job where id = ?""",
            { rs, _ ->
                JobView(
                    rs.getObject("id", UUID::class.java), rs.getString("kind"), JobStatus.valueOf(rs.getString("status")), rs.getInt("progress"),
                    rs.getObject("result_file_id", UUID::class.java), rs.getString("e")?.let { json.readValue<Map<String, Any?>>(it) },
                    rs.getString("r")?.let { json.readValue<Map<String, Any?>>(it) }, rs.getObject("created_by", UUID::class.java),
                )
            },
            id,
        ).firstOrNull()
    } ?: throw NotFoundException("Job", id)

    companion object {
        const val STALE_MINUTES = 10
    }

    private fun set(id: UUID, assignments: String, vararg args: Any?) {
        tx.newTransaction {
            jdbc.update("update platform.job set $assignments, updated_at = now() where id = ?", *args, id)
        }
    }
}
