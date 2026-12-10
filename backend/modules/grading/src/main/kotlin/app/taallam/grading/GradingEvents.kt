package app.taallam.grading

import app.taallam.kernel.DomainEvent
import app.taallam.kernel.Ids
import java.math.BigDecimal
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/** One published mark: a value, or a special mark (ABS, EXC, CHEAT) with no value, or neither when not marked. */
data class PublishedMark(val studentId: UUID, val value: BigDecimal?, val special: String?)

/**
 * An assessment's marks were published (R15.2); learners see them from [releaseOn]. It carries the marks themselves so
 * analytics can build its read models from events alone (ADR-0020).
 */
data class GradesPublished(
    override val tenantId: UUID,
    val assessmentId: UUID,
    val subjectId: UUID,
    val groupId: UUID,
    val gradingPeriodId: UUID,
    val releaseOn: LocalDate,
    val teachingAssignmentId: UUID? = null,
    val branchId: UUID? = null,
    val academicYearId: UUID? = null,
    val classSectionId: UUID? = null,
    val electiveGroupId: UUID? = null,
    val category: String? = null,
    val heldOn: LocalDate? = null,
    val maxMarks: BigDecimal? = null,
    val examId: UUID? = null,
    val submittedAt: Instant? = null,
    val publishedAt: Instant? = null,
    val marks: List<PublishedMark> = emptyList(),
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Assessment"
    override val aggregateId = assessmentId
    override val eventType = EVENT_TYPE

    companion object {
        const val EVENT_TYPE = "grading.grades-published"
    }
}

/** A published mark changed through an amendment (R18.3): totals, ranks and report cards are recomputed. */
data class GradeAmended(
    override val tenantId: UUID,
    val markId: UUID,
    val assessmentId: UUID,
    val studentId: UUID,
    val oldValue: BigDecimal?,
    val newValue: BigDecimal?,
    val appealId: UUID?,
    val newSpecial: String? = null,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Mark"
    override val aggregateId = markId
    override val eventType = EVENT_TYPE

    companion object {
        const val EVENT_TYPE = "grading.grade-amended"
    }
}
