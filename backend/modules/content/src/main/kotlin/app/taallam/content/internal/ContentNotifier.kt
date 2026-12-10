package app.taallam.content.internal

import app.taallam.identity.IdentityApi
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.springframework.context.event.EventListener
import org.springframework.stereotype.Component
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.UUID

/**
 * M25 triggers of the content module: new homework (R7.1) and a graded submission (R7.3) reach the student and their
 * guardians; newly published content reaches the students of the classes (R6.2). Each event is handled once.
 */
@Component
class ContentNotifier(
    private val people: PeopleApi,
    private val identity: IdentityApi,
    private val notifications: NotificationApi,
    private val tenancy: TenancyApi,
    private val consumed: ConsumedEvents,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
    private val clock: java.time.Clock,
) {
    private val format = DateTimeFormatter.ofPattern("dd/MM/yyyy HH:mm")

    @EventListener(condition = "#message.eventType == 'homework.assigned'")
    fun onAssigned(message: OutboxMessage) {
        val p = json.readTree(message.payload)
        val students = p.get("studentIds").values().map { UUID.fromString(it.asString()) }
        val homework = p.get("homeworkId").asString()
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("content.homework-notifier", message.eventId)) return@asSystem
            val users = audience(students)
            if (users.isEmpty()) return@asSystem
            notifications.notify(
                NotificationRequest(
                    users, "content.homework-assigned", NotificationCategory.HOMEWORK,
                    mapOf("homework.title" to p.get("title").get("ar").asString(), "dueAt" to local(message.tenantId, Instant.parse(p.get("dueAt").asString()))),
                    dedupKey = "homework-assigned:$homework", deepLink = "/homework/$homework", payload = mapOf("homeworkId" to homework),
                ),
            )
        }
    }

    @EventListener(condition = "#message.eventType == 'homework.graded'")
    fun onGraded(message: OutboxMessage) {
        val p = json.readTree(message.payload)
        val student = UUID.fromString(p.get("studentId").asString())
        val homework = p.get("homeworkId").asString()
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("content.homework-graded-notifier", message.eventId)) return@asSystem
            val users = audience(listOf(student))
            if (users.isEmpty()) return@asSystem
            val name = people.studentSummaries(listOf(student)).firstOrNull()?.fullName?.ar.orEmpty()
            notifications.notify(
                NotificationRequest(
                    users, "content.homework-graded", NotificationCategory.HOMEWORK,
                    mapOf("student.name" to name, "marks" to number(p.get("marks").asString()), "maxMarks" to number(p.get("maxMarks").asString())),
                    dedupKey = "homework-graded:${p.get("submissionId").asString()}:${p.get("gradedAt").asString()}", deepLink = "/homework/$homework",
                    payload = mapOf("homeworkId" to homework, "studentId" to student.toString()),
                ),
            )
        }
    }

    @EventListener(condition = "#message.eventType == 'content.published'")
    fun onPublished(message: OutboxMessage) {
        val p = json.readTree(message.payload)
        val classes = p.get("classIds").values().map { UUID.fromString(it.asString()) }
        val content = p.get("contentId").asString()
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("content.published-notifier", message.eventId)) return@asSystem
            val day = LocalDate.now(clock.withZone(zone(message.tenantId)))
            val students = people.rosters(classes, day).values.flatten().distinct()
            val users = identity.usersOfPersons(students).values.flatten().toSet()
            if (users.isEmpty()) return@asSystem
            notifications.notify(
                NotificationRequest(
                    users, "content.published", NotificationCategory.HOMEWORK,
                    mapOf("content.title" to p.get("title").get("ar").asString(), "visibleFrom" to local(message.tenantId, Instant.parse(p.get("visibleFrom").asString()))),
                    dedupKey = "content-published:$content:${p.get("versionNumber").asInt()}", deepLink = "/library/$content", payload = mapOf("contentId" to content),
                ),
            )
        }
    }

    /** The students' own accounts and their guardians' accounts. */
    private fun audience(students: List<UUID>): Set<UUID> =
        (identity.usersOfPersons(students).values.flatten() + people.guardianUsers(students).values.flatten()).toSet()

    private fun zone(tenant: UUID): ZoneId = runCatching { ZoneId.of(tenancy.tenantInfo(tenant)?.settings?.timeZone ?: "Africa/Cairo") }.getOrDefault(ZoneId.of("Africa/Cairo"))
    private fun local(tenant: UUID, at: Instant): String = format.format(at.atZone(zone(tenant)))
    private fun number(v: String): String = BigDecimal(v).stripTrailingZeros().toPlainString()
}
