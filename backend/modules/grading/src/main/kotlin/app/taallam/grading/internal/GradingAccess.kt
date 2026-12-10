package app.taallam.grading.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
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

/** Who the caller is for grading rules: data scope, the teacher behind an assignment, the students a learner acts for. */
@Component
class GradingAccess(
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
    private val clock: Clock,
) {
    fun scope(): AccessScope = TaallamContext.require().scope
    fun userId(): UUID = TaallamContext.require().requireUser()

    fun staffId(): UUID? = when (val s = scope()) {
        is AccessScope.Assignments -> s.teacherId
        else -> people.staffByUser(userId())?.id
    }

    fun isTeacher(): Boolean = scope() is AccessScope.Assignments

    /** Supervisors and office staff (not teachers, not learners) review and approve. */
    fun isReviewer(): Boolean = when (scope()) {
        AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches, is AccessScope.Department -> true
        else -> false
    }

    /** Publishing is for school administration (branch or whole institution), not a department. */
    fun isPublisher(): Boolean = when (scope()) {
        AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches -> true
        else -> false
    }

    /** Students the caller acts for (a student themself, a parent's children); null for staff. */
    fun learnerStudents(): Set<UUID>? = when (val s = scope()) {
        is AccessScope.Self -> setOfNotNull(s.personId)
        is AccessScope.Children -> s.studentIds
        else -> null
    }

    fun officeSees(branchId: UUID, subjectId: UUID): Boolean = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform -> true
        is AccessScope.Branches -> branchId in s.branchIds
        is AccessScope.Department -> branchId in s.branchIds && subjectId in s.subjectIds
        else -> false
    }

    /** Staff who may see an assessment's marks: its teacher, or office staff whose scope covers it. */
    fun seesAssessment(a: GradedAssessment): Boolean = when (val s = scope()) {
        is AccessScope.Assignments -> curriculum.assignment(a.teachingAssignmentId)?.teacherId == s.teacherId
        else -> officeSees(a.branchId, a.subjectId)
    }

    /** Groups (classes or elective groups) and subjects a teacher teaches today. */
    fun teacherGroups(): Set<Pair<UUID, UUID>> = when (val s = scope()) {
        is AccessScope.Assignments -> curriculum.activeAssignments(today(), s.teacherId)
            .mapNotNull { a -> (a.classSectionId ?: a.electiveGroupId)?.let { it to a.subjectId } }.toSet()
        else -> emptySet()
    }

    fun branchOfGroup(groupId: UUID): UUID? = academic.classInfo(groupId)?.branchId
        ?: curriculum.electiveGroups(listOf(groupId))[groupId]?.let { academic.year(it.academicYearId)?.branchId }

    fun zone(): ZoneId {
        val tz = TaallamContext.tenantIdOrNull()?.let { tenancy.tenantInfo(it)?.settings?.timeZone } ?: "Africa/Cairo"
        return runCatching { ZoneId.of(tz) }.getOrDefault(ZoneId.of("Africa/Cairo"))
    }

    fun now(): Instant = clock.instant()
    fun today(): LocalDate = LocalDate.ofInstant(clock.instant(), zone())
}
