package app.taallam.files.internal

import app.taallam.files.FilePurpose
import app.taallam.files.FileStatus
import app.taallam.platform.security.RequiresPermission
import jakarta.servlet.http.HttpServletRequest
import org.springframework.core.io.InputStreamResource
import org.springframework.http.ContentDisposition
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import org.springframework.web.servlet.support.ServletUriComponentsBuilder
import java.time.Instant
import java.util.UUID

data class CreateUploadBody(val fileName: String, val mime: String, val size: Long, val purpose: FilePurpose, val sha256: String? = null)

data class UploadTicket(val fileId: UUID, val uploadUrl: String, val method: String, val headers: Map<String, String>, val expiresAt: Instant)

data class FileInfo(
    val id: UUID, val fileName: String, val mime: String, val size: Long?, val status: FileStatus,
    val downloadUrl: String?, val expiresAt: Instant?,
)

@RestController
@RequestMapping("/api/v1/files")
class FilesController(private val files: FilesService) {

    @PostMapping
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun createUpload(@RequestBody body: CreateUploadBody): UploadTicket {
        val f = files.createUpload(UploadRequest(body.fileName, body.mime, body.size, body.purpose, body.sha256))
        return UploadTicket(f.id, "${base()}/api/v1/files/${f.id}/content", "PUT", mapOf("Content-Type" to f.mime), f.uploadExpiresAt)
    }

    /** Upload target of the ticket. The body is the raw file content; the caller's bearer token is required. */
    @PutMapping("/{id}/content")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun upload(@PathVariable id: UUID, request: HttpServletRequest): FileInfo {
        val f = request.inputStream.use { files.receive(id, it) }
        return FileInfo(f.id, f.fileName, f.mime, f.size, f.status, null, null)
    }

    @GetMapping("/{id}")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun get(@PathVariable id: UUID): FileInfo {
        val (f, link) = files.describe(id, base())
        return FileInfo(f.id, f.fileName, f.mime, f.size, f.status, link?.url, link?.expiresAt)
    }

    @GetMapping("/{id}/content")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun download(@PathVariable id: UUID, @RequestParam t: UUID, @RequestParam exp: Long, @RequestParam sig: String): ResponseEntity<InputStreamResource> {
        val (f, stream) = files.openSigned(id, t, exp, sig)
        return ResponseEntity.ok()
            .contentType(MediaType.parseMediaType(f.mime))
            .header(HttpHeaders.CONTENT_DISPOSITION, ContentDisposition.attachment().filename(f.fileName, Charsets.UTF_8).build().toString())
            .header("X-Content-Type-Options", "nosniff")
            .header(HttpHeaders.CACHE_CONTROL, "private, no-store")
            .body(InputStreamResource(stream))
    }

    private fun base() = ServletUriComponentsBuilder.fromCurrentContextPath().build().toUriString()
}
