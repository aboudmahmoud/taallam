package app.taallam.academic.internal

import app.taallam.academic.AcademicApi
import app.taallam.academic.CalendarEventInfo
import app.taallam.academic.ClassInfo
import app.taallam.academic.RoomInfo
import app.taallam.academic.TermInfo
import app.taallam.academic.GradingPeriodInfo
import app.taallam.academic.GradeInfo
import app.taallam.academic.SubjectInfo
import app.taallam.academic.YearInfo
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.time.LocalDate
import java.util.UUID

data class TermInput(val id: UUID?, val name: LocalizedText, val ordinal: Int, val startsOn: LocalDate, val endsOn: LocalDate)
data class NodeInput(val branchId: UUID, val parentId: UUID?, val typeId: UUID, val code: String, val name: LocalizedText, val sortOrder: Int?)
data class ClassInput(
    val gradeNodeId: UUID, val academicYearId: UUID, val code: String, val name: LocalizedText, val capacity: Int?,
    val homeroomTeacherId: UUID?, val roomId: UUID?,
)
data class SubjectInput(val code: String, val name: LocalizedText, val category: SubjectCategory, val creditHours: BigDecimal?, val color: String?, val language: String?)
data class GradeSubjectInput(val subjectId: UUID, val weeklyPeriods: Int?, val graded: Boolean)
data class EventInput(
    val academicYearId: UUID?, val kind: EventKind, val title: LocalizedText, val startsOn: LocalDate, val endsOn: LocalDate,
    val branchIds: List<UUID>?, val audience: List<String>?,
)

@Service
@Transactional
class AcademicService(
    private val years: AcademicYearRepository,
    private val terms: TermRepository,
    private val periods: GradingPeriodRepository,
    private val nodeTypes: StructureNodeTypeRepository,
    private val nodes: StructureNodeRepository,
    private val rooms: RoomRepository,
    private val classes: ClassSectionRepository,
    private val subjects: SubjectRepository,
    private val gradeSubjects: GradeSubjectRepository,
    private val events: CalendarEventRepository,
    private val tenancy: TenancyApi,
    private val audit: AuditTrail,
    private val clock: java.time.Clock,
) : AcademicApi {

    // ---- years, terms, grading periods (R1.3) ----

    @Transactional(readOnly = true)
    fun listYears(branchId: UUID?): List<AcademicYear> {
        val visible = DataScope.branches()
        val all = if (branchId != null) years.findAllByBranchIdAndDeletedAtIsNullOrderByStartsOnDesc(branchId) else years.findAllByDeletedAtIsNullOrderByStartsOnDesc()
        return if (visible == null) all else all.filter { it.branchId in visible }
    }

    fun createYear(branchId: UUID, name: LocalizedText, startsOn: LocalDate, endsOn: LocalDate): AcademicYear {
        requireBranch(branchId)
        if (!endsOn.isAfter(startsOn)) throw DomainException("invalid-dates", "endsOn must be after startsOn")
        val overlapping = years.findAllByBranchIdAndDeletedAtIsNullOrderByStartsOnDesc(branchId)
            .any { !it.startsOn.isAfter(endsOn) && !it.endsOn.isBefore(startsOn) }
        if (overlapping) throw ConflictException("year-overlap", "Another academic year of this branch overlaps these dates")
        val y = years.save(AcademicYear(branchId, name, startsOn, endsOn))
        audit.record("academic.year.create", "AcademicYear", y.id, after = mapOf("branchId" to branchId, "startsOn" to startsOn, "endsOn" to endsOn))
        return y
    }

    /** A1.1: activating a year closes the branch's currently active one. */
    fun activateYear(id: UUID): AcademicYear {
        val y = year0(id)
        if (y.status == YearStatus.ACTIVE) return y
        if (y.status == YearStatus.CLOSED) throw ConflictException("year-closed", "A closed academic year cannot be reactivated")
        years.findByBranchIdAndStatusAndDeletedAtIsNull(y.branchId, YearStatus.ACTIVE)?.let {
            it.status = YearStatus.CLOSED
            years.saveAndFlush(it)
        }
        y.status = YearStatus.ACTIVE
        audit.record("academic.year.activate", "AcademicYear", y.id)
        return years.save(y)
    }

    @Transactional(readOnly = true)
    fun listTerms(yearId: UUID): List<Term> = year0(yearId).let { terms.findAllByAcademicYearIdOrderByOrdinal(yearId) }

    fun replaceTerms(yearId: UUID, input: List<TermInput>): List<Term> {
        val y = year0(yearId)
        if (y.status == YearStatus.CLOSED) throw ConflictException("year-closed", "Terms of a closed year cannot change")
        if (input.map { it.ordinal }.toSet().size != input.size) throw DomainException("duplicate-ordinal", "Term ordinals must be unique")
        val sorted = input.sortedBy { it.startsOn }
        sorted.forEach {
            if (it.endsOn.isBefore(it.startsOn)) throw DomainException("invalid-dates", "Term ${it.ordinal} ends before it starts")
            if (!y.contains(it.startsOn) || !y.contains(it.endsOn)) throw DomainException("outside-year", "Term ${it.ordinal} is outside the academic year")
        }
        sorted.zipWithNext().forEach { (a, b) -> if (!b.startsOn.isAfter(a.endsOn)) throw DomainException("term-overlap", "Terms ${a.ordinal} and ${b.ordinal} overlap") }

        val existing = terms.findAllByAcademicYearIdOrderByOrdinal(yearId)
        val byId = existing.associateBy { it.id }
        val kept = mutableSetOf<UUID>()
        val result = input.sortedBy { it.ordinal }.map { t ->
            val current = t.id?.let { byId[it] ?: throw NotFoundException("Term", it) } ?: existing.firstOrNull { it.ordinal == t.ordinal && it.id !in kept }
            if (current != null) {
                kept += current.id
                current.name = t.name; current.ordinal = t.ordinal; current.startsOn = t.startsOn; current.endsOn = t.endsOn
                current
            } else Term(yearId, t.name, t.ordinal, t.startsOn, t.endsOn)
        }
        existing.filter { it.id !in kept }.forEach {
            if (periods.existsByTermId(it.id)) throw ConflictException("term-in-use", "Term ${it.ordinal} has grading periods; move them first")
            terms.delete(it)
        }
        terms.flush()
        audit.record("academic.terms.replace", "AcademicYear", yearId, after = mapOf("terms" to input.size))
        return terms.saveAll(result)
    }

    @Transactional(readOnly = true)
    fun listPeriods(yearId: UUID): List<GradingPeriod> = year0(yearId).let { periods.findAllByAcademicYearIdAndDeletedAtIsNullOrderByStartsOn(yearId) }

    fun createPeriod(yearId: UUID, termId: UUID?, kind: PeriodKind, name: LocalizedText, startsOn: LocalDate, endsOn: LocalDate): GradingPeriod {
        val y = year0(yearId)
        if (endsOn.isBefore(startsOn)) throw DomainException("invalid-dates", "endsOn must not be before startsOn")
        if (!y.contains(startsOn) || !y.contains(endsOn)) throw DomainException("outside-year", "The grading period is outside the academic year")
        if (termId != null) {
            val t = terms.findById(termId).orElse(null)?.takeIf { it.academicYearId == yearId } ?: throw NotFoundException("Term", termId)
            if (startsOn.isBefore(t.startsOn) || endsOn.isAfter(t.endsOn)) throw DomainException("outside-term", "The grading period is outside its term")
        }
        return periods.save(GradingPeriod(yearId, termId, kind, name, startsOn, endsOn))
    }

    // ---- structure (R1.4) ----

    @Transactional(readOnly = true)
    fun listNodeTypes(): List<StructureNodeType> = nodeTypes.findAllByDeletedAtIsNullOrderByDepth()

    fun replaceNodeTypes(input: List<Triple<String, LocalizedText, Int>>): List<StructureNodeType> {
        val keys = input.map { it.first.trim().uppercase() }
        if (keys.toSet().size != keys.size) throw DomainException("duplicate-key", "Node type keys must be unique")
        keys.forEach { if (!Regex("^[A-Z][A-Z0-9_]{0,31}$").matches(it)) throw DomainException("invalid-key", "Invalid node type key $it") }
        input.forEach { if (it.third !in 0..8) throw DomainException("invalid-depth", "Depth must be 0..8") }
        val existing = nodeTypes.findAllByDeletedAtIsNullOrderByDepth().associateBy { it.key }
        val result = input.mapIndexed { i, (_, label, depth) ->
            val key = keys[i]
            existing[key]?.also { it.label = label; it.depth = depth } ?: StructureNodeType(key, label, depth)
        }
        existing.values.filter { it.key !in keys }.forEach {
            if (nodes.existsByTypeIdAndDeletedAtIsNull(it.id)) throw ConflictException("type-in-use", "Node type ${it.key} is used by structure nodes")
            it.softDelete()
        }
        audit.record("academic.node-types.replace", "StructureNodeType", null, after = mapOf("keys" to keys))
        return nodeTypes.saveAll(result).sortedBy { it.depth }
    }

    @Transactional(readOnly = true)
    fun listNodes(branchId: UUID?): List<StructureNode> {
        val visible = DataScope.branches()
        val all = if (branchId != null) nodes.findAllByBranchIdAndDeletedAtIsNullOrderBySortOrder(branchId) else nodes.findAllByDeletedAtIsNullOrderBySortOrder()
        return if (visible == null) all else all.filter { it.branchId in visible }
    }

    fun createNode(input: NodeInput): StructureNode {
        validateNode(input, null)
        val sort = input.sortOrder ?: (listNodes(input.branchId).filter { it.parentId == input.parentId }.maxOfOrNull { it.sortOrder }?.plus(1) ?: 0)
        val n = nodes.save(StructureNode(input.branchId, input.parentId, input.typeId, input.code.trim(), input.name, sort))
        audit.record("academic.node.create", "StructureNode", n.id, after = mapOf("code" to n.code))
        return n
    }

    fun updateNode(id: UUID, input: NodeInput, ifMatch: String?): StructureNode {
        val n = node0(id)
        Versioning.check(n, ifMatch)
        if (input.branchId != n.branchId) throw DomainException("branch-immutable", "A structure node cannot move between branches")
        validateNode(input, n)
        n.parentId = input.parentId; n.typeId = input.typeId; n.code = input.code.trim(); n.name = input.name
        input.sortOrder?.let { n.sortOrder = it }
        return nodes.save(n)
    }

    fun deleteNode(id: UUID) {
        val n = node0(id)
        if (nodes.existsByParentIdAndDeletedAtIsNull(id)) throw ConflictException("node-has-children", "Delete or move the child nodes first")
        if (classes.existsByGradeNodeIdAndDeletedAtIsNull(id)) throw ConflictException("node-has-classes", "The node has classes")
        n.softDelete()
        audit.record("academic.node.delete", "StructureNode", id)
    }

    private fun validateNode(input: NodeInput, self: StructureNode?) {
        requireBranch(input.branchId)
        if (input.code.isBlank() || input.code.length > 32) throw DomainException("invalid-code", "code must be 1-32 characters")
        val type = nodeTypes.findById(input.typeId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("StructureNodeType", input.typeId)
        val parent = input.parentId?.let { pid -> node0(pid) }
        if (parent != null) {
            if (parent.branchId != input.branchId) throw DomainException("parent-branch", "The parent belongs to another branch")
            val parentType = nodeTypes.findById(parent.typeId).orElseThrow()
            if (type.depth <= parentType.depth) throw DomainException("invalid-depth", "A ${type.key} node cannot be placed under a ${parentType.key} node")
            // No cycles: the new parent must not be the node itself or one of its descendants.
            if (self != null) {
                var cursor: StructureNode? = parent
                while (cursor != null) {
                    if (cursor.id == self.id) throw DomainException("cycle", "A node cannot be moved under itself")
                    cursor = cursor.parentId?.let { nodes.findById(it).orElse(null) }
                }
            }
        }
        nodes.findByBranchIdAndCodeAndDeletedAtIsNull(input.branchId, input.code.trim())?.let {
            if (it.id != self?.id) throw ConflictException("duplicate-code", "Code ${input.code} is already used in this branch")
        }
    }

    fun setGradeSubjects(gradeNodeId: UUID, input: List<GradeSubjectInput>): List<GradeSubject> {
        node0(gradeNodeId)
        if (input.map { it.subjectId }.toSet().size != input.size) throw DomainException("duplicate-subject", "Each subject may appear once")
        input.forEach { i ->
            subject0(i.subjectId)
            if (i.weeklyPeriods != null && i.weeklyPeriods !in 0..60) throw DomainException("invalid-periods", "weeklyPeriods must be 0..60")
        }
        val existing = gradeSubjects.findAllByGradeNodeId(gradeNodeId).associateBy { it.subjectId }
        existing.values.filter { e -> input.none { it.subjectId == e.subjectId } }.forEach(gradeSubjects::delete)
        gradeSubjects.flush()
        val result = input.map { i ->
            existing[i.subjectId]?.also { it.weeklyPeriods = i.weeklyPeriods; it.graded = i.graded } ?: GradeSubject(gradeNodeId, i.subjectId, i.weeklyPeriods, i.graded)
        }
        audit.record("academic.grade-subjects.set", "StructureNode", gradeNodeId, after = mapOf("subjects" to input.size))
        return gradeSubjects.saveAll(result)
    }

    @Transactional(readOnly = true)
    fun gradeSubjectsOf(gradeNodeId: UUID): List<GradeSubject> = gradeSubjects.findAllByGradeNodeId(gradeNodeId)

    // ---- classes and rooms (R1.4, R1.5) ----

    @Transactional(readOnly = true)
    fun listClasses(yearId: UUID?, gradeNodeId: UUID?, branchId: UUID?): List<ClassSection> {
        val base = if (yearId != null) classes.findAllByAcademicYearIdAndDeletedAtIsNullOrderByCode(yearId) else classes.findAllByDeletedAtIsNullOrderByCode()
        val visible = DataScope.branches()
        val branchOfGrade = nodes.findAllByIdIn(base.map { it.gradeNodeId }.toSet()).associate { it.id to it.branchId }
        return base.filter { c ->
            val b = branchOfGrade[c.gradeNodeId]
            (gradeNodeId == null || c.gradeNodeId == gradeNodeId) && (branchId == null || b == branchId) && (visible == null || b in visible)
        }
    }

    @Transactional(readOnly = true)
    fun getClass(id: UUID): ClassSection = class0(id).also { c -> DataScope.requireBranch(node0(c.gradeNodeId).branchId) }

    fun createClass(input: ClassInput): ClassSection {
        validateClass(input, null)
        val c = classes.save(ClassSection(input.gradeNodeId, input.academicYearId, input.code.trim(), input.name, input.capacity, input.homeroomTeacherId, input.roomId))
        audit.record("academic.class.create", "ClassSection", c.id, after = mapOf("code" to c.code))
        return c
    }

    fun updateClass(id: UUID, input: ClassInput, ifMatch: String?): ClassSection {
        val c = class0(id)
        Versioning.check(c, ifMatch)
        if (input.academicYearId != c.academicYearId) throw DomainException("year-immutable", "A class cannot move between academic years")
        validateClass(input, c)
        c.gradeNodeId = input.gradeNodeId; c.code = input.code.trim(); c.name = input.name; c.capacity = input.capacity
        c.homeroomTeacherId = input.homeroomTeacherId; c.roomId = input.roomId
        return classes.save(c)
    }

    private fun validateClass(input: ClassInput, self: ClassSection?) {
        val grade = node0(input.gradeNodeId)
        val year = year0(input.academicYearId)
        if (grade.branchId != year.branchId) throw DomainException("branch-mismatch", "The grade and the academic year belong to different branches")
        requireBranch(grade.branchId)
        if (year.status == YearStatus.CLOSED) throw ConflictException("year-closed", "Classes of a closed year cannot change")
        if (input.code.isBlank() || input.code.length > 32) throw DomainException("invalid-code", "code must be 1-32 characters")
        if (input.capacity != null && input.capacity < 1) throw DomainException("invalid-capacity", "capacity must be at least 1")
        input.roomId?.let { r -> rooms.findById(r).orElse(null)?.takeIf { it.branchId == grade.branchId && !it.isDeleted } ?: throw NotFoundException("Room", r) }
        classes.findByAcademicYearIdAndCodeAndDeletedAtIsNull(input.academicYearId, input.code.trim())?.let {
            if (it.id != self?.id) throw ConflictException("duplicate-code", "Class code ${input.code} is already used this year")
        }
    }

    @Transactional(readOnly = true)
    fun listRooms(branchId: UUID?): List<Room> {
        val visible = DataScope.branches()
        val all = if (branchId != null) rooms.findAllByBranchIdAndDeletedAtIsNullOrderByCode(branchId) else rooms.findAllByDeletedAtIsNullOrderByCode()
        return if (visible == null) all else all.filter { it.branchId in visible }
    }

    fun createRoom(branchId: UUID, code: String, name: LocalizedText, kind: RoomKind, capacity: Int?): Room {
        requireBranch(branchId)
        if (code.isBlank()) throw DomainException("invalid-code", "code is required")
        if (capacity != null && capacity < 1) throw DomainException("invalid-capacity", "capacity must be at least 1")
        if (rooms.findAllByBranchIdAndDeletedAtIsNullOrderByCode(branchId).any { it.code == code.trim() }) {
            throw ConflictException("duplicate-code", "Room code $code is already used in this branch")
        }
        return rooms.save(Room(branchId, code.trim(), name, kind, capacity))
    }

    // ---- subjects (R1.6) ----

    @Transactional(readOnly = true)
    fun listSubjects(): List<Subject> = subjects.findAllByDeletedAtIsNullOrderByCode()

    fun createSubject(input: SubjectInput): Subject {
        val code = input.code.trim().uppercase()
        if (!Regex("^[A-Z0-9][A-Z0-9_-]{0,31}$").matches(code)) throw DomainException("invalid-code", "Subject code must be 1-32 letters, digits, - or _")
        if (subjects.findByCodeAndDeletedAtIsNull(code) != null) throw ConflictException("duplicate-code", "Subject code $code already exists")
        input.color?.let { if (!Regex("^#[0-9A-Fa-f]{6}$").matches(it)) throw DomainException("invalid-color", "color must be #RRGGBB") }
        input.language?.let { if (it !in setOf("ar", "en", "fr", "de")) throw DomainException("invalid-language", "Unsupported language $it") }
        if (input.creditHours != null && input.creditHours.signum() < 0) throw DomainException("invalid-credit", "creditHours must not be negative")
        val s = subjects.save(Subject(code, input.name, input.category, input.creditHours, input.color, input.language))
        audit.record("academic.subject.create", "Subject", s.id, after = mapOf("code" to code))
        return s
    }

    // ---- calendar ----

    @Transactional(readOnly = true)
    fun listEvents(from: LocalDate?, to: LocalDate?): List<CalendarEvent> {
        val f = from ?: LocalDate.now(clock).minusMonths(1)
        val t = to ?: f.plusMonths(12)
        if (t.isBefore(f)) throw DomainException("invalid-range", "to must not be before from")
        val visible = DataScope.branches()
        return events.findOverlapping(f, t).filter { e -> visible == null || e.branchIds.isNullOrEmpty() || e.branchIds!!.any { it in visible } }
    }

    fun createEvent(input: EventInput): CalendarEvent {
        if (input.endsOn.isBefore(input.startsOn)) throw DomainException("invalid-dates", "endsOn must not be before startsOn")
        input.academicYearId?.let(::year0)
        input.branchIds?.forEach(::requireBranch)
        val allowed = setOf("STAFF", "STUDENTS", "PARENTS")
        input.audience?.forEach { if (it !in allowed) throw DomainException("invalid-audience", "Unknown audience $it") }
        return events.save(CalendarEvent(input.academicYearId, input.kind, input.title, input.startsOn, input.endsOn, input.branchIds, input.audience))
    }

    // ---- AcademicApi ----

    @Transactional(readOnly = true)
    override fun year(id: UUID): YearInfo? = years.findById(id).orElse(null)?.takeIf { !it.isDeleted }?.toInfo()

    @Transactional(readOnly = true)
    override fun activeYear(branchId: UUID): YearInfo? = years.findByBranchIdAndStatusAndDeletedAtIsNull(branchId, YearStatus.ACTIVE)?.toInfo()

    @Transactional(readOnly = true)
    override fun classInfo(id: UUID): ClassInfo? = classes(listOf(id))[id]

    @Transactional(readOnly = true)
    override fun classes(ids: Collection<UUID>): Map<UUID, ClassInfo> {
        if (ids.isEmpty()) return emptyMap()
        val list = classes.findAllById(ids.toSet()).filter { !it.isDeleted }
        val branch = nodes.findAllByIdIn(list.map { it.gradeNodeId }.toSet()).associate { it.id to it.branchId }
        return list.associate { it.id to it.toInfo(branch.getValue(it.gradeNodeId)) }
    }

    @Transactional(readOnly = true)
    override fun classesOfYear(yearId: UUID): List<ClassInfo> {
        val list = classes.findAllByAcademicYearIdAndDeletedAtIsNullOrderByCode(yearId)
        val branch = nodes.findAllByIdIn(list.map { it.gradeNodeId }.toSet()).associate { it.id to it.branchId }
        return list.map { it.toInfo(branch.getValue(it.gradeNodeId)) }
    }

    @Transactional(readOnly = true)
    override fun classByCode(yearId: UUID, code: String): ClassInfo? =
        classes.findByAcademicYearIdAndCodeAndDeletedAtIsNull(yearId, code.trim())?.let { it.toInfo(node0(it.gradeNodeId).branchId) }

    @Transactional(readOnly = true)
    override fun subject(id: UUID): SubjectInfo? = subjects(listOf(id))[id]

    @Transactional(readOnly = true)
    override fun subjects(ids: Collection<UUID>): Map<UUID, SubjectInfo> =
        if (ids.isEmpty()) emptyMap() else subjects.findAllById(ids.toSet()).filter { !it.isDeleted }.associate { it.id to it.toInfo() }

    @Transactional(readOnly = true)
    override fun subjectByCode(code: String): SubjectInfo? = subjects.findByCodeAndDeletedAtIsNull(code.trim().uppercase())?.toInfo()

    @Transactional(readOnly = true)
    override fun homeroomClasses(teacherId: UUID): Set<UUID> {
        val list = classes.findAllByHomeroomTeacherIdAndDeletedAtIsNull(teacherId)
        val open = years.findAllById(list.map { it.academicYearId }.toSet()).filter { it.status != YearStatus.CLOSED }.map { it.id }.toSet()
        return list.filter { it.academicYearId in open }.map { it.id }.toSet()
    }

    @Transactional(readOnly = true)
    override fun rooms(ids: Collection<UUID>): Map<UUID, RoomInfo> =
        if (ids.isEmpty()) emptyMap() else rooms.findAllById(ids.toSet()).filter { !it.isDeleted }.associate { it.id to RoomInfo(it.id, it.branchId, it.code, it.name, it.capacity) }

    @Transactional(readOnly = true)
    override fun term(id: UUID): TermInfo? = terms.findById(id).orElse(null)?.takeIf { !it.isDeleted }?.toTermInfo()

    @Transactional(readOnly = true)
    override fun termsOfYear(yearId: UUID): List<TermInfo> =
        terms.findAllByAcademicYearIdOrderByOrdinal(yearId).filter { !it.isDeleted }.map { it.toTermInfo() }

    private fun Term.toTermInfo() = TermInfo(id, academicYearId, name, startsOn, endsOn)

    @Transactional(readOnly = true)
    override fun gradingPeriod(id: UUID): GradingPeriodInfo? = periods.findById(id).orElse(null)?.takeIf { !it.isDeleted }?.toPeriodInfo()

    @Transactional(readOnly = true)
    override fun gradingPeriodsOfYear(yearId: UUID): List<GradingPeriodInfo> =
        periods.findAllByAcademicYearIdAndDeletedAtIsNullOrderByStartsOn(yearId).map { it.toPeriodInfo() }

    private fun GradingPeriod.toPeriodInfo() = GradingPeriodInfo(id, academicYearId, termId, kind.name, name, startsOn, endsOn)

    @Transactional(readOnly = true)
    override fun events(branchId: UUID, from: LocalDate, to: LocalDate): List<CalendarEventInfo> =
        events.findOverlapping(from, to).filter { it.branchIds.isNullOrEmpty() || branchId in it.branchIds!! }
            .map { CalendarEventInfo(it.id, it.kind.name, it.title, it.startsOn, it.endsOn, it.branchIds) }

    @Transactional(readOnly = true)
    override fun gradeNode(id: UUID): GradeInfo? = nodes.findById(id).orElse(null)?.takeIf { !it.isDeleted }?.toGrade()

    @Transactional(readOnly = true)
    override fun gradeByCode(branchId: UUID, code: String): GradeInfo? = nodes.findByBranchIdAndCodeAndDeletedAtIsNull(branchId, code.trim())?.toGrade()

    @Transactional(readOnly = true)
    override fun weeklyPeriods(gradeNodeId: UUID, subjectId: UUID): Int? =
        gradeSubjects.findAllByGradeNodeId(gradeNodeId).firstOrNull { it.subjectId == subjectId }?.weeklyPeriods

    @Transactional(readOnly = true)
    override fun nextGrade(gradeNodeId: UUID): GradeInfo? {
        val node = gradeNode(gradeNodeId) ?: return null
        val ordered = leavesInOrder(node.branchId)
        val i = ordered.indexOfFirst { it.id == gradeNodeId }
        return if (i < 0 || i == ordered.lastIndex) null else ordered[i + 1].toGrade()
    }

    /** Leaves of the branch tree, depth-first in sort order: KG1, KG2, G1 … G12. */
    private fun leavesInOrder(branchId: UUID): List<StructureNode> {
        val all = nodes.findAllByBranchIdAndDeletedAtIsNullOrderBySortOrder(branchId)
        val children = all.groupBy { it.parentId }
        val out = mutableListOf<StructureNode>()
        fun walk(parent: UUID?) {
            children[parent].orEmpty().sortedWith(compareBy({ it.sortOrder }, { it.code })).forEach { n ->
                if (children[n.id].isNullOrEmpty()) out += n else walk(n.id)
            }
        }
        walk(null)
        return out
    }

    @Transactional(readOnly = true)
    override fun departmentScope(nodeId: UUID): app.taallam.academic.DepartmentScope {
        val root = nodes.findById(nodeId).orElse(null)?.takeIf { !it.isDeleted } ?: return app.taallam.academic.DepartmentScope(emptySet(), emptySet())
        val children = nodes.findAllByBranchIdAndDeletedAtIsNullOrderBySortOrder(root.branchId).groupBy { it.parentId }
        val under = mutableSetOf(root.id)
        val queue = ArrayDeque(listOf(root.id))
        while (queue.isNotEmpty()) children[queue.removeFirst()].orEmpty().forEach { if (under.add(it.id)) queue.addLast(it.id) }
        val subjectIds = under.flatMap { gradeSubjects.findAllByGradeNodeId(it) }.map { it.subjectId }.toSet()
        return app.taallam.academic.DepartmentScope(setOf(root.branchId), subjectIds)
    }

    override fun copyClasses(fromYearId: UUID, toYearId: UUID): Map<UUID, UUID> {
        val target = year0(toYearId)
        if (target.status == YearStatus.CLOSED) throw ConflictException("year-closed", "Cannot copy classes into a closed year")
        val existing = classes.findAllByAcademicYearIdAndDeletedAtIsNullOrderByCode(toYearId).associateBy { it.code }
        return classes.findAllByAcademicYearIdAndDeletedAtIsNullOrderByCode(fromYearId).associate { c ->
            c.id to (existing[c.code] ?: classes.save(ClassSection(c.gradeNodeId, toYearId, c.code, c.name, c.capacity, c.homeroomTeacherId, c.roomId))).id
        }
    }

    override fun switchActiveYear(closeYearId: UUID, activateYearId: UUID) {
        val from = year0(closeYearId)
        val to = year0(activateYearId)
        if (from.branchId != to.branchId) throw DomainException("branch-mismatch", "Both years must belong to the same branch")
        from.status = YearStatus.CLOSED
        years.saveAndFlush(from)
        to.status = YearStatus.ACTIVE
        years.save(to)
        audit.record("academic.year.rollover", "AcademicYear", activateYearId, before = mapOf("activeYearId" to closeYearId))
    }

    // ---- helpers ----

    private fun requireBranch(branchId: UUID) {
        if (branchId !in tenancy.branchIds()) throw NotFoundException("Branch", branchId)
        DataScope.requireBranch(branchId)
    }

    private fun year0(id: UUID) = years.findById(id).orElse(null)?.takeIf { !it.isDeleted }?.also { DataScope.requireBranch(it.branchId) }
        ?: throw NotFoundException("AcademicYear", id)

    private fun node0(id: UUID) = nodes.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("StructureNode", id)

    private fun class0(id: UUID) = classes.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("ClassSection", id)

    private fun subject0(id: UUID) = subjects.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Subject", id)

    private fun AcademicYear.toInfo() = YearInfo(id, branchId, name, startsOn, endsOn, status.name)
    private fun ClassSection.toInfo(branchId: UUID) = ClassInfo(id, code, name, gradeNodeId, academicYearId, branchId, capacity, homeroomTeacherId)
    private fun Subject.toInfo() = SubjectInfo(id, code, name, category.name)
    private fun StructureNode.toGrade() = GradeInfo(id, branchId, code, name, parentId)
}
