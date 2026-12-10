package app.taallam.imports.internal

import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.NotFoundException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.imports.ImportError
import app.taallam.platform.imports.ImportHandler
import app.taallam.platform.imports.ImportRowOutcome
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import org.slf4j.LoggerFactory
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.time.Instant
import java.util.UUID

enum class RowStatus { VALID, INVALID, CREATED, UPDATED, SKIPPED }

data class RowReport(val row: Int, val status: RowStatus, val errors: List<ImportError>, val createdId: UUID?)

/** Contract schema ImportReport. */
data class ImportReport(
    val jobId: UUID,
    val entity: String,
    val dryRun: Boolean,
    val total: Int,
    val valid: Int,
    val invalid: Int,
    val committed: Int,
    val rows: List<RowReport>,
)

/**
 * Import framework (R2.6): reads xlsx/csv, validates every row with the entity's [ImportHandler] (dry run), then commits
 * valid rows one transaction each, so one bad row never loses the others ("partial commit"). With skipInvalidRows=false
 * nothing is written unless every row is valid.
 */
@Service
class ImportEngine(
    handlers: List<ImportHandler>,
    private val files: FilesApi,
    private val jobs: JobService,
    private val tx: TenantTransactions,
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
) {
    private val log = LoggerFactory.getLogger(javaClass)
    private val byEntity = handlers.associateBy { it.entity }

    fun handler(entity: String): ImportHandler = byEntity[entity] ?: throw DomainException("import-not-supported", "Importing $entity is not supported")

    fun start(entity: String, fileId: UUID, dryRun: Boolean, options: Map<String, Any?>, sourceRunId: UUID? = null): JobView {
        val handler = handler(entity)
        val file = files.requireOwnReadyFile(fileId, FilePurpose.IMPORT)
        val skipInvalid = (options["skipInvalidRows"] as? Boolean) ?: true
        // Options are validated up front so an obviously wrong request fails before a job is queued.
        tx.newTransaction { handler.open(options) }
        val job = jobs.start("import:$entity") { progress ->
            val rows = files.open(fileId).use { SheetReader.read(it, file.mime, handler.columns) }
            progress.update(5)
            val session = tx.newTransaction { handler.open(options) }
            val validated = tx.newTransaction { rows.map { it to session.validate(it) } }
            progress.update(if (dryRun) 95 else 30)
            val invalid = validated.count { it.second.isNotEmpty() }
            val reports = ArrayList<RowReport>(rows.size)
            var committed = 0
            if (dryRun || (!skipInvalid && invalid > 0)) {
                validated.forEach { (row, errors) -> reports += RowReport(row.number, if (errors.isEmpty()) RowStatus.VALID else RowStatus.INVALID, errors, null) }
            } else {
                validated.forEachIndexed { i, (row, errors) ->
                    if (errors.isNotEmpty()) {
                        reports += RowReport(row.number, RowStatus.INVALID, errors, null)
                    } else {
                        val result = runCatching { tx.newTransaction { session.commit(row) } }
                        result.onSuccess { c ->
                            if (c.outcome != ImportRowOutcome.SKIPPED) committed++
                            reports += RowReport(row.number, RowStatus.valueOf(c.outcome.name), emptyList(), c.id)
                        }.onFailure { e ->
                            val (code, msg) = (e as? DomainException)?.let { it.code to (it.message ?: it.code) } ?: ("commit-failed" to "The row could not be saved")
                            if (e !is DomainException) log.warn("Import row {} failed", row.number, e)
                            reports += RowReport(row.number, RowStatus.INVALID, listOf(ImportError("", code, msg)), null)
                        }
                    }
                    if (i % 25 == 0) progress.update(30 + 65 * i / validated.size.coerceAtLeast(1))
                }
            }
            val jobId = progress.jobId
            JobOutcome(
                result = ImportReport(jobId, entity, dryRun, rows.size, reports.count { it.status != RowStatus.INVALID }, reports.count { it.status == RowStatus.INVALID }, committed, reports),
            )
        }
        tx.newTransaction {
            jdbc.update(
                "insert into imports.import_run(id, tenant_id, entity, file_id, options, dry_run, skip_invalid, source_run_id, created_by, created_at) values (?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?)",
                job.id, TaallamContext.require().requireTenant(), entity, fileId, json.writeValueAsString(options), dryRun, skipInvalid, sourceRunId,
                TaallamContext.require().userId, Timestamp.from(Instant.now()),
            )
        }
        return job
    }

    /** Commits a previous dry run: validates again (data may have changed) and writes the valid rows. */
    fun commit(runId: UUID, skipInvalidRows: Boolean): JobView {
        val run = run(runId)
        if (!run.dryRun) throw DomainException("already-committed", "This run was not a dry run")
        val options = run.options + ("skipInvalidRows" to skipInvalidRows)
        return start(run.entity, run.fileId, false, options, runId)
    }

    fun report(runId: UUID): Map<String, Any?> {
        run(runId)
        val job = jobs.get(runId)
        return when (job.status.name) {
            "SUCCEEDED" -> job.result ?: throw IllegalStateException("Import job without report")
            "FAILED" -> throw DomainException((job.error?.get("code") as? String) ?: "import-failed", (job.error?.get("detail") as? String) ?: "The import failed")
            else -> throw app.taallam.kernel.ConflictException("not-ready", "The report is not ready yet (status ${job.status})")
        }
    }

    private data class Run(val entity: String, val fileId: UUID, val options: Map<String, Any?>, val dryRun: Boolean, val createdBy: UUID?)

    private fun run(id: UUID): Run {
        val run = tx.newTransaction {
            jdbc.query(
                "select entity, file_id, options::text o, dry_run, created_by from imports.import_run where id = ?",
                { rs, _ -> Run(rs.getString("entity"), rs.getObject("file_id", UUID::class.java), json.readValue(rs.getString("o")), rs.getBoolean("dry_run"), rs.getObject("created_by", UUID::class.java)) },
                id,
            ).firstOrNull()
        } ?: throw NotFoundException("Import", id)
        if (run.createdBy != TaallamContext.require().userId) throw NotFoundException("Import", id)
        return run
    }

}
