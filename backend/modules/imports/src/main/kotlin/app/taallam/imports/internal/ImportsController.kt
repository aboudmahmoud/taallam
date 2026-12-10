package app.taallam.imports.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.jobs.JobView
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.ContentDisposition
import org.springframework.http.HttpHeaders
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.RestController
import java.net.URI
import java.util.UUID

data class ImportRequest(val entity: String? = null, val fileId: UUID, val dryRun: Boolean? = null, val options: Map<String, Any?>? = null)
data class CommitBody(val skipInvalidRows: Boolean? = null)

@RestController
@RequestMapping("/api/v1/imports")
class ImportsController(private val engine: ImportEngine) {

    @PostMapping
    @RequiresPermission("common:import:run")
    fun start(@RequestBody b: ImportRequest): ResponseEntity<JobView> {
        val entity = b.entity ?: throw DomainException("entity-required", "entity is required")
        return accepted(engine.start(entity, b.fileId, b.dryRun ?: true, b.options.orEmpty()))
    }

    @GetMapping("/templates/{entity}")
    @RequiresPermission("common:import:run")
    fun template(@PathVariable entity: String, @RequestParam(defaultValue = "ar") locale: String): ResponseEntity<ByteArray> {
        val bytes = TemplateWriter.write(engine.handler(entity).columns, locale)
        return ResponseEntity.ok()
            .contentType(MediaType.parseMediaType("application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"))
            .header(HttpHeaders.CONTENT_DISPOSITION, ContentDisposition.attachment().filename("${entity.lowercase()}-template.xlsx").build().toString())
            .body(bytes)
    }

    @GetMapping("/{id}/report")
    @RequiresPermission("common:import:run")
    fun report(@PathVariable id: UUID) = engine.report(id)

    @PostMapping("/{id}/commit")
    @RequiresPermission("common:import:run")
    fun commit(@PathVariable id: UUID, @RequestBody(required = false) b: CommitBody?) = accepted(engine.commit(id, b?.skipInvalidRows ?: true))

    private fun accepted(job: JobView) = ResponseEntity.accepted().location(URI.create("/api/v1/jobs/${job.id}")).body(job)
}
