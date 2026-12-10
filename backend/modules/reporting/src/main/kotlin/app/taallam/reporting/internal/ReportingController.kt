package app.taallam.reporting.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobView
import app.taallam.platform.search.SearchHit
import app.taallam.platform.search.SearchProvider
import app.taallam.platform.search.SearchText
import app.taallam.platform.search.inLocale
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.net.URI
import java.util.UUID

data class ExportRequest(val entity: String, val filter: Map<String, Any?>? = null, val format: String, val columns: List<String>? = null)

/** M35: global search, general export and the report builder. */
@RestController
@RequestMapping("/api/v1")
class ReportingController(private val providers: List<SearchProvider>, private val engine: ReportEngine, private val reports: SavedReports, private val files: ReportFiles) {

    /** Each module answers for its own records within the caller's permissions and scope; groups come best match first. */
    @GetMapping("/search")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun search(@RequestParam q: String, @RequestParam(required = false) types: List<String>?, @RequestParam(required = false) limit: Int?): List<SearchHit> {
        if (SearchText.normalize(q).length < 2) throw DomainException("query-too-short", "Type at least two letters or digits")
        val known = providers.flatMap { p -> p.types.map { it to p } }.sortedBy { ORDER.indexOf(it.first) }
        types?.firstOrNull { t -> known.none { it.first == t } }?.let { throw DomainException("unknown-type", "There is nothing of type $it to search") }
        val perType = (limit ?: 5).coerceIn(1, 20)
        return known.filter { types.isNullOrEmpty() || it.first in types }
            .map { (type, p) -> p.search(type, q.take(100), perType) }
            .filter { it.isNotEmpty() }
            .sortedByDescending { group -> group.maxOf { it.score } }
            .flatten()
    }

    @PostMapping("/exports")
    @RequiresPermission("common:export:run")
    fun export(@RequestBody b: ExportRequest): ResponseEntity<JobView> {
        val format = FileFormat.of(b.format)
        val source = engine.sources().firstOrNull { it.key == b.entity } ?: throw DomainException("unknown-source", "There is no such list, or you may not read it", mapOf("field" to "entity"))
        val columns = b.columns?.takeIf { it.isNotEmpty() } ?: source.fields.map { it.key }.filterNot { it.endsWith(ReportEngine.MONTH) }
        val spec = ReportSpec(b.entity, columns.map { ReportColumn(it) }, SavedReports.filters(b.filter.orEmpty()))
        return accepted(files.start("common.export", source.label.inLocale(TaallamContext.require().locale), spec, format))
    }

    /** What can be exported: the same lists the report builder reads, for roles that export but do not build reports. */
    @GetMapping("/exports/sources")
    @RequiresPermission("common:export:run")
    fun exportSources() = engine.sources()

    @GetMapping("/reports")
    @RequiresPermission("common:report:view")
    fun list() = reports.list()

    @PostMapping("/reports")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("common:report:create")
    fun create(@RequestBody b: ReportDefinitionDto) = reports.create(b)

    @GetMapping("/reports/sources")
    @RequiresPermission("common:report:view")
    fun sources() = engine.sources()

    /** Runs a definition that is not saved, for the builder's live preview. */
    @PostMapping("/reports/preview")
    @RequiresPermission("common:report:view")
    fun preview(@RequestBody b: ReportDefinitionDto): TableReport = shown(engine.run(b.spec()), PREVIEW_ROWS)

    @GetMapping("/reports/{id}")
    @RequiresPermission("common:report:view")
    fun get(@PathVariable id: UUID) = reports.get(id)

    @PutMapping("/reports/{id}")
    @RequiresPermission("common:report:create")
    fun update(@PathVariable id: UUID, @RequestBody b: ReportDefinitionDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?) = reports.update(id, b, ifMatch)

    @DeleteMapping("/reports/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("common:report:create")
    fun delete(@PathVariable id: UUID) = reports.delete(id)

    @PostMapping("/reports/{id}/run")
    @RequiresPermission("common:report:view")
    fun run(@PathVariable id: UUID, @RequestParam(defaultValue = "JSON") format: String, @RequestBody(required = false) filters: Map<String, Any?>?): ResponseEntity<*> {
        val (report, spec) = reports.forRun(id, filters.orEmpty())
        if (format.uppercase() == "JSON") return ResponseEntity.ok(shown(engine.run(spec), SCREEN_ROWS))
        return accepted(files.start("common.report", report.name!!.inLocale(TaallamContext.require().locale), spec, FileFormat.of(format)))
    }

    private fun shown(t: TableReport, max: Int) = if (t.rows.size <= max) t else t.copy(rows = t.rows.take(max), truncated = true)

    private fun accepted(job: JobView): ResponseEntity<JobView> = ResponseEntity.accepted().location(URI.create("/api/v1/jobs/${job.id}")).body(job)

    companion object {
        private const val PREVIEW_ROWS = 100
        private const val SCREEN_ROWS = 2_000
        private val ORDER = listOf("STUDENT", "GUARDIAN", "STAFF", "CLASS", "SUBJECT", "INVOICE", "RECEIPT", "CONTENT", "QUESTION")
    }
}
