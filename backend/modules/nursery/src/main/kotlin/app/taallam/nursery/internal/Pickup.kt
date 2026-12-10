package app.taallam.nursery.internal

import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.identity.OtpSender
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.ForbiddenException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.platform.persistence.TenantTransactions
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.security.MessageDigest
import java.security.SecureRandom
import java.sql.Date
import java.sql.Timestamp
import java.time.Instant
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.util.HexFormat
import java.util.UUID
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

data class AuthorizationDto(
    val id: UUID? = null, val studentId: UUID, val fullName: String, val relation: String? = null, val phone: String, val photoFileId: UUID? = null, val validTo: LocalDate? = null,
    /** GUARDIAN (marked in the child's file) or ADDED (by a guardian or the office). */
    val source: String? = null,
)

data class PickupBody(val studentId: UUID, val authorizationId: UUID? = null, val method: String, val code: String? = null)

data class PickupDto(val id: UUID, val studentId: UUID, val personName: String, val method: String, val at: Instant)

/** [code] is shown only to the guardian who asked for it; everyone else learns only that it was sent. */
data class PickupCodeDto(val expiresAt: Instant, val code: String?)

data class MilestoneDto(val milestoneId: UUID, val description: LocalizedText, val ageFromMonths: Int, val ageToMonths: Int, val rating: String?, val ratedOn: LocalDate?, val due: Boolean)
data class SkillAreaDto(val skillArea: LocalizedText, val milestones: List<MilestoneDto>)
data class RateBody(val studentId: UUID, val milestoneId: UUID, val rating: String, val note: String? = null)

/** R31.2 pickup verification: the authorized list, plus a one-time code or the person's photo, checked by staff at the gate. */
@Service
class PickupService(
    private val jdbc: JdbcTemplate,
    private val access: NurseryAccess,
    private val people: PeopleApi,
    private val files: FilesApi,
    private val otp: OtpSender,
    private val notifications: NotificationApi,
    private val audit: AuditTrail,
    private val tx: TenantTransactions,
    enc: FieldEncryptor,
) {
    private val key = SecretKeySpec(enc.derivedKey("nursery-pickup"), "HmacSHA256")
    private val random = SecureRandom()

    private fun hash(student: UUID, authorization: UUID, code: String) =
        HexFormat.of().formatHex(Mac.getInstance("HmacSHA256").apply { init(key) }.doFinal("$student|$authorization|$code".toByteArray()))

    @Transactional(readOnly = true)
    fun list(studentId: UUID): List<AuthorizationDto> {
        access.requireChild(studentId)
        return authorized(studentId)
    }

    private fun authorized(studentId: UUID): List<AuthorizationDto> =
        people.pickupGuardians(studentId).map { AuthorizationDto(it.guardianId, studentId, it.fullName.ar, it.relation, it.phone, source = "GUARDIAN") } +
            jdbc.query(
                "select id, full_name, relation, phone, photo_file_id, valid_to from nursery.pickup_authorization where student_id = ? and revoked_at is null and (valid_to is null or valid_to >= ?) order by created_at",
                { rs, _ -> AuthorizationDto(rs.getObject(1, UUID::class.java), studentId, rs.getString(2), rs.getString(3), rs.getString(4), rs.getObject(5, UUID::class.java), rs.getDate(6)?.toLocalDate(), "ADDED") },
                studentId, Date.valueOf(access.today()),
            )

    @Transactional
    fun add(b: AuthorizationDto): AuthorizationDto {
        access.requireChild(b.studentId)
        if (b.fullName.isBlank() || b.fullName.length > 120) throw DomainException("name-required", "Enter the person's name")
        if (!Regex("^\\+[1-9][0-9]{7,14}$").matches(b.phone)) throw DomainException("invalid-phone", "Use the international form, like +201001234567")
        if (b.validTo != null && b.validTo.isBefore(access.today())) throw DomainException("invalid-dates", "The date is in the past")
        b.photoFileId?.let { files.requireOwnReadyFile(it, FilePurpose.NURSERY_PHOTO) }
        val id = Ids.newId()
        jdbc.update(
            "insert into nursery.pickup_authorization (id, tenant_id, student_id, full_name, relation, phone, photo_file_id, valid_to, created_at, created_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            id, tenant(), b.studentId, b.fullName.trim(), b.relation?.trim(), b.phone, b.photoFileId, b.validTo?.let(Date::valueOf), Timestamp.from(access.now()), user(),
        )
        audit.record("nursery.pickup.authorize", "PickupAuthorization", id, after = mapOf("studentId" to b.studentId, "fullName" to b.fullName.trim(), "validTo" to b.validTo))
        return b.copy(id = id, source = "ADDED")
    }

    @Transactional
    fun revoke(id: UUID) {
        val student = jdbc.queryForList("select student_id from nursery.pickup_authorization where id = ? and revoked_at is null", UUID::class.java, id).firstOrNull() ?: throw NotFoundException("PickupAuthorization", id)
        access.requireChild(student)
        jdbc.update("update nursery.pickup_authorization set revoked_at = ? where id = ?", Timestamp.from(access.now()), id)
        audit.record("nursery.pickup.revoke", "PickupAuthorization", id, after = mapOf("studentId" to student))
    }

    /** Sends a six-digit code to the authorized person's own phone. A new code replaces the last one. */
    fun sendCode(studentId: UUID, authorizationId: UUID): PickupCodeDto {
        val (person, code, expires) = tx.newTransaction {
            access.requireChild(studentId)
            val person = authorized(studentId).firstOrNull { it.id == authorizationId } ?: throw NotFoundException("PickupAuthorization", authorizationId)
            val recent = jdbc.queryForObject(
                "select count(*) from nursery.pickup_code where student_id = ? and created_at > ?", Int::class.java, studentId, Timestamp.from(access.now().minusSeconds(3600)),
            )!!
            if (recent >= 5) throw DomainException("too-many-codes", "Too many codes were requested. Try again later")
            val code = "%06d".format(random.nextInt(1_000_000))
            val expires = access.now().plusSeconds(CODE_MINUTES * 60)
            jdbc.update("update nursery.pickup_code set expires_at = ? where student_id = ? and authorization_id = ? and used_at is null and expires_at > ?", Timestamp.from(access.now()), studentId, authorizationId, Timestamp.from(access.now()))
            jdbc.update(
                "insert into nursery.pickup_code (id, tenant_id, student_id, authorization_id, code_hash, expires_at, created_at) values (?, ?, ?, ?, ?, ?, ?)",
                Ids.newId(), tenant(), studentId, authorizationId, hash(studentId, authorizationId, code), Timestamp.from(expires), Timestamp.from(access.now()),
            )
            audit.record("nursery.pickup.code-sent", "Student", studentId, after = mapOf("authorizationId" to authorizationId))
            Triple(person, code, expires)
        }
        otp.send(person.phone, code, "PICKUP", "ar")
        return PickupCodeDto(expires, if (access.isFamily()) code else null)
    }

    /**
     * Releases the child to an authorized person. OTP and QR check the one-time code (the QR carries the same code);
     * PHOTO is the staff member's word that the person matches the photo on file. Refusals are recorded.
     */
    fun verify(b: PickupBody): PickupDto {
        val refusal = tx.newTransaction { check(b) }
        if (refusal != null) {
            tx.newTransaction { audit.record("nursery.pickup.refused", "Student", b.studentId, after = mapOf("authorizationId" to b.authorizationId, "method" to b.method, "reason" to refusal.first)) }
            throw ForbiddenException(refusal.first, refusal.second)
        }
        return tx.newTransaction { release(b) }
    }

    private fun person(b: PickupBody) = authorized(b.studentId).firstOrNull { it.id == b.authorizationId }

    /** Why the pickup is refused, or null. A wrong code is counted here, in a transaction that commits. */
    private fun check(b: PickupBody): Pair<String, String>? {
        access.requireChild(b.studentId)
        if (b.method !in setOf("OTP", "QR", "PHOTO")) throw DomainException("invalid-method", "OTP, QR or PHOTO")
        val person = person(b) ?: return "not-authorized" to "This person is not authorized to collect the child"
        if (b.method == "PHOTO") return if (person.photoFileId == null) "no-photo" to "There is no photo of this person on file; use a code" else null
        val row = jdbc.query(
            "select id, code_hash, attempts from nursery.pickup_code where student_id = ? and authorization_id = ? and used_at is null and expires_at > ? order by created_at desc limit 1 for update",
            { rs, _ -> Triple(rs.getObject(1, UUID::class.java), rs.getString(2), rs.getInt(3)) }, b.studentId, b.authorizationId, Timestamp.from(access.now()),
        ).firstOrNull() ?: return "code-expired" to "There is no valid code. Send a new one"
        if (row.third >= 5) return "code-locked" to "Too many wrong codes. Send a new one"
        if (!MessageDigest.isEqual(hash(b.studentId, b.authorizationId!!, b.code.orEmpty().trim()).toByteArray(), row.second.toByteArray())) {
            jdbc.update("update nursery.pickup_code set attempts = attempts + 1 where id = ?", row.first)
            return "wrong-code" to "The code is not correct"
        }
        return null
    }

    private fun release(b: PickupBody): PickupDto {
        val person = person(b)!!
        val now = access.now()
        if (b.method != "PHOTO" && jdbc.update(
                "update nursery.pickup_code set used_at = ? where student_id = ? and authorization_id = ? and used_at is null and expires_at > ? and code_hash = ?",
                Timestamp.from(now), b.studentId, b.authorizationId, Timestamp.from(now), hash(b.studentId, b.authorizationId!!, b.code.orEmpty().trim()),
            ) == 0
        ) throw ConflictException("code-used", "The code was just used")
        val id = Ids.newId()
        val added = jdbc.update(
            "insert into nursery.pickup (id, tenant_id, student_id, authorization_id, person_name, method, on_day, at, verified_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?) on conflict (tenant_id, student_id, on_day) do nothing",
            id, tenant(), b.studentId, b.authorizationId, person.fullName, b.method, Date.valueOf(access.today()), Timestamp.from(now), user(),
        )
        if (added == 0) throw ConflictException("already-picked-up", "The child was already collected today")
        val name = access.names(listOf(b.studentId))[b.studentId]?.ar ?: ""
        notifications.notify(
            NotificationRequest(
                people.guardianUsers(listOf(b.studentId))[b.studentId].orEmpty(), "nursery.picked-up", NotificationCategory.NURSERY,
                mapOf("student.name" to name, "person" to person.fullName, "time" to now.atZone(access.zone()).format(DateTimeFormatter.ofPattern("HH:mm"))), "nursery-pickup:$id",
                deepLink = "/nursery/${b.studentId}", payload = mapOf("studentId" to b.studentId),
            ),
        )
        audit.record("nursery.pickup.release", "Student", b.studentId, after = mapOf("pickupId" to id, "person" to person.fullName, "method" to b.method))
        return PickupDto(id, b.studentId, person.fullName, b.method, now)
    }

    @Transactional(readOnly = true)
    fun pickups(day: LocalDate?): List<PickupDto> = jdbc.query(
        "select id, student_id, person_name, method, at from nursery.pickup where on_day = ? order by at desc",
        { rs, _ -> PickupDto(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getString(3), rs.getString(4), rs.getTimestamp(5).toInstant()) },
        Date.valueOf(day ?: access.today()),
    ).filter { access.sees(it.studentId) }

    companion object { const val CODE_MINUTES = 30L }
}

/** R31.2 developmental milestones. Ratings are kept as history; the latest one counts. */
@Service
@Transactional
class MilestoneService(private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: NurseryAccess, private val people: PeopleApi, private val audit: AuditTrail) {
    @Transactional(readOnly = true)
    fun progress(studentId: UUID?): List<SkillAreaDto> {
        studentId?.let(access::requireChild)
        val months = studentId?.let { people.birthDates(listOf(it))[it] }?.let { java.time.temporal.ChronoUnit.MONTHS.between(it, access.today()).toInt() }
        return jdbc.query(
            """select a.id, a.name::text, m.id, m.description::text, m.age_from_months, m.age_to_months, r.rating, r.rated_on
               from nursery.milestone m join nursery.skill_area a on a.id = m.skill_area_id
               left join lateral (select rating, rated_on from nursery.milestone_rating where milestone_id = m.id and student_id = ?::uuid order by created_at desc limit 1) r on true
               order by a.ordinal, m.age_from_months, m.ordinal""",
            { rs, _ ->
                val from = rs.getInt(5); val to = rs.getInt(6)
                json.readValue<LocalizedText>(rs.getString(2)) to MilestoneDto(
                    rs.getObject(3, UUID::class.java), json.readValue(rs.getString(4)), from, to, rs.getString(7), rs.getDate(8)?.toLocalDate(), months != null && months in from..to,
                )
            },
            studentId,
        ).groupBy({ it.first }, { it.second }).map { SkillAreaDto(it.key, it.value) }
    }

    fun rate(b: RateBody) {
        access.requireChild(b.studentId)
        if (b.rating !in setOf("NOT_YET", "EMERGING", "ACHIEVED")) throw DomainException("invalid-rating", "Unknown rating ${b.rating}")
        if (jdbc.queryForObject("select count(*) from nursery.milestone where id = ?", Int::class.java, b.milestoneId) == 0) throw NotFoundException("Milestone", b.milestoneId)
        jdbc.update(
            "insert into nursery.milestone_rating (id, tenant_id, student_id, milestone_id, rating, note, rated_on, rated_by, created_at) values (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            Ids.newId(), tenant(), b.studentId, b.milestoneId, b.rating, b.note?.trim()?.take(1000), Date.valueOf(access.today()), TaallamContext.require().requireUser(), Timestamp.from(access.now()),
        )
        audit.record("nursery.milestone.rate", "Student", b.studentId, after = mapOf("milestoneId" to b.milestoneId, "rating" to b.rating))
    }
}
