package app.taallam.content.internal

import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpStatus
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
import java.util.UUID

@RestController
@RequestMapping("/api/v1")
class ContentController(private val content: ContentService, private val homework: HomeworkService, private val views: ContentViews) {

    @GetMapping("/content")
    @RequiresPermission("content:item:view")
    fun list(
        @RequestParam(required = false) subjectId: UUID?,
        @RequestParam(required = false) lessonId: UUID?,
        @RequestParam(required = false) q: String?,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(required = false) limit: Int?,
    ) = content.list(subjectId, lessonId, q, cursor, limit)

    @PostMapping("/content")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("content:item:create")
    fun create(@RequestBody b: ContentWriteDto) = content.create(b)

    @GetMapping("/content/{id}")
    @RequiresPermission("content:item:view")
    fun get(@PathVariable id: UUID, @RequestParam(required = false) version: Int?) = content.get(id, version).also { views.record(id) }

    @PutMapping("/content/{id}")
    @RequiresPermission("content:item:update")
    fun save(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: ContentWriteDto) = content.saveDraft(id, b, ifMatch)

    @DeleteMapping("/content/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("content:item:update")
    fun delete(@PathVariable id: UUID) = content.delete(id)

    @PostMapping("/content/{id}/publish")
    @RequiresPermission("content:item:publish")
    fun publish(@PathVariable id: UUID, @RequestBody b: PublishDto) = content.publish(id, b)

    @DeleteMapping("/content/{id}/publish")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("content:item:publish")
    fun unpublish(@PathVariable id: UUID) = content.unpublish(id)

    @PostMapping("/content/{id}/shares")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("content:item:share")
    fun share(@PathVariable id: UUID, @RequestBody b: ShareDto) = content.share(id, b)

    @DeleteMapping("/content/{id}/shares/{teacherId}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("content:item:share")
    fun unshare(@PathVariable id: UUID, @PathVariable teacherId: UUID) = content.unshare(id, teacherId)

    @PostMapping("/content/{id}/copy")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("content:item:create")
    fun copy(@PathVariable id: UUID) = content.copy(id)

    @GetMapping("/content/{id}/offline-package")
    @RequiresPermission("content:item:view")
    fun offlinePackage(@PathVariable id: UUID) = content.offlinePackage(id).also { views.record(id) }

    @GetMapping("/homework")
    @RequiresPermission("homework:item:view")
    fun homeworkList(
        @RequestParam(required = false) classId: UUID?,
        @RequestParam(required = false) studentId: UUID?,
        @RequestParam(required = false) status: HomeworkStatus?,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(required = false) limit: Int?,
    ) = homework.list(classId, studentId, status, cursor, limit)

    @PostMapping("/homework")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("homework:item:create")
    fun createHomework(@RequestBody b: HomeworkWriteDto) = homework.create(b)

    @GetMapping("/homework/{id}")
    @RequiresPermission("homework:item:view")
    fun getHomework(@PathVariable id: UUID) = homework.get(id)

    @PutMapping("/homework/{id}")
    @RequiresPermission("homework:item:create")
    fun updateHomework(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: HomeworkWriteDto) = homework.update(id, b, ifMatch)

    @DeleteMapping("/homework/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("homework:item:create")
    fun deleteHomework(@PathVariable id: UUID) = homework.delete(id)

    @GetMapping("/homework/{id}/submissions")
    @RequiresPermission("homework:submission:view")
    fun submissions(@PathVariable id: UUID) = homework.submissionsOf(id)

    @PostMapping("/homework/{id}/submissions")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("homework:submission:create")
    fun submit(@PathVariable id: UUID, @RequestBody b: SubmissionWriteDto) = homework.submit(id, b)

    @PostMapping("/submissions/{id}/grade")
    @RequiresPermission("homework:submission:grade")
    fun grade(@PathVariable id: UUID, @RequestBody b: GradeDto) = homework.grade(id, b)
}
