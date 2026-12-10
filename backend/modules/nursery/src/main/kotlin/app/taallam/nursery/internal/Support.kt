package app.taallam.nursery.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Component
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

internal fun tenant(): UUID = TaallamContext.require().requireTenant()
internal fun user(): UUID = TaallamContext.require().requireUser()
internal fun marks(n: Int) = List(n) { "?" }.joinToString(",")

/** Who sees which child: their guardians, the staff of their classes, and the office of their branch. */
@Component
class NurseryAccess(
    private val people: PeopleApi, private val academic: AcademicApi, private val curriculum: CurriculumApi, private val tenancy: TenancyApi, private val clock: Clock,
) {
    fun now(): Instant = clock.instant()
    fun zone(): ZoneId = runCatching { ZoneId.of(tenancy.tenantInfo(tenant())?.settings?.timeZone ?: "Africa/Cairo") }.getOrDefault(ZoneId.of("Africa/Cairo"))
    fun today(): LocalDate = LocalDate.ofInstant(now(), zone())

    fun isFamily() = TaallamContext.require().scope.let { it is AccessScope.Children || it is AccessScope.Self }

    private fun teacherClasses(staffId: UUID): Set<UUID> =
        curriculum.activeAssignments(today(), staffId).mapNotNull { it.classSectionId }.toSet() + academic.homeroomClasses(staffId)

    fun sees(studentId: UUID): Boolean = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> people.studentBranches(listOf(studentId)).isNotEmpty()
        is AccessScope.Branches -> people.studentBranches(listOf(studentId))[studentId] in s.branchIds
        is AccessScope.Department -> people.studentBranches(listOf(studentId))[studentId] in s.branchIds
        is AccessScope.Assignments -> people.currentClasses(listOf(studentId))[studentId] in teacherClasses(s.teacherId)
        is AccessScope.Children -> studentId in s.studentIds
        is AccessScope.Self -> studentId == s.personId
        AccessScope.None -> false
    }

    fun requireChild(studentId: UUID) { if (!sees(studentId)) throw NotFoundException("Student", studentId) }

    /** Children of a class the caller may see. */
    fun classChildren(classId: UUID, day: LocalDate): List<UUID> {
        val branch = academic.classInfo(classId)?.branchId
        val ok = when (val s = TaallamContext.require().scope) {
            AccessScope.Tenant, AccessScope.Platform -> branch != null
            is AccessScope.Branches -> branch in s.branchIds
            is AccessScope.Department -> branch in s.branchIds
            is AccessScope.Assignments -> classId in teacherClasses(s.teacherId)
            else -> false
        }
        if (!ok) throw NotFoundException("Class", classId)
        return people.rosters(listOf(classId), day)[classId].orEmpty()
    }

    fun names(ids: Collection<UUID>) = people.studentSummaries(ids.toList()).associate { it.id to it.fullName }
}
