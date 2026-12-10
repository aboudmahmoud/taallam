package app.taallam.mobile.api

import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull

// Nursery (M31) and university (M32), shapes as in api/openapi/taallam.yaml.

@Serializable
data class ReportEntry(val id: String? = null, val kind: String, val at: String, val data: JsonObject = JsonObject(emptyMap()), val photoFileId: String? = null) {
    /** The meal, the sleep times or the note, in reading order. */
    val text: String
        get() = listOf("meal", "amount", "from", "to", "note").mapNotNull { (data[it] as? JsonPrimitive)?.contentOrNull?.takeIf(String::isNotBlank) }.joinToString(" · ")
}

@Serializable
data class DailyReport(
    val id: String? = null,
    val studentId: String,
    val day: String,
    val mood: String? = null,
    val status: String? = null,
    val entries: List<ReportEntry> = emptyList(),
    val notes: String? = null,
)

@Serializable
data class PickupAuthorization(
    val id: String? = null,
    val studentId: String,
    val fullName: String,
    val relation: String? = null,
    val phone: String,
    val photoFileId: String? = null,
    val validTo: String? = null,
    val source: String? = null,
)

@Serializable
data class PickupCodeRequest(val studentId: String)

@Serializable
data class PickupCode(val expiresAt: String, val code: String? = null)

@Serializable
data class Course(val id: String, val code: String, val title: LocalizedText, val creditHours: Double, val prerequisite: JsonObject? = null)

@Serializable
data class Meeting(val dayOfWeek: Int, val startsAt: String, val endsAt: String)

@Serializable
data class CourseSection(
    val id: String,
    val courseId: String,
    val termId: String,
    val code: String,
    val instructorName: LocalizedText? = null,
    val capacity: Int,
    val enrolled: Int = 0,
    val courseCode: String,
    val courseTitle: LocalizedText,
    val creditHours: Double,
    val meetings: List<Meeting> = emptyList(),
)

@Serializable
data class CourseRegistration(
    val id: String,
    val sectionId: String,
    val status: String,
    val waitlistPosition: Int? = null,
    val finalLetter: String? = null,
    val courseCode: String,
    val courseTitle: LocalizedText,
    val creditHours: Double,
) {
    val active: Boolean get() = status == "REGISTERED" || status == "WAITLISTED"
}

@Serializable
data class RegisterSection(val sectionId: String)

@Serializable
data class RegistrationWindow(val opensAt: String, val closesAt: String, val withdrawUntil: String)

@Serializable
data class AcademicStanding(
    val termGpa: Double? = null,
    val cumulativeGpa: Double? = null,
    val creditsEarned: Double = 0.0,
    val standing: String = "GOOD",
    val maxCredits: Double? = null,
)

@Serializable
data class AcademicYearRef(val id: String, val startsOn: String, val endsOn: String, val status: String)

@Serializable
data class TermRef(val id: String, val name: LocalizedText, val startsOn: String, val endsOn: String)

@Serializable
data class BranchRef(val id: String, val name: LocalizedText)
