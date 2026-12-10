package app.taallam.support.internal

import app.taallam.platform.security.RequiresFeature
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PatchMapping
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

/** M10 endpoints: tickets, lesson Q&A and improvement plans. */
@RestController
@RequestMapping("/api/v1")
@RequiresFeature("support")
class SupportController(private val tickets: TicketService, private val qa: LessonQaService, private val plans: ImprovementPlanService) {

    @GetMapping("/tickets")
    @RequiresPermission("support:ticket:view")
    fun tickets(@RequestParam(required = false) status: String?, @RequestParam(required = false) cursor: String?, @RequestParam(required = false) limit: Int?) =
        tickets.list(status, cursor, limit)

    @PostMapping("/tickets")
    @RequiresPermission("support:ticket:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun createTicket(@RequestBody t: TicketWriteDto) = tickets.create(t)

    @GetMapping("/tickets/{id}")
    @RequiresPermission("support:ticket:view")
    fun ticket(@PathVariable id: UUID): ResponseEntity<TicketDto> = tickets.get(id).let { ResponseEntity.ok().eTag(it.version.toString()).body(it) }

    @PatchMapping("/tickets/{id}")
    @RequiresPermission("support:ticket:update")
    fun updateTicket(@PathVariable id: UUID, @RequestBody t: TicketWriteDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ResponseEntity<TicketDto> =
        tickets.update(id, t, ifMatch).let { ResponseEntity.ok().eTag(it.version.toString()).body(it) }

    @PostMapping("/tickets/{id}/comments")
    @RequiresPermission("support:ticket:comment")
    @ResponseStatus(HttpStatus.CREATED)
    fun comment(@PathVariable id: UUID, @RequestBody c: CommentWriteDto) = tickets.comment(id, c)

    @GetMapping("/lessons/{id}/questions")
    @RequiresPermission("support:lesson-question:view")
    fun questions(@PathVariable id: UUID) = qa.list(id)

    @PostMapping("/lessons/{id}/questions")
    @RequiresPermission("support:lesson-question:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun ask(@PathVariable id: UUID, @RequestBody t: TextDto) = qa.ask(id, t)

    @PostMapping("/lesson-questions/{id}/answers")
    @RequiresPermission("support:lesson-question:answer")
    @ResponseStatus(HttpStatus.CREATED)
    fun answer(@PathVariable id: UUID, @RequestBody t: TextDto) = qa.answer(id, t)

    @GetMapping("/improvement-plans")
    @RequiresPermission("support:improvement-plan:view")
    fun plans(@RequestParam(required = false) studentId: UUID?) = plans.list(studentId)

    @PostMapping("/improvement-plans")
    @RequiresPermission("support:improvement-plan:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun createPlan(@RequestBody p: ImprovementPlanDto) = plans.create(p)

    @PutMapping("/improvement-plans/{id}")
    @RequiresPermission("support:improvement-plan:update")
    fun updatePlan(@PathVariable id: UUID, @RequestBody p: ImprovementPlanDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ResponseEntity<ImprovementPlanDto> =
        plans.update(id, p, ifMatch).let { ResponseEntity.ok().eTag(it.version.toString()).body(it) }
}
