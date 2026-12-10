package app.taallam.support.internal

import app.taallam.curriculum.CurriculumApi
import app.taallam.identity.IdentityApi
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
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

/** Who the caller is for M10 rules: the office (by branch), a teacher (by their staff record) or a student/parent. */
@Component
class SupportAccess(
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val identity: IdentityApi,
    private val tenancy: TenancyApi,
    private val notifications: NotificationApi,
    private val clock: Clock,
) {
    fun scope(): AccessScope = TaallamContext.require().scope
    fun me(): UUID = TaallamContext.require().requireUser()
    fun tenant(): UUID = TaallamContext.require().requireTenant()

    /** Students the caller acts for (a student themself, a parent's children), or null for staff. */
    fun callerStudents(): Set<UUID>? = when (val s = scope()) {
        is AccessScope.Self -> setOfNotNull(s.personId)
        is AccessScope.Children -> s.studentIds
        else -> null
    }

    /** The caller's staff record id (teachers and other staff), or null. */
    fun callerStaffId(): UUID? = when (val s = scope()) {
        is AccessScope.Assignments -> s.teacherId
        else -> people.staffByUser(me())?.id
    }

    fun isOffice(): Boolean = scope().let { it is AccessScope.Tenant || it is AccessScope.Platform || it is AccessScope.Branches || it is AccessScope.Department }

    /** Office callers: may they see records of [branchId]? */
    fun officeSees(branchId: UUID?): Boolean = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform -> true
        is AccessScope.Branches -> branchId != null && branchId in s.branchIds
        is AccessScope.Department -> branchId != null && branchId in s.branchIds
        else -> false
    }

    /** Branches an office caller covers, or null for the whole school. Empty for non-office callers. */
    fun officeBranches(): Set<UUID>? = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform -> null
        is AccessScope.Branches -> s.branchIds
        is AccessScope.Department -> s.branchIds
        else -> emptySet()
    }

    /** Students in the classes a teacher teaches today. */
    fun teacherStudents(staffId: UUID): Set<UUID> {
        val day = today()
        val mine = curriculum.activeAssignments(day, staffId)
        val classes = mine.mapNotNull { it.classSectionId }.toSet()
        val electives = mine.mapNotNull { it.electiveGroupId }.toSet()
        return people.rosters(classes, day).values.flatten().toSet() + curriculum.electiveMembers(electives, day).values.flatten()
    }

    fun zone(): ZoneId {
        val tz = TaallamContext.tenantIdOrNull()?.let { tenancy.tenantInfo(it)?.settings?.timeZone } ?: "Africa/Cairo"
        return runCatching { ZoneId.of(tz) }.getOrDefault(ZoneId.of("Africa/Cairo"))
    }

    fun now(): Instant = clock.instant()
    fun today(): LocalDate = LocalDate.ofInstant(clock.instant(), zone())

    fun names(userIds: Collection<UUID>): Map<UUID, String> = identity.chatIdentities(userIds.toSet()).mapValues { it.value.displayName }

    /** Everyone who should hear about a student: the student's own accounts and the guardians' accounts. */
    fun studentAndGuardians(studentId: UUID): Set<UUID> =
        (identity.usersOfPersons(listOf(studentId)).values.flatten() + people.guardianUsers(listOf(studentId)).values.flatten()).toSet()

    fun notify(users: Collection<UUID>, event: String, vars: Map<String, String>, dedup: String, link: String) {
        val to = users.toSet() - me()
        if (to.isEmpty()) return
        notifications.notify(NotificationRequest(to, event, NotificationCategory.SUPPORT, vars, dedupKey = dedup, deepLink = link))
    }

    /** As [notify], for scheduled work with no current user. */
    fun notifySystem(users: Collection<UUID>, event: String, vars: Map<String, String>, dedup: String, link: String) {
        if (users.isEmpty()) return
        notifications.notify(NotificationRequest(users.toSet(), event, NotificationCategory.SUPPORT, vars, dedupKey = dedup, deepLink = link))
    }
}
