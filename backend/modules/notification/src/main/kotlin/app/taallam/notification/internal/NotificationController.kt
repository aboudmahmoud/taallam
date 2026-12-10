package app.taallam.notification.internal

import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpStatus
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.util.UUID

data class MarkReadBody(val ids: List<UUID>? = null, val all: Boolean = false)

@RestController
@RequestMapping("/api/v1")
class NotificationController(private val service: NotificationService, private val templates: TemplateStore) {
    @GetMapping("/notifications")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun list(
        @RequestParam(required = false) cursor: String?,
        @RequestParam(defaultValue = "50") limit: Int,
        @RequestParam(defaultValue = "false") unreadOnly: Boolean,
    ) = service.list(cursor, limit, unreadOnly)

    @PostMapping("/notifications/read")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun read(@RequestBody b: MarkReadBody) = service.markRead(b.ids, b.all)

    @GetMapping("/notifications/preferences")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun preferences() = service.preferences()

    @PutMapping("/notifications/preferences")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun savePreferences(@RequestBody b: PreferencesDto) = service.savePreferences(b)

    @PostMapping("/devices")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun registerDevice(@RequestBody b: DeviceDto) = service.registerDevice(b)

    @GetMapping("/notification-templates")
    @RequiresPermission("notifications:template:view")
    fun templates() = templates.list()

    @PutMapping("/notification-templates")
    @RequiresPermission("notifications:template:update")
    fun upsert(@RequestBody b: TemplateDto) = templates.upsert(b)
}
