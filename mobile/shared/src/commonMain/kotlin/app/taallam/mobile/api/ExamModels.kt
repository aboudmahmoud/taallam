package app.taallam.mobile.api

import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/** An online exam sitting as a student sees it (M14). */
@Serializable
data class ExamSitting(
    val id: String,
    val title: LocalizedText? = null,
    val windowStart: String,
    val windowEnd: String,
    val durationMinutes: Int? = null,
    val myAttemptStatus: String? = null,
    val myAttemptId: String? = null,
    val showResultsAt: String? = null,
)

@Serializable
data class PaperOption(val key: String, val body: JsonObject? = null)

@Serializable
data class PaperQuestion(
    val examQuestionId: String,
    val number: Int,
    val type: String,
    val marks: Double = 0.0,
    val stem: JsonObject? = null,
    val options: List<PaperOption> = emptyList(),
    val matchingRight: List<String> = emptyList(),
    val blanks: Int? = null,
    val savedResponse: JsonObject? = null,
    val savedSeq: Long? = null,
    val awarded: Double? = null,
    val feedback: String? = null,
)

@Serializable
data class PaperSection(val title: LocalizedText, val questions: List<PaperQuestion> = emptyList())

/** The student's copy of their variant: no answer key; the deadline and clock come from the server. */
@Serializable
data class AttemptPaper(
    val attemptId: String,
    val sittingId: String,
    val title: LocalizedText,
    val status: String,
    val variantLabel: String = "",
    val startedAt: String,
    val deadlineAt: String,
    val serverTime: String,
    val offlineGraceSeconds: Int = 120,
    val sections: List<PaperSection> = emptyList(),
    val score: Double? = null,
    val maxScore: Double = 0.0,
)

@Serializable
data class StartAttempt(val deviceId: String, val clientTime: String)

@Serializable
data class AnswerSave(val examQuestionId: String, val clientSeq: Long, val clientSavedAt: String, val response: JsonObject)

@Serializable
data class SaveResult(val acknowledged: Map<String, Long> = emptyMap(), val serverTime: String? = null, val deadlineAt: String? = null)

@Serializable
data class IntegrityEvent(val kind: String, val at: String)

@Serializable
data class AttemptStatusRow(val attemptId: String? = null, val status: String, val answered: Int = 0, val total: Int = 0, val score: Double? = null)

/** A published result (M16): one exam, or a grading period, for one subject. */
@Serializable
data class ComputedResult(
    val studentId: String,
    val subjectId: String,
    val periodKind: String,
    val periodRef: String? = null,
    val status: String = "COMPLETE",
    val percent: Double? = null,
    val letter: String? = null,
    val passed: Boolean? = null,
    val classRank: Int? = null,
    val classSize: Int = 0,
    val classAverage: Double? = null,
)

@Serializable
data class SubjectRef(val id: String, val code: String = "", val name: LocalizedText)

@Serializable
data class Appeal(
    val id: String,
    val assessmentId: String? = null,
    val studentId: String? = null,
    val assessmentTitle: LocalizedText,
    val maxMarks: Double = 0.0,
    val originalValue: Double? = null,
    val currentValue: Double? = null,
    val reason: String,
    val fee: Money? = null,
    val status: String,
    val decisionReason: String? = null,
    val createdAt: String? = null,
)

@Serializable
data class AppealPage(val items: List<Appeal> = emptyList(), val nextCursor: String? = null)

@Serializable
data class FileAppeal(val assessmentId: String, val studentId: String, val reason: String)

@Serializable
data class AppealTransition(val action: String)
