package app.taallam.curriculum.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.AssignmentInfo
import app.taallam.curriculum.CurriculumApi
import app.taallam.curriculum.ElectiveGroupInfo
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.people.TeachingScopeProvider
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.DataScope
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.time.LocalDate
import java.util.UUID

data class AssignmentInput(
    val academicYearId: UUID, val teacherId: UUID, val subjectId: UUID, val classSectionId: UUID?, val electiveGroupId: UUID?,
    val role: AssignmentRole, val validFrom: LocalDate, val validTo: LocalDate?,
)

/** M4: teacher–subject–class/elective assignments with history, rosters as of a date and the teacher data scope. */
@Service
@Transactional
class AssignmentService(
    private val assignments: TeachingAssignmentRepository,
    private val groups: ElectiveGroupRepository,
    private val members: ElectiveMemberRepository,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val audit: AuditTrail,
    private val syllabi: SyllabusRepository,
    private val syllabusUnits: SyllabusUnitRepository,
    private val syllabusLessons: SyllabusLessonRepository,
    private val jdbc: org.springframework.jdbc.core.JdbcTemplate,
    private val json: tools.jackson.databind.json.JsonMapper,
    private val clock: java.time.Clock,
) : CurriculumApi, TeachingScopeProvider {

    @Transactional(readOnly = true)
    override fun objectives(ids: Collection<UUID>): Map<UUID, app.taallam.curriculum.ObjectiveInfo> {
        if (ids.isEmpty()) return emptyMap()
        val distinct = ids.toSet().toList()
        return jdbc.query(
            "select id, lesson_id, code, text::text from curriculum.learning_objective where deleted_at is null and id in (${distinct.joinToString(",") { "?" }})",
            { rs, _ ->
                val id = rs.getObject(1, UUID::class.java)
                id to app.taallam.curriculum.ObjectiveInfo(id, rs.getObject(2, UUID::class.java), rs.getString(3), json.readValue(rs.getString(4), app.taallam.kernel.LocalizedText::class.java))
            },
            *distinct.toTypedArray(),
        ).toMap()
    }

    @Transactional(readOnly = true)
    override fun objectivesOfLesson(lessonId: UUID): List<app.taallam.curriculum.ObjectiveInfo> =
        objectives(jdbc.queryForList("select id from curriculum.learning_objective where deleted_at is null and lesson_id = ?", UUID::class.java, lessonId).filterNotNull()).values.sortedBy { it.code }

    @Transactional(readOnly = true)
    override fun lessons(ids: Collection<UUID>): Map<UUID, app.taallam.curriculum.SyllabusNodeInfo> {
        if (ids.isEmpty()) return emptyMap()
        val list = syllabusLessons.findAllById(ids.toSet()).filter { !it.isDeleted }
        val owners = syllabi.findAllById(list.map { it.syllabusId }.toSet()).associateBy { it.id }
        return list.mapNotNull { l -> owners[l.syllabusId]?.takeIf { !it.isDeleted }?.let { s -> l.id to app.taallam.curriculum.SyllabusNodeInfo(l.id, s.id, l.unitId, s.subjectId, s.gradeNodeId, l.code, l.title) } }.toMap()
    }

    @Transactional(readOnly = true)
    override fun units(ids: Collection<UUID>): Map<UUID, app.taallam.curriculum.SyllabusNodeInfo> {
        if (ids.isEmpty()) return emptyMap()
        val list = syllabusUnits.findAllById(ids.toSet()).filter { !it.isDeleted }
        val owners = syllabi.findAllById(list.map { it.syllabusId }.toSet()).associateBy { it.id }
        return list.mapNotNull { u -> owners[u.syllabusId]?.takeIf { !it.isDeleted }?.let { s -> u.id to app.taallam.curriculum.SyllabusNodeInfo(u.id, s.id, u.id, s.subjectId, s.gradeNodeId, u.code, u.title) } }.toMap()
    }

    @Transactional(readOnly = true)
    override fun syllabusNodesByCode(subjectId: UUID, gradeNodeId: UUID?): app.taallam.curriculum.SyllabusCodes {
        val owners = syllabi.findAllByDeletedAtIsNull().filter { it.subjectId == subjectId && (gradeNodeId == null || it.gradeNodeId == gradeNodeId) }.sortedBy { it.createdAt }
        val units = LinkedHashMap<String, app.taallam.curriculum.SyllabusNodeInfo>()
        val lessons = LinkedHashMap<String, app.taallam.curriculum.SyllabusNodeInfo>()
        owners.forEach { s ->
            syllabusUnits.findAllBySyllabusIdAndDeletedAtIsNull(s.id).forEach { u -> units[u.code] = app.taallam.curriculum.SyllabusNodeInfo(u.id, s.id, u.id, s.subjectId, s.gradeNodeId, u.code, u.title) }
            syllabusLessons.findAllBySyllabusIdAndDeletedAtIsNull(s.id).forEach { l -> lessons[l.code] = app.taallam.curriculum.SyllabusNodeInfo(l.id, s.id, l.unitId, s.subjectId, s.gradeNodeId, l.code, l.title) }
        }
        return app.taallam.curriculum.SyllabusCodes(units, lessons)
    }

    @Transactional(readOnly = true)
    fun list(yearId: UUID?, teacherId: UUID?, classId: UUID?, asOf: LocalDate?): List<TeachingAssignment> {
        val base = when {
            teacherId != null -> assignments.findAllByTeacherIdAndDeletedAtIsNull(teacherId)
            yearId != null -> assignments.findAllByAcademicYearIdAndDeletedAtIsNull(yearId)
            asOf != null -> assignments.activeOn(asOf)
            else -> assignments.findAll().filter { !it.isDeleted }
        }
        val visible = visibleFilter()
        return base.filter { a ->
            (yearId == null || a.academicYearId == yearId) && (classId == null || a.classSectionId == classId) &&
                (asOf == null || a.activeOn(asOf)) && visible(a)
        }.sortedWith(compareBy({ it.academicYearId }, { it.classSectionId }, { it.subjectId }, { it.validFrom }))
    }

    /** Teachers see their own assignments; branch-limited roles see their branches; tenant roles see all. */
    private fun visibleFilter(): (TeachingAssignment) -> Boolean = when (val s = TaallamContext.require().scope) {
        is AccessScope.Assignments -> { a -> a.teacherId == s.teacherId }
        is AccessScope.Self -> { a -> a.teacherId == s.personId }
        else -> DataScope.branches()?.let { branches -> { a: TeachingAssignment -> branchOf(a) in branches } } ?: { _ -> true }
    }

    private fun branchOf(a: TeachingAssignment): UUID? = academic.year(a.academicYearId)?.branchId

    fun create(input: AssignmentInput): TeachingAssignment {
        val year = academic.year(input.academicYearId) ?: throw NotFoundException("AcademicYear", input.academicYearId)
        DataScope.requireBranch(year.branchId)
        if (year.status == "CLOSED") throw ConflictException("year-closed", "Assignments of a closed year cannot change")
        if ((input.classSectionId == null) == (input.electiveGroupId == null)) throw DomainException("target-required", "Give exactly one of classSectionId or electiveGroupId")
        val teacher = people.staff(listOf(input.teacherId))[input.teacherId] ?: throw NotFoundException("Staff", input.teacherId)
        if (teacher.branchId != year.branchId) throw DomainException("branch-mismatch", "The teacher works in another branch")
        academic.subject(input.subjectId) ?: throw NotFoundException("Subject", input.subjectId)
        input.classSectionId?.let { cid ->
            val c = academic.classInfo(cid) ?: throw NotFoundException("ClassSection", cid)
            if (c.academicYearId != input.academicYearId) throw DomainException("year-mismatch", "The class belongs to another academic year")
        }
        input.electiveGroupId?.let { gid ->
            val g = groups.findById(gid).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("ElectiveGroup", gid)
            if (g.academicYearId != input.academicYearId) throw DomainException("year-mismatch", "The group belongs to another academic year")
            if (g.subjectId != input.subjectId) throw DomainException("subject-mismatch", "The group is for another subject")
        }
        if (input.validFrom.isBefore(year.startsOn) || input.validFrom.isAfter(year.endsOn)) throw DomainException("outside-year", "validFrom is outside the academic year")
        if (input.validTo != null && input.validTo.isBefore(input.validFrom)) throw DomainException("invalid-dates", "validTo must not be before validFrom")
        if (input.role == AssignmentRole.PRIMARY) {
            val same = input.classSectionId?.let { assignments.findAllBySubjectIdAndClassSectionIdAndDeletedAtIsNull(input.subjectId, it) }
                ?: assignments.findAllBySubjectIdAndElectiveGroupIdAndDeletedAtIsNull(input.subjectId, input.electiveGroupId!!)
            if (same.any { it.role == AssignmentRole.PRIMARY && it.overlaps(input.validFrom, input.validTo) }) {
                throw ConflictException("primary-exists", "This subject already has a primary teacher for the class in that period; use reassign")
            }
        }
        val a = assignments.save(
            TeachingAssignment(input.academicYearId, input.teacherId, input.subjectId, input.classSectionId, input.electiveGroupId, input.role, input.validFrom, input.validTo),
        )
        audit.record("curriculum.assignment.create", "TeachingAssignment", a.id, after = mapOf("teacherId" to a.teacherId, "subjectId" to a.subjectId))
        return a
    }

    /** R4.3: closes the current row the day before [effectiveFrom] and opens a row for the new teacher. */
    fun reassign(id: UUID, newTeacherId: UUID, effectiveFrom: LocalDate): TeachingAssignment {
        val old = load(id)
        if (old.teacherId == newTeacherId) throw DomainException("same-teacher", "The new teacher is the current teacher")
        if (old.validTo != null && effectiveFrom.isAfter(old.validTo)) throw DomainException("after-end", "effectiveFrom is after the assignment ends")
        val teacher = people.staff(listOf(newTeacherId))[newTeacherId] ?: throw NotFoundException("Staff", newTeacherId)
        val year = academic.year(old.academicYearId)!!
        if (teacher.branchId != year.branchId) throw DomainException("branch-mismatch", "The teacher works in another branch")
        val endOfNew = old.validTo
        if (!effectiveFrom.isAfter(old.validFrom)) {
            // The old teacher never taught: replace the row instead of keeping an empty period.
            old.softDelete()
        } else {
            old.validTo = effectiveFrom.minusDays(1)
        }
        assignments.saveAndFlush(old)
        val start = if (effectiveFrom.isBefore(old.validFrom)) old.validFrom else effectiveFrom
        val a = assignments.save(TeachingAssignment(old.academicYearId, newTeacherId, old.subjectId, old.classSectionId, old.electiveGroupId, old.role, start, endOfNew))
        audit.record("curriculum.assignment.reassign", "TeachingAssignment", a.id, before = mapOf("assignmentId" to old.id, "teacherId" to old.teacherId), after = mapOf("teacherId" to newTeacherId, "from" to start))
        return a
    }

    @Transactional(readOnly = true)
    fun load(id: UUID): TeachingAssignment {
        val a = assignments.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("TeachingAssignment", id)
        if (!visibleFilter()(a)) throw NotFoundException("TeachingAssignment", id)
        return a
    }

    @Transactional(readOnly = true)
    fun rosterIds(id: UUID, day: LocalDate): List<UUID> = roster(load(id), day)

    private fun roster(a: TeachingAssignment, day: LocalDate): List<UUID> = when {
        a.classSectionId != null -> a.classSectionId?.let { cid -> people.rosters(listOf(cid), day)[cid] }.orEmpty()
        else -> members.findAllByGroupIdAndDeletedAtIsNull(a.electiveGroupId!!).filter { it.activeOn(day) }.map { it.studentId }
    }

    /** Assignments plus display names (teacher, subject, class or group). */
    @Transactional(readOnly = true)
    fun names(list: List<TeachingAssignment>): Triple<Map<UUID, LocalizedText>, Map<UUID, LocalizedText>, Map<UUID, LocalizedText>> {
        val teachers = people.staff(list.map { it.teacherId }.toSet()).mapValues { it.value.fullName }
        val subjects = academic.subjects(list.map { it.subjectId }.toSet()).mapValues { it.value.name }
        val classes = academic.classes(list.mapNotNull { it.classSectionId }.toSet()).mapValues { it.value.name } +
            groups.findAllById(list.mapNotNull { it.electiveGroupId }.toSet()).associate { it.id to it.name }
        return Triple(teachers, subjects, classes)
    }

    // ---- elective groups (R4.2) ----

    @Transactional(readOnly = true)
    fun listGroups(yearId: UUID?): List<Pair<ElectiveGroup, List<UUID>>> {
        val list = if (yearId != null) groups.findAllByAcademicYearIdAndDeletedAtIsNull(yearId) else groups.findAll().filter { !it.isDeleted }
        val visible = DataScope.branches()
        val filtered = list.filter { g -> visible == null || academic.year(g.academicYearId)?.branchId in visible }
        val today = LocalDate.now(clock)
        val byGroup = members.findAllByGroupIdInAndDeletedAtIsNull(filtered.map { it.id }).filter { it.activeOn(today) }.groupBy({ it.groupId }, { it.studentId })
        return filtered.map { it to byGroup[it.id].orEmpty() }
    }

    fun createGroup(yearId: UUID, subjectId: UUID, name: LocalizedText, weeklyPeriods: Int?, studentIds: List<UUID>): Pair<ElectiveGroup, List<UUID>> {
        val year = academic.year(yearId) ?: throw NotFoundException("AcademicYear", yearId)
        DataScope.requireBranch(year.branchId)
        academic.subject(subjectId) ?: throw NotFoundException("Subject", subjectId)
        if (name.ar.isBlank()) throw DomainException("name-required", "The Arabic name is required")
        if (weeklyPeriods != null && weeklyPeriods !in 0..60) throw DomainException("invalid-periods", "weeklyPeriods must be 0..60")
        val ids = studentIds.distinct()
        val classes = people.currentClasses(ids)
        val classInfo = academic.classes(classes.values.toSet())
        ids.forEach { sid ->
            val c = classes[sid]?.let { classInfo[it] } ?: throw DomainException("student-not-enrolled", "Student $sid is not enrolled")
            if (c.academicYearId != yearId) throw DomainException("year-mismatch", "Student $sid is enrolled in another year")
        }
        val g = groups.save(ElectiveGroup(yearId, subjectId, name, weeklyPeriods))
        val from = maxOf(year.startsOn, LocalDate.now(clock)).coerceAtMost(year.endsOn)
        members.saveAll(ids.map { ElectiveMember(g.id, it, from, null) })
        audit.record("curriculum.elective-group.create", "ElectiveGroup", g.id, after = mapOf("students" to ids.size))
        return g to ids
    }

    // ---- CurriculumApi ----

    @Transactional(readOnly = true)
    override fun activeAssignments(day: LocalDate, teacherId: UUID?): List<AssignmentInfo> =
        (teacherId?.let { assignments.findAllByTeacherIdAndDeletedAtIsNull(it).filter { a -> a.activeOn(day) } } ?: assignments.activeOn(day)).map { it.info() }

    @Transactional(readOnly = true)
    override fun assignment(id: UUID): AssignmentInfo? = assignments.findById(id).orElse(null)?.takeIf { !it.isDeleted }?.info()

    @Transactional(readOnly = true)
    override fun roster(assignmentId: UUID, day: LocalDate): List<UUID> =
        assignments.findById(assignmentId).orElse(null)?.takeIf { !it.isDeleted }?.let { roster(it, day) }.orEmpty()

    @Transactional(readOnly = true)
    override fun electiveGroups(ids: Collection<UUID>): Map<UUID, ElectiveGroupInfo> =
        if (ids.isEmpty()) emptyMap() else groups.findAllById(ids.toSet()).filter { !it.isDeleted }.associate { it.id to ElectiveGroupInfo(it.id, it.academicYearId, it.subjectId, it.name) }

    @Transactional(readOnly = true)
    override fun electiveMembers(groupIds: Collection<UUID>, day: LocalDate): Map<UUID, List<UUID>> =
        if (groupIds.isEmpty()) emptyMap()
        else members.findAllByGroupIdInAndDeletedAtIsNull(groupIds.toSet()).filter { it.activeOn(day) }.groupBy({ it.groupId }, { it.studentId })

    @Transactional(readOnly = true)
    override fun electiveGroupsOfStudents(studentIds: Collection<UUID>, day: LocalDate): Map<UUID, Set<UUID>> =
        if (studentIds.isEmpty()) emptyMap()
        else members.findAllByStudentIdInAndDeletedAtIsNull(studentIds.toSet()).filter { it.activeOn(day) }
            .groupBy({ it.studentId }, { it.groupId }).mapValues { it.value.toSet() }

    // ---- TeachingScopeProvider ----

    @Transactional(readOnly = true)
    override fun classesOf(teacherId: UUID, day: LocalDate): Set<UUID> =
        assignments.findAllByTeacherIdAndDeletedAtIsNull(teacherId).filter { it.activeOn(day) }.mapNotNull { it.classSectionId }.toSet()

    @Transactional(readOnly = true)
    override fun electiveStudentsOf(teacherId: UUID, day: LocalDate): Set<UUID> {
        val groupIds = assignments.findAllByTeacherIdAndDeletedAtIsNull(teacherId).filter { it.activeOn(day) }.mapNotNull { it.electiveGroupId }
        if (groupIds.isEmpty()) return emptySet()
        return members.findAllByGroupIdInAndDeletedAtIsNull(groupIds).filter { it.activeOn(day) }.map { it.studentId }.toSet()
    }

    @Transactional(readOnly = true)
    override fun weeklyPeriodsOf(teacherId: UUID, day: LocalDate): Int {
        val active = assignments.findAllByTeacherIdAndDeletedAtIsNull(teacherId).filter { it.activeOn(day) }
        val classes = academic.classes(active.mapNotNull { it.classSectionId }.toSet())
        val groupPeriods = groups.findAllById(active.mapNotNull { it.electiveGroupId }.toSet()).associate { it.id to (it.weeklyPeriods ?: 0) }
        return active.sumOf { a ->
            a.classSectionId?.let { cid -> classes[cid]?.let { academic.weeklyPeriods(it.gradeNodeId, a.subjectId) } ?: 0 } ?: (groupPeriods[a.electiveGroupId] ?: 0)
        }
    }

    private fun TeachingAssignment.info() = AssignmentInfo(id, academicYearId, teacherId, subjectId, classSectionId, electiveGroupId, role.name, validFrom, validTo)
}
