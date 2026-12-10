package app.taallam.assessment.internal

import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpStatus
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

/** M14 online exams: sittings, the student's attempt, monitoring and essay marking. */
@RestController
@RequestMapping("/api/v1")
class OnlineExamController(private val online: OnlineExamService) {
    @GetMapping("/exams/{id}/sittings")
    @RequiresPermission("exams:sitting:view")
    fun sittings(@PathVariable id: UUID) = online.sittingsOf(id)

    @PostMapping("/exams/{id}/sittings")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("exams:sitting:create")
    fun schedule(@PathVariable id: UUID, @RequestBody b: SittingDto) = online.schedule(id, b)

    @GetMapping("/sittings/{id}/monitor")
    @RequiresPermission("exams:sitting:monitor")
    fun monitor(@PathVariable id: UUID) = online.monitor(id)

    @PutMapping("/sittings/{id}/accommodations")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("exams:sitting:update")
    fun accommodations(@PathVariable id: UUID, @RequestBody b: List<AccommodationDto>) = online.setAccommodations(id, b)

    @GetMapping("/me/exams")
    @RequiresPermission("exams:attempt:take")
    fun mine() = online.mine()

    @GetMapping("/students/{studentId}/exams")
    @RequiresPermission("grading:result:view")
    fun ofStudent(@PathVariable studentId: UUID) = online.ofStudent(studentId)

    @PostMapping("/sittings/{id}/attempts")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("exams:attempt:take")
    fun start(@PathVariable id: UUID, @RequestBody(required = false) b: StartAttemptDto?) = online.start(id, b ?: StartAttemptDto())

    @GetMapping("/attempts/{id}")
    @RequiresPermission("exams:attempt:take")
    fun resume(@PathVariable id: UUID) = online.resume(id)

    @PostMapping("/attempts/{id}/answers")
    @ResponseStatus(HttpStatus.ACCEPTED)
    @RequiresPermission("exams:attempt:take")
    fun save(@PathVariable id: UUID, @RequestBody b: List<AnswerSaveDto>, @RequestHeader("X-Device-Id", required = false) device: String?) =
        online.save(id, b, device)

    @PostMapping("/attempts/{id}/events")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("exams:attempt:take")
    fun events(@PathVariable id: UUID, @RequestBody b: List<IntegrityEventDto>, @RequestHeader("X-Device-Id", required = false) device: String?) =
        online.logEvents(id, b, device)

    @PostMapping("/attempts/{id}/submit")
    @RequiresPermission("exams:attempt:take")
    fun submit(@PathVariable id: UUID, @RequestBody(required = false) b: List<AnswerSaveDto>?, @RequestHeader("X-Device-Id", required = false) device: String?) =
        online.submit(id, b.orEmpty(), device)

    @GetMapping("/grading-queue")
    @RequiresPermission("exams:essay:grade")
    fun queue(@RequestParam(required = false) sittingId: UUID?) = online.gradingQueue(sittingId)

    @PostMapping("/attempts/{id}/essay-grades")
    @RequiresPermission("exams:essay:grade")
    fun gradeEssay(@PathVariable id: UUID, @RequestBody b: EssayGradeDto) = online.gradeEssay(id, b)
}
