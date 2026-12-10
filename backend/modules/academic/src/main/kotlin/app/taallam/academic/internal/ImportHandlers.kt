package app.taallam.academic.internal

import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.platform.imports.ImportChecks
import app.taallam.platform.imports.ImportColumn
import app.taallam.platform.imports.ImportCommitted
import app.taallam.platform.imports.ImportError
import app.taallam.platform.imports.ImportHandler
import app.taallam.platform.imports.ImportRow
import app.taallam.platform.imports.ImportRowOutcome
import app.taallam.platform.imports.ImportSession
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Component
import java.math.BigDecimal
import java.util.UUID

private fun col(key: String, ar: String, en: String, required: Boolean = false, example: String = "") = ImportColumn(key, LocalizedText(ar, en), required, example)

/** CLASSES import: class sections of one academic year (option academicYearId), located by grade code. */
@Component
class ClassImportHandler(
    private val service: AcademicService,
    private val years: AcademicYearRepository,
    private val nodes: StructureNodeRepository,
    private val classes: ClassSectionRepository,
    private val rooms: RoomRepository,
    private val tenancy: TenancyApi,
) : ImportHandler {
    override val entity = "CLASSES"
    override val columns = listOf(
        col("gradeCode", "رمز الصف", "Grade code", true, "G1"),
        col("classCode", "رمز الفصل", "Class code", true, "G1-A"),
        col("nameAr", "الاسم بالعربية", "Name (Arabic)", true, "الأول أ"),
        col("nameEn", "الاسم بالإنجليزية", "Name (English)", example = "Grade 1 A"),
        col("capacity", "السعة", "Capacity", example = "30"),
        col("roomCode", "رمز القاعة", "Room code", example = "R101"),
    )

    override fun open(options: Map<String, Any?>): ImportSession {
        val yearId = (options["academicYearId"] as? String)?.let { runCatching { UUID.fromString(it) }.getOrNull() }
            ?: throw DomainException("invalid-option", "academicYearId is required to import classes")
        val year = years.findById(yearId).orElse(null)?.takeIf { !it.isDeleted } ?: throw DomainException("invalid-option", "Academic year $yearId not found")
        if (year.status == YearStatus.CLOSED) throw DomainException("year-closed", "The academic year is closed")
        app.taallam.platform.security.DataScope.requireBranch(year.branchId)
        val seen = HashSet<String>()
        return object : ImportSession {
            override fun validate(row: ImportRow): List<ImportError> {
                val errors = ImportChecks.required(row, listOf("gradeCode", "classCode", "nameAr")).toMutableList()
                row["gradeCode"]?.let { if (nodes.findByBranchIdAndCodeAndDeletedAtIsNull(year.branchId, it) == null) errors += ImportError("gradeCode", "unknown-grade", "Grade $it not found") }
                row["classCode"]?.let { c ->
                    if (!seen.add(c.uppercase())) errors += ImportError("classCode", "duplicate-in-file", "The code appears twice in the file")
                    else if (classes.findByAcademicYearIdAndCodeAndDeletedAtIsNull(yearId, c) != null) errors += ImportError("classCode", "duplicate", "Class $c exists")
                }
                row["capacity"]?.let { if (ImportChecks.parseInt(it)?.takeIf { n -> n >= 1 } == null) errors += ImportError("capacity", "invalid-number", "Capacity must be at least 1") }
                row["roomCode"]?.let { r -> if (rooms.findAllByBranchIdAndDeletedAtIsNullOrderByCode(year.branchId).none { it.code.equals(r, true) }) errors += ImportError("roomCode", "unknown-room", "Room $r not found") }
                return errors
            }

            override fun commit(row: ImportRow): ImportCommitted {
                val grade = nodes.findByBranchIdAndCodeAndDeletedAtIsNull(year.branchId, row["gradeCode"]!!)!!
                val room = row["roomCode"]?.let { r -> rooms.findAllByBranchIdAndDeletedAtIsNullOrderByCode(year.branchId).first { it.code.equals(r, true) } }
                val c = service.createClass(ClassInput(grade.id, yearId, row["classCode"]!!, LocalizedText(row["nameAr"]!!, row["nameEn"]), ImportChecks.parseInt(row["capacity"]), null, room?.id))
                return ImportCommitted(ImportRowOutcome.CREATED, c.id)
            }
        }
    }
}

/** SUBJECTS import. */
@Component
class SubjectImportHandler(private val service: AcademicService, private val subjects: SubjectRepository) : ImportHandler {
    override val entity = "SUBJECTS"
    override val columns = listOf(
        col("code", "رمز المادة", "Subject code", true, "MATH"),
        col("nameAr", "الاسم بالعربية", "Name (Arabic)", true, "الرياضيات"),
        col("nameEn", "الاسم بالإنجليزية", "Name (English)", example = "Mathematics"),
        col("category", "التصنيف", "Category", true, "أساسية / اختيارية / نشاط"),
        col("creditHours", "الساعات المعتمدة", "Credit hours"),
        col("color", "اللون", "Color", example = "#1E88E5"),
    )

    private fun category(raw: String?): SubjectCategory? = when (raw?.trim()?.uppercase()) {
        "CORE", "أساسية", "اساسية", "أساسي" -> SubjectCategory.CORE
        "ELECTIVE", "اختيارية", "اختياري" -> SubjectCategory.ELECTIVE
        "ACTIVITY", "نشاط" -> SubjectCategory.ACTIVITY
        else -> null
    }

    override fun open(options: Map<String, Any?>): ImportSession {
        val seen = HashSet<String>()
        return object : ImportSession {
            override fun validate(row: ImportRow): List<ImportError> {
                val errors = ImportChecks.required(row, listOf("code", "nameAr", "category")).toMutableList()
                row["code"]?.let { raw ->
                    val c = raw.trim().uppercase()
                    if (!Regex("^[A-Z0-9][A-Z0-9_-]{0,31}$").matches(c)) errors += ImportError("code", "invalid-code", "Use letters, digits, - or _")
                    else if (!seen.add(c)) errors += ImportError("code", "duplicate-in-file", "The code appears twice in the file")
                    else if (subjects.findByCodeAndDeletedAtIsNull(c) != null) errors += ImportError("code", "duplicate", "Subject $c exists")
                }
                row["category"]?.let { if (category(it) == null) errors += ImportError("category", "invalid-category", "Use CORE, ELECTIVE or ACTIVITY") }
                row["creditHours"]?.let { if (runCatching { BigDecimal(ImportChecks.latinDigits(it)) }.getOrNull()?.takeIf { d -> d.signum() >= 0 } == null) errors += ImportError("creditHours", "invalid-number", "Not a number") }
                row["color"]?.let { if (!Regex("^#[0-9A-Fa-f]{6}$").matches(it)) errors += ImportError("color", "invalid-color", "Use #RRGGBB") }
                return errors
            }

            override fun commit(row: ImportRow): ImportCommitted {
                val s = service.createSubject(
                    SubjectInput(row["code"]!!, LocalizedText(row["nameAr"]!!, row["nameEn"]), category(row["category"])!!, row["creditHours"]?.let { BigDecimal(ImportChecks.latinDigits(it)) }, row["color"], null),
                )
                return ImportCommitted(ImportRowOutcome.CREATED, s.id)
            }
        }
    }
}
