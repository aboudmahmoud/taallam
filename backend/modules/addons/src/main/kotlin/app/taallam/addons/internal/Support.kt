package app.taallam.addons.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.CurrencyCode
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Component
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.ResultSet
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.UUID

internal fun tenant(): UUID = TaallamContext.require().requireTenant()
internal fun user(): UUID = TaallamContext.require().requireUser()
internal fun marks(n: Int) = List(n) { "?" }.joinToString(",")
internal fun ts(i: Instant): Timestamp = Timestamp.from(i)
internal fun ResultSet.uuid(column: String): UUID? = getObject(column, UUID::class.java)
internal fun ResultSet.at(column: String): Instant? = getTimestamp(column)?.toInstant()
internal fun ResultSet.day(column: String): LocalDate? = getDate(column)?.toLocalDate()
internal fun JsonMapper.text(value: String): LocalizedText = readValue(value, LocalizedText::class.java)
internal fun JsonMapper.ids(value: String): List<UUID> = readValue<List<UUID>>(value)
internal fun JsonMapper.strings(value: String): List<String> = readValue<List<String>>(value)

/** Contract schema Money. */
data class Amount(val amountMinor: Long, val currency: String) {
    /** For messages: major units with the currency's decimals. */
    fun display(): String = java.math.BigDecimal.valueOf(amountMinor, CurrencyCode(currency).minorDigits).toPlainString() + " " + currency
}

/** Scope rules the add-ons share (docs/02-permission-matrix.md, row M34). */
@Component
class AddonAccess(
    private val people: PeopleApi, private val academic: AcademicApi, private val curriculum: CurriculumApi, private val tenancy: TenancyApi, private val clock: Clock,
) {
    fun scope(): AccessScope = TaallamContext.require().scope
    fun now(): Instant = clock.instant()
    private fun settings() = tenancy.tenantInfo(tenant())?.settings
    fun zone(): ZoneId = runCatching { ZoneId.of(settings()?.timeZone ?: "Africa/Cairo") }.getOrDefault(ZoneId.of("Africa/Cairo"))
    fun today(): LocalDate = LocalDate.ofInstant(now(), zone())
    fun currency(): String = settings()?.currency ?: "EGP"
    fun weekend(): List<Int> = settings()?.weekendDays ?: listOf(5, 6)
    fun shown(at: Instant): String = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm").format(at.atZone(zone()))

    /** The students a family member speaks for (a guardian's children, or the student), or null for staff. */
    fun family(): Set<UUID>? = when (val s = scope()) {
        is AccessScope.Children -> s.studentIds
        is AccessScope.Self -> setOfNotNull(s.personId)
        else -> null
    }

    private fun teacherClasses(staffId: UUID): Set<UUID> =
        curriculum.activeAssignments(today(), staffId).mapNotNull { it.classSectionId }.toSet() + academic.homeroomClasses(staffId)

    fun sees(studentId: UUID): Boolean = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform -> people.studentBranches(listOf(studentId)).isNotEmpty()
        is AccessScope.Branches -> people.studentBranches(listOf(studentId))[studentId] in s.branchIds
        is AccessScope.Department -> people.studentBranches(listOf(studentId))[studentId] in s.branchIds
        is AccessScope.Assignments -> people.currentClasses(listOf(studentId))[studentId] in teacherClasses(s.teacherId)
        is AccessScope.Children -> studentId in s.studentIds
        is AccessScope.Self -> studentId == s.personId
        AccessScope.None -> false
    }

    /** The student's branch; 404 when the caller may not see the student. */
    fun requireStudent(studentId: UUID): UUID {
        if (!sees(studentId)) throw NotFoundException("Student", studentId)
        return people.studentBranches(listOf(studentId))[studentId] ?: throw NotFoundException("Student", studentId)
    }

    /** The caller's own staff record, if any. */
    fun staffId(): UUID? = (scope() as? AccessScope.Assignments)?.teacherId ?: TaallamContext.require().userId?.let { people.staffByUser(it)?.id }

    /** Whether a row of [branchId] is visible to the calling staff member (teachers: their own branch). */
    fun inBranch(branchId: UUID): Boolean = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform -> true
        is AccessScope.Branches -> branchId in s.branchIds
        is AccessScope.Department -> branchId in s.branchIds
        is AccessScope.Assignments -> people.staff(listOf(s.teacherId))[s.teacherId]?.branchId == branchId
        else -> false
    }

    /** The branch a new record belongs to: the one given, or the only one the caller has. */
    fun branch(requested: UUID?): UUID {
        val allowed = tenancy.branchIds().filter(::inBranch)
        if (requested != null) return requested.takeIf { it in allowed } ?: throw NotFoundException("Branch", requested)
        return allowed.singleOrNull() ?: throw DomainException("branch-required", "Choose the branch")
    }

    fun requireBranch(branchId: UUID) = DataScope.requireBranch(branchId)

    fun names(ids: Collection<UUID>): Map<UUID, LocalizedText> = people.studentSummaries(ids.distinct()).associate { it.id to it.fullName }

    fun requireClasses(branchId: UUID, classIds: Collection<UUID>) {
        val known = academic.classes(classIds)
        classIds.firstOrNull { known[it]?.branchId != branchId }?.let { throw NotFoundException("Class", it) }
    }

    /** Students of the classes, or of every class of the branch's active year. */
    fun studentsOf(branchId: UUID, classIds: Collection<UUID>): Set<UUID> {
        val classes = classIds.ifEmpty { academic.activeYear(branchId)?.let { y -> academic.classesOfYear(y.id).map { it.id } }.orEmpty() }
        return if (classes.isEmpty()) emptySet() else people.rosters(classes, today()).values.flatten().toSet()
    }
}
