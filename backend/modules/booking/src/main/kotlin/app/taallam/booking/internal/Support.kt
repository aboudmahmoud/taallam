package app.taallam.booking.internal

import app.taallam.finance.ExternalPayer
import app.taallam.finance.ExternalPayers
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import tools.jackson.databind.json.JsonMapper
import java.security.MessageDigest
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.YearMonth
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Base64
import java.util.Locale
import java.util.UUID
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

fun tenant(): UUID = TaallamContext.require().requireTenant()

fun ts(i: Instant): java.sql.Timestamp = java.sql.Timestamp.from(i)

/** Tenant-local time for tutoring: session times shown to people, months for packages and settlements. */
@Component
class TutoringCalendar(private val tenancy: TenancyApi, private val clock: Clock) {
    fun now(): Instant = clock.instant()

    fun zone(): ZoneId = runCatching { ZoneId.of(tenancy.tenantInfo(tenant())?.settings?.timeZone ?: "Africa/Cairo") }.getOrDefault(ZoneId.of("Africa/Cairo"))

    fun today(): LocalDate = LocalDate.now(clock.withZone(zone()))

    fun month(at: Instant): YearMonth = YearMonth.from(at.atZone(zone()))

    fun monthRange(m: YearMonth): Pair<Instant, Instant> = m.atDay(1).atStartOfDay(zone()).toInstant() to m.plusMonths(1).atDay(1).atStartOfDay(zone()).toInstant()

    fun label(at: Instant, locale: String): String =
        DateTimeFormatter.ofPattern("EEEE d MMMM yyyy HH:mm", Locale.forLanguageTag(if (locale.startsWith("en")) "en" else "ar-EG")).format(at.atZone(zone()))

    fun currency(): String = tenancy.tenantInfo(tenant())?.settings?.currency ?: "EGP"
}

/** Who the caller is for tutoring: staff of some branches, a teacher, or a learner (or a guardian of learners). */
sealed interface Caller {
    /** Branch staff; [branches] null means every branch. */
    data class Staff(val branches: Set<UUID>?) : Caller

    data class Teacher(val staffId: UUID) : Caller

    data class Learners(val ids: Set<UUID>) : Caller
}

@Component
class TutoringAccess(private val people: PeopleApi, private val jdbc: JdbcTemplate) {
    fun caller(): Caller = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> Caller.Staff(null)
        is AccessScope.Branches -> Caller.Staff(s.branchIds)
        is AccessScope.Department -> Caller.Staff(s.branchIds)
        is AccessScope.Assignments -> Caller.Teacher(s.teacherId)
        is AccessScope.Children -> Caller.Learners(s.studentIds)
        is AccessScope.Self -> Caller.Learners(setOfNotNull(s.personId))
        AccessScope.None -> Caller.Learners(emptySet())
    }

    fun isStaff() = caller() is Caller.Staff

    /** 404 unless the caller is staff of [branchId] (or tenant-wide). */
    fun requireStaffOf(branchId: UUID) {
        val c = caller()
        if (c !is Caller.Staff || (c.branches != null && branchId !in c.branches)) throw NotFoundException("Branch", branchId)
    }

    /** Whether the caller may see the bookings and roster of an offering. */
    fun seesOffering(branchId: UUID, teacherId: UUID): Boolean = when (val c = caller()) {
        is Caller.Staff -> c.branches == null || branchId in c.branches
        is Caller.Teacher -> c.staffId == teacherId
        is Caller.Learners -> false
    }

    /** The external learner with this id, if any. */
    fun external(id: UUID): ExternalLearnerRow? = jdbc.query(
        "select id, user_id, full_name, phone_e164, birth_date, home_branch_id, guardian_phone, guardian_user_id, guardian_consent_id, guardian_challenge_id from booking.external_learner where id = ? and deleted_at is null",
        { rs, _ ->
            ExternalLearnerRow(
                rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getString(3), rs.getString(4), rs.getDate(5).toLocalDate(),
                rs.getObject(6, UUID::class.java), rs.getString(7), rs.getObject(8, UUID::class.java), rs.getObject(9, UUID::class.java), rs.getObject(10, UUID::class.java),
            )
        },
        id,
    ).firstOrNull()

    /**
     * Resolves who a booking is for. Learners book for themselves (or a guardian for one of their children); staff of the
     * offering's branch book for any learner. Returns the learner id and type; 404 for a learner the caller cannot act for.
     */
    fun learnerFor(requested: UUID?, offeringBranch: UUID): Pair<UUID, String> {
        val c = caller()
        val id = when (c) {
            is Caller.Learners -> when {
                requested != null && requested in c.ids -> requested
                requested == null && c.ids.size == 1 -> c.ids.single()
                requested == null -> throw DomainException("learner-required", "Choose which child the booking is for")
                else -> throw NotFoundException("Learner", requested)
            }
            is Caller.Staff -> {
                requireStaffOf(offeringBranch)
                requested ?: throw DomainException("learner-required", "Choose the learner")
            }
            is Caller.Teacher -> throw DomainException("learner-required", "Teachers do not book seats")
        }
        if (external(id) != null) return id to "EXTERNAL"
        if (people.studentBranches(listOf(id)).containsKey(id)) return id to "STUDENT"
        throw NotFoundException("Learner", id)
    }

    /** The learners the caller acts for (null = any, for staff and teachers, filtered by offering instead). */
    fun ownLearners(): Set<UUID>? = (caller() as? Caller.Learners)?.ids
}

data class ExternalLearnerRow(
    val id: UUID, val userId: UUID, val fullName: String, val phone: String, val birthDate: LocalDate, val homeBranchId: UUID,
    val guardianPhone: String?, val guardianUserId: UUID?, val guardianConsentId: UUID?, val guardianChallengeId: UUID?,
) {
    fun isMinor(today: LocalDate) = birthDate.plusYears(18).isAfter(today)
}

/** Finance bills external learners as payers of their current branch (FinanceApi port, R26.3). */
@Component
class ExternalLearnerPayers(private val jdbc: JdbcTemplate) : ExternalPayers {
    override fun find(ids: Collection<UUID>): Map<UUID, ExternalPayer> {
        if (ids.isEmpty()) return emptyMap()
        val marks = ids.joinToString(",") { "?" }
        return jdbc.query(
            "select id, home_branch_id, full_name, user_id from booking.external_learner where deleted_at is null and id in ($marks)",
            { rs, _ -> ExternalPayer(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getString(3), rs.getObject(4, UUID::class.java)) },
            *ids.toTypedArray(),
        ).associateBy { it.id }
    }
}

/** Signed check-in payload shown as a QR code: `TQ1.<claims>.<hmac>`; it names the tenant and the booking only. */
@Component
class CheckInSigner(enc: FieldEncryptor, private val json: JsonMapper) {
    private val key = enc.derivedKey("tutoring-check-in")
    private val b64 = Base64.getUrlEncoder().withoutPadding()

    data class Claims(val t: UUID, val b: UUID)

    fun sign(c: Claims): String {
        val body = b64.encodeToString(json.writeValueAsBytes(c))
        return "TQ1.$body.${b64.encodeToString(mac(body))}"
    }

    fun verify(payload: String): Claims {
        val parts = payload.trim().split('.')
        if (parts.size != 3 || parts[0] != "TQ1") throw DomainException("invalid-qr", "Not a Ta'allam booking code")
        val sig = runCatching { Base64.getUrlDecoder().decode(parts[2]) }.getOrNull()
        if (sig == null || !MessageDigest.isEqual(sig, mac(parts[1]))) throw DomainException("invalid-qr", "The booking code is not valid")
        return runCatching { json.readValue(Base64.getUrlDecoder().decode(parts[1]), Claims::class.java) }.getOrElse { throw DomainException("invalid-qr", "The booking code is not valid") }
    }

    private fun mac(data: String) = Mac.getInstance("HmacSHA256").apply { init(SecretKeySpec(key, "HmacSHA256")) }.doFinal(data.toByteArray())
}

data class MoneyDto(val amountMinor: Long, val currency: String)

data class CancellationPolicyDto(val fullRefundHoursBefore: Int? = null, val partialRefundHoursBefore: Int? = null, val partialRefundPct: Double? = null)

data class SessionDto(
    val id: UUID? = null, val offeringId: UUID? = null, val startsAt: Instant, val endsAt: Instant, val roomId: UUID? = null, val onlineUrl: String? = null,
    val seatsLeft: Int? = null, val waitlistCount: Int? = null, val status: String? = null,
)

data class OfferingDto(
    val id: UUID? = null, val branchId: UUID, val subjectId: UUID, val gradeNodeId: UUID? = null, val teacherId: UUID, val teacherName: String? = null,
    val title: LocalizedText, val description: LocalizedText? = null, val pricing: String, val price: MoneyDto, val capacity: Int,
    val teacherSharePct: Double? = null, val openToExternal: Boolean? = null, val cancellationPolicy: CancellationPolicyDto? = null,
    val upcomingSessions: List<SessionDto>? = null, val status: String? = null,
)

data class BookingDto(
    val id: UUID, val sessionId: UUID, val offeringId: UUID, val learnerId: UUID, val learnerType: String, val learnerName: String?,
    val status: String, val payAt: String, val holdExpiresAt: Instant?, val waitlistPosition: Int?, val invoiceId: UUID?, val price: MoneyDto,
    val paid: Boolean, val checkInQr: String?, val refund: MoneyDto?, val cancelReason: String?, val offeringTitle: LocalizedText,
    val sessionStartsAt: Instant, val sessionEndsAt: Instant, val onlineUrl: String?, val packageSessions: Int,
)

data class SettlementLineDto(val sessionId: UUID, val startsAt: Instant?, val attendees: Int, val revenue: MoneyDto, val share: MoneyDto)

data class SettlementDto(
    val id: UUID, val teacherId: UUID, val teacherName: String?, val period: String, val gross: MoneyDto, val share: MoneyDto, val status: String,
    val lines: List<SettlementLineDto>,
)

data class LearnerProfileDto(
    val id: UUID, val fullName: String, val phone: String, val birthDate: LocalDate, val minor: Boolean,
    /** NOT_NEEDED (adult), PENDING (code sent to the guardian), GIVEN. */
    val guardianConsent: String, val guardianPhone: String?,
)
