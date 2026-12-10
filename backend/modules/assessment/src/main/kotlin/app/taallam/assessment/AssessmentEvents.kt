package app.taallam.assessment

import app.taallam.kernel.DomainEvent
import app.taallam.kernel.Ids
import java.math.BigDecimal
import java.time.Instant
import java.util.UUID

/**
 * One question of a graded attempt. [chosen] holds the options picked, numbered as authored (not as printed in the
 * student's variant), for choice questions; it is empty otherwise or when unanswered.
 */
data class GradedItem(
    val examQuestionId: UUID,
    val questionId: UUID,
    val unitId: UUID?,
    val lessonId: UUID?,
    val objectiveId: UUID?,
    val earned: BigDecimal,
    val possible: BigDecimal,
    val answered: Boolean,
    val chosen: List<Int> = emptyList(),
)

/**
 * An online attempt has its final score (all objective questions auto-graded and every essay marked). The grading
 * module turns it into a mark of the sitting's assessment while that assessment's batch is still open; it is sent
 * again when a teacher re-marks an essay.
 */
data class AttemptGraded(
    override val tenantId: UUID,
    val attemptId: UUID,
    val sittingId: UUID,
    val assessmentId: UUID?,
    val studentId: UUID,
    val score: BigDecimal,
    val maxScore: BigDecimal,
    val examId: UUID? = null,
    val subjectId: UUID? = null,
    /** Per question, for mastery and item analysis (ADR-0020). */
    val items: List<GradedItem> = emptyList(),
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Attempt"
    override val aggregateId = attemptId
    override val eventType = EVENT_TYPE

    companion object {
        const val EVENT_TYPE = "assessment.attempt-graded"
    }
}
