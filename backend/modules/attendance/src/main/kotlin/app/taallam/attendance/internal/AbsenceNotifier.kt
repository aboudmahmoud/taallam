package app.taallam.attendance.internal

import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import org.springframework.context.event.EventListener
import org.springframework.stereotype.Component
import tools.jackson.databind.json.JsonMapper
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.util.UUID

/**
 * Tells the guardians when a student is absent (R9.4). Runs when the delayed `attendance.student-absent` event is
 * released, and checks once more that the student is still recorded absent that day.
 */
@Component
class AbsenceNotifier(
    private val attendance: AttendanceService,
    private val people: PeopleApi,
    private val notifications: NotificationApi,
    private val consumed: ConsumedEvents,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
) {
    private val dayFormat = DateTimeFormatter.ofPattern("dd/MM/yyyy")

    @EventListener(condition = "#message.eventType == 'attendance.student-absent'")
    fun on(message: OutboxMessage) {
        val payload = json.readTree(message.payload)
        val studentId = UUID.fromString(payload.get("studentId").asString())
        val day = LocalDate.parse(payload.get("onDate").asString())
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("attendance.absence-notifier", message.eventId)) return@asSystem
            if (!attendance.isAbsent(studentId, day)) return@asSystem
            val guardians = people.guardianUsers(listOf(studentId))[studentId].orEmpty()
            if (guardians.isEmpty()) return@asSystem
            val student = people.studentSummaries(listOf(studentId)).firstOrNull() ?: return@asSystem
            notifications.notify(
                NotificationRequest(
                    guardians, StudentAbsent.EVENT_TYPE, NotificationCategory.ATTENDANCE,
                    mapOf("student.name" to student.fullName.ar, "date" to dayFormat.format(day)),
                    dedupKey = "absence:$studentId:$day",
                    deepLink = "taallam://students/$studentId/attendance",
                    payload = mapOf("studentId" to studentId.toString(), "date" to day.toString()),
                ),
            )
        }
    }
}
