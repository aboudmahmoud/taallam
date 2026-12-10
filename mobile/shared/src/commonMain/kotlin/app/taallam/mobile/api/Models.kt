package app.taallam.mobile.api

import kotlinx.serialization.EncodeDefault
import kotlinx.serialization.ExperimentalSerializationApi
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject

// Shapes follow api/openapi/taallam.yaml (Branding, OtpChallenge, TokenRequest, TokenResponse, Me, UserSession, Problem).

@Serializable
data class LocalizedText(val ar: String, val en: String? = null) {
    fun resolve(language: String): String = if (language == "en" && !en.isNullOrEmpty()) en else ar
}

@Serializable
data class Branding(
    val tenantCode: String,
    val name: LocalizedText,
    val primaryColor: String? = null,
    val defaultLocale: String? = null,
    val loginMethods: List<String> = emptyList(),
)

@Serializable
data class OtpRequest(val tenantCode: String, val destination: String, val channel: String = "SMS", val purpose: String = "LOGIN", val locale: String)

@Serializable
data class OtpChallenge(val challengeId: String, val expiresAt: String? = null, val resendAfterSeconds: Int = 60, /** Given back only outside production (ADR-0024). */ val code: String? = null)

@Serializable
data class TokenRequest(
    val grantType: String,
    val tenantCode: String,
    val login: String? = null,
    val password: String? = null,
    val totpCode: String? = null,
    val challengeId: String? = null,
    val code: String? = null,
    val refreshToken: String? = null,
    val deviceName: String? = null,
    val userId: String? = null,
    val audience: String? = null,
)

/** How the server guards the sign-in, and the demonstration accounts a stage server opens without credentials (ADR-0024). */
@Serializable
data class SignInMode(val mode: String, val accounts: List<QuickAccount> = emptyList())

@Serializable
data class QuickAccount(
    val tenantCode: String, val tenantName: LocalizedText, val userId: String, val displayName: String, val roleKey: String, val roleName: LocalizedText,
)

// Sign-in by phone without naming the institution (ADR-0025).

@Serializable
data class PhoneCodeRequest(val phone: String, val locale: String)

@Serializable
data class PhoneAccountsRequest(val challengeId: String, val code: String, val audience: String? = null)

@Serializable
data class PhoneAccounts(val accounts: List<QuickAccount> = emptyList())

/** A lesson, exam, event or holiday of one student's calendar; startsAt and endsAt are instants. */
@Serializable
data class Occurrence(val kind: String, val title: LocalizedText, val startsAt: String, val endsAt: String, val allDay: Boolean = false, val onlineUrl: String? = null)

@Serializable
data class AttendanceSummary(val studentId: String, val present: Int = 0, val absent: Int = 0, val late: Int = 0, val excused: Int = 0, val attendanceRate: Double? = null)

@Serializable
data class TokenResponse(val accessToken: String, val refreshToken: String, val expiresIn: Int, val tokenType: String = "Bearer")

@Serializable
data class UserInfo(val id: String, val displayName: String, val locale: String = "ar")

@Serializable
data class MeTenant(val tenantCode: String, val name: LocalizedText, val primaryColor: String? = null, val institutionType: String, val timeZone: String = "Africa/Cairo")

@Serializable
data class RoleContext(val assignmentId: String, val roleKey: String, val roleName: LocalizedText, val scopeType: String, val scopeId: String? = null)

@Serializable
data class Me(
    val user: UserInfo,
    val tenant: MeTenant,
    val activeContext: RoleContext? = null,
    val contexts: List<RoleContext> = emptyList(),
    val permissions: List<String> = emptyList(),
    val features: Map<String, Boolean> = emptyMap(),
)

@Serializable
data class UserSession(val id: String, val deviceName: String? = null, val lastSeenAt: String, val current: Boolean = false)

@Serializable
data class Problem(val status: Int = 0, val code: String? = null, val detail: String? = null)

/** Non-success answer; [code] is the stable problem code used to pick a localized message. */
class ApiException(val status: Int, val code: String) : Exception(code)

// Step 2 — people and teaching (StudentSummary, StudentPage, Student, GuardianLink, TeachingAssignment).

@Serializable
data class StudentSummary(
    val id: String,
    val studentCode: String? = null,
    val fullName: LocalizedText,
    val className: LocalizedText? = null,
    val status: String? = null,
    val hasMedicalAlert: Boolean = false,
)

@Serializable
data class StudentPage(val items: List<StudentSummary> = emptyList(), val nextCursor: String? = null)

@Serializable
data class Guardian(val id: String? = null, val fullName: LocalizedText, val phone: String)

@Serializable
data class GuardianLink(val relation: String, val isPrimary: Boolean = false, val guardian: Guardian? = null)

@Serializable
data class Enrollment(val classSectionId: String? = null, val status: String? = null, val enrolledOn: String? = null)

@Serializable
data class StudentDetail(
    val id: String,
    val studentCode: String? = null,
    val fullName: LocalizedText,
    val birthDate: String? = null,
    val gender: String? = null,
    val status: String? = null,
    val nationalIdMasked: String? = null,
    val currentEnrollment: Enrollment? = null,
    val guardians: List<GuardianLink> = emptyList(),
    val siblings: List<StudentSummary> = emptyList(),
)

@Serializable
data class TeachingAssignment(
    val id: String,
    val subjectId: String? = null,
    val classSectionId: String? = null,
    val subjectName: LocalizedText? = null,
    val className: LocalizedText? = null,
    val teacherName: LocalizedText? = null,
    val validFrom: String? = null,
    val validTo: String? = null,
)

// Step 3 — offline sync (ADR-0006), attendance, timetable and notifications.

@Serializable
data class SyncPage<T>(val items: List<T> = emptyList(), val tombstones: List<String> = emptyList(), val nextCursor: String, val hasMore: Boolean = false)

/** A lesson of the caller's timetable (sync collection `timetable`); [dayOfWeek] is ISO (1 = Monday … 7 = Sunday). */
@Serializable
data class SyncLesson(
    val id: String,
    val dayOfWeek: Int,
    val periodNo: Int,
    val startsAt: String,
    val endsAt: String,
    val subjectId: String,
    val subjectName: LocalizedText? = null,
    val teacherId: String,
    val teacherName: LocalizedText? = null,
    val classSectionId: String? = null,
    val groupName: LocalizedText? = null,
    val roomName: LocalizedText? = null,
)

@Serializable
data class RosterStudent(val id: String, val studentCode: String? = null, val fullName: LocalizedText, val hasMedicalAlert: Boolean = false)

@Serializable
data class RosterLesson(val periodNo: Int, val startsAt: String, val endsAt: String, val subjectId: String)

/** A class the teacher takes attendance for, as of the server's [onDate] (sync collection `rosters`). */
@Serializable
data class Roster(
    val classSectionId: String,
    val className: LocalizedText,
    val onDate: String,
    val students: List<RosterStudent> = emptyList(),
    val lessons: List<RosterLesson> = emptyList(),
)

@Serializable
enum class AttendanceStatus { PRESENT, ABSENT, LATE, EXCUSED, EARLY_LEAVE }

@Serializable
data class AttendanceRecordInput(val studentId: String, val status: AttendanceStatus, val takenAt: String)

@Serializable
data class AttendanceSessionInput(val classSectionId: String, val onDate: String, val mode: String = "DAILY", val records: List<AttendanceRecordInput>)

/** One offline write, replayed with POST /sync/ops; [opId] makes a replay answer DUPLICATE instead of applying twice. */
@Serializable
data class SyncOp(val opId: String, val type: String, val createdAt: String, val payload: JsonElement)

@Serializable
data class SyncOpProblem(val status: Int = 0, val code: String, val detail: String? = null)

@Serializable
data class SyncOpResult(val opId: String, val status: String, val problem: SyncOpProblem? = null, val serverVersion: JsonElement? = null)

@Serializable
data class NotificationItem(
    val id: String,
    val eventKey: String,
    val category: String,
    val title: String,
    val body: String,
    val deepLink: String? = null,
    val createdAt: String,
    val readAt: String? = null,
)

@Serializable
data class NotificationPage(val items: List<NotificationItem> = emptyList(), val nextCursor: String? = null, val unreadCount: Int = 0)

@Serializable
data class MarkRead(val ids: List<String>? = null, val all: Boolean? = null)

/** Money as the API sends it (ADR-0010): integer minor units and an ISO currency; never a floating-point value. */
@Serializable
@OptIn(ExperimentalSerializationApi::class)
data class Money(val amountMinor: Long, @EncodeDefault val currency: String = "EGP") {
    /** "1,234.50" — grouped major units with exactly two decimals, built from integers only. */
    fun plain(): String {
        val abs = kotlin.math.abs(amountMinor)
        val major = (abs / 100).toString().reversed().chunked(3).joinToString(",").reversed()
        val minor = (abs % 100).toString().padStart(2, '0')
        return (if (amountMinor < 0) "-" else "") + "$major.$minor"
    }
}

@Serializable
data class Invoice(
    val id: String,
    val number: String? = null,
    val studentId: String,
    val dueOn: String,
    val total: Money,
    val paid: Money,
    val balance: Money,
    val status: String,
)

@Serializable
data class InvoicePage(val items: List<Invoice> = emptyList(), val nextCursor: String? = null)

@Serializable
data class DueAmount(val dueOn: String, val amount: Money)

@Serializable
data class StudentLedger(val studentId: String, val balance: Money, val overdue: Money, val nextDue: DueAmount? = null)

@Serializable
data class PaymentGatewayInfo(val key: String, val methods: List<String> = emptyList())

@Serializable
data class OnlinePaymentRequest(val invoiceIds: List<String>, val gateway: String, val method: String, val returnUrl: String)

@Serializable
data class OnlinePaymentSession(val paymentId: String, val redirectUrl: String? = null, val referenceCode: String? = null, val expiresAt: String? = null)

// Step 5 — teaching plans (M5), learning content (M6) and homework (M7).

@Serializable
data class SyllabusLesson(val id: String, val code: String, val title: LocalizedText, val ordinal: Int = 0, val plannedPeriods: Int = 1)

@Serializable
data class SyllabusUnit(val id: String, val code: String, val title: LocalizedText, val ordinal: Int = 0, val lessons: List<SyllabusLesson> = emptyList())

@Serializable
data class Syllabus(val id: String, val subjectId: String, val gradeNodeId: String, val academicYearId: String, val units: List<SyllabusUnit> = emptyList(), val version: Long = 0)

@Serializable
data class PlanItem(val lessonId: String, val weekStart: String, val ordinal: Int = 1)

@Serializable
data class TeachingPlan(
    val id: String,
    val syllabusId: String,
    val classSectionId: String,
    val subjectId: String? = null,
    val termId: String,
    val status: String = "DRAFT",
    val items: List<PlanItem> = emptyList(),
)

@Serializable
data class LessonDelivery(val id: String? = null, val lessonId: String, val taughtOn: String, val periodNo: Int? = null, val notes: String? = null)

/** Payload of the offline `curriculum.mark-taught` op. */
@Serializable
data class MarkTaughtOp(val planId: String, val lessonId: String, val taughtOn: String, val periodNo: Int? = null)

@Serializable
data class CoverageRow(
    val planId: String? = null,
    val classSectionId: String,
    val subjectId: String,
    val plannedToDate: Int,
    val taughtToDate: Int,
    val totalLessons: Int,
    val weeksDelta: Double,
    val status: String,
)

@Serializable
data class Attachment(val fileId: String, val fileName: String, val mime: String, val size: Long? = null, val url: String? = null)

@Serializable
data class ContentItem(
    val id: String,
    val title: LocalizedText,
    val kind: String,
    val subjectId: String,
    val body: JsonObject? = null,
    val videoUrl: String? = null,
    val publishedVersion: Int? = null,
    val shownVersion: Int? = null,
    val attachments: List<Attachment>? = null,
    val canEdit: Boolean = false,
)

@Serializable
data class ContentPage(val items: List<ContentItem> = emptyList(), val nextCursor: String? = null)

@Serializable
data class OfflineAsset(val fileId: String, val fileName: String, val mime: String, val url: String, val sha256: String? = null, val size: Long? = null)

@Serializable
data class OfflinePackage(
    val contentId: String,
    val version: Int,
    val title: LocalizedText,
    val kind: String,
    val body: JsonObject? = null,
    val videoUrl: String? = null,
    val assets: List<OfflineAsset> = emptyList(),
    val expiresAt: String? = null,
)

@Serializable
data class Homework(
    val id: String,
    val title: LocalizedText,
    val subjectId: String? = null,
    val body: JsonObject? = null,
    val dueAt: String,
    val maxMarks: Double = 0.0,
    val latePolicy: String = "ACCEPT",
    val latePenaltyPctPerDay: Double = 0.0,
    val allowResubmit: Boolean = false,
    val status: String = "OPEN",
    val mySubmissionStatus: String? = null,
    val attachments: List<Attachment>? = null,
)

@Serializable
data class HomeworkPage(val items: List<Homework> = emptyList(), val nextCursor: String? = null)

@Serializable
data class SubmissionWrite(val text: String? = null, val fileIds: List<String> = emptyList())

@Serializable
data class Submission(
    val id: String,
    val homeworkId: String? = null,
    val studentId: String? = null,
    val text: String? = null,
    val submittedAt: String,
    val late: Boolean = false,
    val attempt: Int = 1,
    val marks: Double? = null,
    val penaltyApplied: Double? = null,
    val status: String,
    val feedback: JsonObject? = null,
    val attachments: List<Attachment> = emptyList(),
)

@Serializable
data class FileTicketRequest(val fileName: String, val mime: String, val size: Long, val purpose: String)

@Serializable
data class FileTicket(val fileId: String, val uploadUrl: String)
