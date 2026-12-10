package app.taallam.content.internal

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

/** Who the caller is for content and homework rules. */
@Component
class ContentAccess(private val people: PeopleApi, private val tenancy: TenancyApi, private val clock: Clock) {
    fun scope(): AccessScope = TaallamContext.require().scope

    /** The staff record of the caller, when they are a teacher or another staff member. */
    fun callerTeacherId(): UUID? = when (val s = scope()) {
        is AccessScope.Assignments -> s.teacherId
        else -> people.staffByUser(TaallamContext.require().requireUser())?.id
    }

    /** Students the caller acts for (a student themself, a parent's children), or null for staff. */
    fun callerStudents(): Set<UUID>? = when (val s = scope()) {
        is AccessScope.Self -> setOfNotNull(s.personId)
        is AccessScope.Children -> s.studentIds
        else -> null
    }

    fun isOffice(): Boolean = scope().let { it is AccessScope.Tenant || it is AccessScope.Platform || it is AccessScope.Branches || it is AccessScope.Department }

    /** Office callers: may they see records of [branchId] and [subjectId]? */
    fun officeSees(branchId: UUID, subjectId: UUID): Boolean = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform -> true
        is AccessScope.Branches -> branchId in s.branchIds
        is AccessScope.Department -> branchId in s.branchIds && subjectId in s.subjectIds
        else -> false
    }

    fun zone(): ZoneId {
        val tz = TaallamContext.tenantIdOrNull()?.let { tenancy.tenantInfo(it)?.settings?.timeZone } ?: "Africa/Cairo"
        return runCatching { ZoneId.of(tz) }.getOrDefault(ZoneId.of("Africa/Cairo"))
    }

    fun now(): Instant = clock.instant()
    fun today(): LocalDate = LocalDate.ofInstant(clock.instant(), zone())
}
