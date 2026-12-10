package app.taallam.communication.internal

import app.taallam.platform.jobs.JobView
import app.taallam.platform.security.RequiresFeature
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.DeleteMapping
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

/** M23–M24 REST endpoints. Sending also works here (same rules as STOMP), for clients that cannot keep a socket open. */
@RestController
@RequestMapping("/api/v1")
@RequiresFeature("chat")
class ChatController(private val chat: ChatService, private val policies: PolicyStore, private val moderation: ModerationService) {

    @GetMapping("/conversations")
    @RequiresPermission("chat:conversation:view")
    fun list(@RequestParam(required = false) cursor: String?, @RequestParam(required = false) limit: Int?) = chat.list(cursor, limit)

    @PostMapping("/conversations")
    @RequiresPermission("chat:conversation:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody c: ConversationCreateDto) = chat.create(c)

    @GetMapping("/conversations/{id}")
    @RequiresPermission("chat:conversation:view")
    fun get(@PathVariable id: UUID) = chat.get(id)

    @GetMapping("/conversations/{id}/messages")
    @RequiresPermission("chat:conversation:view")
    fun messages(
        @PathVariable id: UUID,
        @RequestParam(required = false) beforeSeq: Long?,
        @RequestParam(required = false) afterSeq: Long?,
        @RequestParam(required = false) limit: Int?,
    ) = chat.messages(id, beforeSeq, afterSeq, limit)

    @PostMapping("/conversations/{id}/messages")
    @RequiresPermission("chat:message:send")
    @ResponseStatus(HttpStatus.CREATED)
    fun send(@PathVariable id: UUID, @RequestBody s: MessageSendDto) = chat.send(id, s)

    @PostMapping("/conversations/{id}/read")
    @RequiresPermission("chat:conversation:view")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun read(@PathVariable id: UUID, @RequestBody r: ReadDto) = chat.read(id, r.lastReadSeq)

    @PatchMapping("/conversations/{id}/settings")
    @RequiresPermission("chat:conversation:view")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun settings(@PathVariable id: UUID, @RequestBody s: SettingsDto) = chat.settings(id, s)

    @PostMapping("/conversations/{id}/members")
    @RequiresPermission("chat:conversation:create")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun addMembers(@PathVariable id: UUID, @RequestBody m: MembersDto) = chat.addMembers(id, m.userIds)

    @PatchMapping("/messages/{id}")
    @RequiresPermission("chat:message:send")
    fun edit(@PathVariable id: UUID, @RequestBody p: MessagePatchDto) = chat.edit(id, p)

    @DeleteMapping("/messages/{id}")
    @RequiresPermission("chat:message:send")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun delete(@PathVariable id: UUID) = chat.delete(id)

    @PostMapping("/messages/{id}/report")
    @RequiresPermission("chat:message:report")
    @ResponseStatus(HttpStatus.CREATED)
    fun report(@PathVariable id: UUID, @RequestBody r: ReportDto) = chat.report(id, r)

    @GetMapping("/chat/contacts")
    @RequiresPermission("chat:conversation:create")
    fun contacts(@RequestParam(required = false) q: String?) = chat.contacts(q)

    @GetMapping("/chat/search")
    @RequiresPermission("chat:conversation:view")
    fun search(@RequestParam q: String, @RequestParam(required = false) conversationId: UUID?, @RequestParam(required = false) limit: Int?) =
        chat.search(q, conversationId, limit)

    @PostMapping("/chat/blocks")
    @RequiresPermission("chat:message:report")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun block(@RequestBody b: BlockDto) = chat.block(b.userId)

    @DeleteMapping("/chat/blocks/{userId}")
    @RequiresPermission("chat:message:report")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun unblock(@PathVariable userId: UUID) = chat.unblock(userId)

    @GetMapping("/chat/policy")
    @RequiresPermission("chat:policy:view")
    fun policy(): ResponseEntity<ChatPolicyDto> = policies.current().let { ResponseEntity.ok().eTag(it.version.toString()).body(it) }

    @PutMapping("/chat/policy")
    @RequiresPermission("chat:policy:update")
    fun savePolicy(@RequestBody p: ChatPolicyDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ResponseEntity<ChatPolicyDto> =
        policies.save(p, ifMatch).let { ResponseEntity.ok().eTag(it.version.toString()).body(it) }

    @GetMapping("/chat/moderation/reports")
    @RequiresPermission("chat:moderation:view")
    fun reports(@RequestParam(required = false) status: String?) = moderation.reports(status)

    @PostMapping("/chat/moderation/reports/{id}/decision")
    @RequiresPermission("chat:moderation:view")
    fun decide(@PathVariable id: UUID, @RequestBody d: ReportDecisionDto) = moderation.decide(id, d.status)

    @PostMapping("/chat/moderation/exports")
    @RequiresPermission("chat:moderation:export")
    fun export(@RequestBody r: ExportRequestDto): ResponseEntity<JobView> = ResponseEntity.accepted().body(moderation.export(r))
}

/** Announcements of the office (M25). */
@RestController
@RequestMapping("/api/v1/announcements")
class AnnouncementController(private val service: AnnouncementService) {
    @GetMapping
    @RequiresPermission("notifications:announcement:send")
    fun list(): List<AnnouncementDto> = service.list()

    @PostMapping
    @RequiresPermission("notifications:announcement:send")
    fun send(@RequestBody a: AnnouncementDto): ResponseEntity<JobView> = ResponseEntity.accepted().body(service.send(a))
}
