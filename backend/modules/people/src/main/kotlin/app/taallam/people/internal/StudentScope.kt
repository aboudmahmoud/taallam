package app.taallam.people.internal

import app.taallam.people.TeachingScopeProvider
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import org.springframework.beans.factory.ObjectProvider
import org.springframework.stereotype.Component
import java.time.Clock
import java.time.LocalDate
import java.util.UUID

/** Which students the caller may see (docs/02-permission-matrix.md §3), resolved once per call. */
sealed interface StudentScope {
    data object All : StudentScope
    data object Nothing : StudentScope
    data class Branches(val ids: Set<UUID>) : StudentScope
    data class Students(val ids: Set<UUID>) : StudentScope
    /** Teacher: students currently enrolled in these classes, plus members of the teacher's elective groups. */
    data class Teaching(val classIds: Set<UUID>, val studentIds: Set<UUID>) : StudentScope
}

@Component
class StudentScopes(private val teaching: ObjectProvider<TeachingScopeProvider>, private val clock: Clock) {
    fun current(): StudentScope = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> StudentScope.All
        is AccessScope.Branches -> StudentScope.Branches(s.branchIds)
        is AccessScope.Department -> StudentScope.Branches(s.branchIds)
        is AccessScope.Children -> StudentScope.Students(s.studentIds)
        is AccessScope.Self -> s.personId?.let { StudentScope.Students(setOf(it)) } ?: StudentScope.Nothing
        is AccessScope.Assignments -> teaching.ifAvailable?.let {
            val today = LocalDate.now(clock)
            StudentScope.Teaching(it.classesOf(s.teacherId, today), it.electiveStudentsOf(s.teacherId, today))
        } ?: StudentScope.Nothing
        AccessScope.None -> StudentScope.Nothing
    }

    /** Branch-level visibility only (ID-card scanning, gate checks): person-level scopes see their own branch-less view. */
    fun branchesOnly(): Set<UUID>? = when (val s = TaallamContext.require().scope) {
        is AccessScope.Branches -> s.branchIds
        is AccessScope.Department -> s.branchIds
        else -> null
    }
}

fun StudentScope.allows(student: Student, currentClassId: UUID?): Boolean = when (this) {
    StudentScope.All -> true
    StudentScope.Nothing -> false
    is StudentScope.Branches -> student.branchId in ids
    is StudentScope.Students -> student.id in ids
    is StudentScope.Teaching -> (currentClassId != null && currentClassId in classIds) || student.id in studentIds
}
