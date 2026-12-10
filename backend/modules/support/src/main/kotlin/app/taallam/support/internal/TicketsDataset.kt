package app.taallam.support.internal

import app.taallam.kernel.LocalizedText
import app.taallam.platform.reporting.Dataset
import app.taallam.platform.reporting.DatasetField.Companion.codes
import app.taallam.platform.reporting.DatasetQuery
import app.taallam.platform.reporting.FieldType
import app.taallam.platform.reporting.field
import org.springframework.stereotype.Component

/** Complaints, suggestions and requests with how long they took. The text of a ticket stays in the ticket. */
@Component
class TicketsDataset(private val tickets: TicketService, private val access: SupportAccess) : Dataset {
    override val key = "tickets"
    override val label = LocalizedText("الطلبات والشكاوى", "Tickets")
    override val permission = "support:ticket:view"
    override val dateField = "createdOn"
    override val fields = listOf(
        field("number", "رقم الطلب", "Number"), field("subject", "الموضوع", "Subject"), field("category", "التصنيف", "Category"),
        field("kind", "النوع", "Kind", FieldType.ENUM, codes(Triple("COMPLAINT", "شكوى", "Complaint"), Triple("SUGGESTION", "اقتراح", "Suggestion"), Triple("REQUEST", "طلب", "Request"))),
        field("status", "الحالة", "Status", FieldType.ENUM, codes(
            Triple("OPEN", "جديد", "Open"), Triple("IN_PROGRESS", "قيد التنفيذ", "In progress"), Triple("WAITING", "بانتظار الرد", "Waiting"),
            Triple("RESOLVED", "تم الحل", "Resolved"), Triple("CLOSED", "مغلق", "Closed"))),
        field("priority", "الأولوية", "Priority", FieldType.ENUM, codes(
            Triple("LOW", "منخفضة", "Low"), Triple("NORMAL", "عادية", "Normal"), Triple("HIGH", "عالية", "High"), Triple("URGENT", "عاجلة", "Urgent"))),
        field("createdOn", "تاريخ التقديم", "Raised on", FieldType.DATE), field("resolvedOn", "تاريخ الحل", "Resolved on", FieldType.DATE),
        field("hoursToResolve", "ساعات حتى الحل", "Hours to resolve", FieldType.NUMBER), field("overdue", "متأخر", "Overdue", FieldType.NUMBER),
        field("satisfaction", "الرضا (من 5)", "Satisfaction (of 5)", FieldType.NUMBER),
    )

    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val zone = access.zone()
        return tickets.between(query.from.atStartOfDay(zone).toInstant(), query.to.plusDays(1).atStartOfDay(zone).toInstant(), query.maxRows + 1).map { t ->
            mapOf(
                "number" to t.number, "subject" to t.subject, "category" to t.category, "kind" to t.kind, "status" to t.status, "priority" to t.priority,
                "createdOn" to t.createdAt.atZone(zone).toLocalDate(), "resolvedOn" to t.resolvedAt?.atZone(zone)?.toLocalDate(),
                "hoursToResolve" to t.resolvedAt?.let { java.time.Duration.between(t.createdAt, it).toMinutes() / 60.0 }?.let { Math.round(it * 10) / 10.0 },
                "overdue" to if (t.overdue) 1 else 0, "satisfaction" to t.satisfaction,
            )
        }
    }
}
