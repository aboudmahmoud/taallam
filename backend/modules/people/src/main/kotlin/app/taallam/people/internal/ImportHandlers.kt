package app.taallam.people.internal

import app.taallam.academic.AcademicApi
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
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.BranchInfo
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Component
import java.time.Clock
import java.time.LocalDate
import java.util.UUID

private fun col(key: String, ar: String, en: String, required: Boolean = false, example: String = "") = ImportColumn(key, LocalizedText(ar, en), required, example)

/** Reads the optional branchId import option: the branch rows without a branchCode go to. */
internal fun branchOption(options: Map<String, Any?>): UUID? =
    (options["branchId"] as? String)?.let { runCatching { UUID.fromString(it) }.getOrElse { throw DomainException("invalid-option", "branchId is not a valid id") } }

/** Resolves the branch of a row: the branchCode column, else the branch chosen for the import, else the tenant's only branch. */
internal class BranchResolver(private val branches: List<BranchInfo>, private val defaultBranchId: UUID? = null) {
    fun resolve(row: ImportRow, errors: MutableList<ImportError>): BranchInfo? {
        val code = row["branchCode"]
        val b = when {
            code != null -> branches.firstOrNull { it.code.equals(code, true) } ?: run {
                errors += ImportError("branchCode", "unknown-branch", "Unknown branch $code"); null
            }
            defaultBranchId != null -> branches.firstOrNull { it.id == defaultBranchId } ?: run {
                errors += ImportError("branchCode", "unknown-branch", "The selected branch does not exist"); null
            }
            branches.size == 1 -> branches.single()
            else -> { errors += ImportError("branchCode", "required", "branchCode is required when the institution has several branches"); null }
        }
        if (b != null && DataScope.branches()?.contains(b.id) == false) {
            errors += ImportError("branchCode", "branch-out-of-scope", "You cannot import into branch ${b.code}"); return null
        }
        return b
    }
}

internal object Parse {
    fun gender(raw: String?): Gender? = when (raw?.trim()?.lowercase()) {
        "m", "male", "ذكر", "ولد" -> Gender.MALE
        "f", "female", "أنثى", "انثى", "بنت" -> Gender.FEMALE
        else -> null
    }

    fun relation(raw: String?): Relation? {
        val s = raw?.trim() ?: return null
        runCatching { return Relation.valueOf(s.uppercase().replace(' ', '_')) }
        return when (s) {
            "أب", "الأب", "اب", "والد" -> Relation.FATHER
            "أم", "الأم", "ام", "والدة" -> Relation.MOTHER
            "جد", "جدة" -> Relation.GRANDPARENT
            "أخ", "أخت", "اخ", "اخت" -> Relation.SIBLING
            "عم", "خال" -> Relation.UNCLE
            "عمة", "خالة" -> Relation.AUNT
            "وصي", "ولي أمر" -> Relation.LEGAL_GUARDIAN
            "أخرى", "اخرى", "آخر" -> Relation.OTHER
            else -> null
        }
    }
}

/** STUDENTS import (AT-2.2): validates every row, de-duplicates guardians by phone, optionally enrolls by class code. */
@Component
class StudentImportHandler(
    private val students: StudentRepository,
    private val service: StudentService,
    private val nids: NationalIds,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
    private val clock: Clock,
) : ImportHandler {
    override val entity = "STUDENTS"
    override val columns = listOf(
        col("branchCode", "رمز الفرع", "Branch code", example = "MAIN"),
        col("studentCode", "كود الطالب", "Student code", example = "26MAIN00001"),
        col("fullNameAr", "الاسم بالعربية", "Name (Arabic)", true, "أحمد محمد علي"),
        col("fullNameEn", "الاسم بالإنجليزية", "Name (English)", example = "Ahmed Mohamed Ali"),
        col("birthDate", "تاريخ الميلاد", "Birth date", true, "2015-03-21"),
        col("gender", "النوع", "Gender", true, "ذكر / أنثى"),
        col("nationalId", "الرقم القومي", "National ID", example = "31503210100011"),
        col("nationality", "الجنسية", "Nationality", example = "EG"),
        col("religion", "الديانة", "Religion"),
        col("address", "العنوان", "Address"),
        col("classCode", "رمز الفصل", "Class code", example = "G1-A"),
        col("guardianName", "اسم ولي الأمر", "Guardian name", example = "محمد علي"),
        col("guardianPhone", "هاتف ولي الأمر", "Guardian phone", example = "01012345678"),
        col("guardianRelation", "صلة القرابة", "Relation", example = "أب"),
        col("guardianEmail", "بريد ولي الأمر", "Guardian email"),
    )

    override fun open(options: Map<String, Any?>): ImportSession {
        val yearId = (options["academicYearId"] as? String)?.let { runCatching { UUID.fromString(it) }.getOrElse { throw DomainException("invalid-option", "academicYearId is not a valid id") } }
        yearId?.let { academic.year(it) ?: throw DomainException("invalid-option", "Academic year $it not found") }
        return Session(yearId, BranchResolver(tenancy.branches(), branchOption(options)))
    }

    private inner class Session(private val yearId: UUID?, private val branches: BranchResolver) : ImportSession {
        private val seenCodes = HashSet<String>()
        private val seenNids = HashSet<String>()

        override fun validate(row: ImportRow): List<ImportError> {
            val errors = ImportChecks.required(row, listOf("fullNameAr", "birthDate", "gender")).toMutableList()
            val branch = branches.resolve(row, errors)
            row["birthDate"]?.let { raw ->
                val d = ImportChecks.parseDate(raw)
                val today = LocalDate.now(clock)
                if (d == null) errors += ImportError("birthDate", "invalid-date", "Use YYYY-MM-DD or DD/MM/YYYY")
                else if (d.isAfter(today) || d.isBefore(today.minusYears(80))) errors += ImportError("birthDate", "implausible-date", "Birth date is not plausible")
            }
            row["gender"]?.let { if (Parse.gender(it) == null) errors += ImportError("gender", "invalid-gender", "Use ذكر/أنثى or M/F") }
            row["nationalId"]?.let { raw ->
                val nid = runCatching { nids.normalize(raw) }.getOrElse { errors += ImportError("nationalId", "invalid-national-id", it.message ?: "Invalid national ID"); null }
                if (nid != null) {
                    if (!seenNids.add(nid)) errors += ImportError("nationalId", "duplicate-in-file", "The national ID appears twice in the file")
                    else if (students.findByNationalIdHashAndDeletedAtIsNull(nids.hash(nid)) != null) errors += ImportError("nationalId", "duplicate", "A student with this national ID exists")
                }
            }
            row["studentCode"]?.let { code ->
                if (!Regex("^[A-Za-z0-9-]{3,32}$").matches(code)) errors += ImportError("studentCode", "invalid-code", "3-32 letters, digits or dashes")
                else if (!seenCodes.add(code.uppercase())) errors += ImportError("studentCode", "duplicate-in-file", "The code appears twice in the file")
                else if (students.findByStudentCode(code) != null) errors += ImportError("studentCode", "duplicate", "Student code $code exists")
            }
            if (row["classCode"] != null && branch != null) {
                val year = yearFor(branch.id)
                if (year == null) errors += ImportError("classCode", "no-year", "Choose an academic year or activate one for the branch")
                else {
                    val c = academic.classByCode(year, row["classCode"]!!)
                    if (c == null) errors += ImportError("classCode", "unknown-class", "Class ${row["classCode"]} not found in the academic year")
                    else if (c.branchId != branch.id) errors += ImportError("classCode", "branch-mismatch", "The class belongs to another branch")
                }
            }
            val phone = row["guardianPhone"]
            if (phone != null && ImportChecks.normalizePhone(phone) == null) errors += ImportError("guardianPhone", "invalid-phone", "Not a valid mobile number")
            if (phone != null && row["guardianName"].isNullOrBlank()) errors += ImportError("guardianName", "required", "Guardian name is required with a phone")
            if (phone == null && row["guardianName"] != null) errors += ImportError("guardianPhone", "required", "Guardian phone is required with a name")
            row["guardianRelation"]?.let { if (Parse.relation(it) == null) errors += ImportError("guardianRelation", "invalid-relation", "Unknown relation $it") }
            return errors
        }

        override fun commit(row: ImportRow): ImportCommitted {
            val branch = branches.resolve(row, mutableListOf()) ?: throw DomainException("unknown-branch", "Branch not found")
            val s = service.newStudent(
                StudentInput(
                    branch.id, LocalizedText(row["fullNameAr"]!!, row["fullNameEn"]), ImportChecks.parseDate(row["birthDate"])!!, Parse.gender(row["gender"])!!,
                    row["nationalId"], row["nationality"], row["religion"], null, row["address"],
                ),
                row["studentCode"],
            )
            row["guardianPhone"]?.let { phone ->
                service.link(
                    s.id,
                    LinkInput(null, GuardianInput(LocalizedText(row["guardianName"]!!), phone, row["guardianEmail"], null, null), Parse.relation(row["guardianRelation"]) ?: Relation.OTHER, true, true, true, true),
                )
            }
            row["classCode"]?.let { code ->
                val year = academic.year(yearFor(branch.id)!!)!!
                val c = academic.classByCode(year.id, code)!!
                val today = LocalDate.now(clock)
                service.enroll(s.id, year.id, c.id, if (today.isBefore(year.startsOn) || today.isAfter(year.endsOn)) year.startsOn else today)
            }
            return ImportCommitted(ImportRowOutcome.CREATED, s.id)
        }

        private fun yearFor(branchId: UUID): UUID? = yearId ?: academic.activeYear(branchId)?.id
    }
}

/** GUARDIANS import: creates guardians (de-duplicated by phone) and optionally links them to a student by code. */
@Component
class GuardianImportHandler(
    private val guardians: GuardianRepository,
    private val students: StudentRepository,
    private val service: StudentService,
) : ImportHandler {
    override val entity = "GUARDIANS"
    override val columns = listOf(
        col("fullNameAr", "الاسم بالعربية", "Name (Arabic)", true, "محمد علي"),
        col("fullNameEn", "الاسم بالإنجليزية", "Name (English)"),
        col("phone", "الهاتف", "Phone", true, "01012345678"),
        col("email", "البريد الإلكتروني", "Email"),
        col("occupation", "المهنة", "Occupation"),
        col("studentCode", "كود الطالب", "Student code"),
        col("relation", "صلة القرابة", "Relation", example = "أم"),
    )

    override fun open(options: Map<String, Any?>): ImportSession = object : ImportSession {
        override fun validate(row: ImportRow): List<ImportError> {
            val errors = ImportChecks.required(row, listOf("fullNameAr", "phone")).toMutableList()
            row["phone"]?.let { if (ImportChecks.normalizePhone(it) == null) errors += ImportError("phone", "invalid-phone", "Not a valid mobile number") }
            row["email"]?.let { if (!Regex("^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$").matches(it)) errors += ImportError("email", "invalid-email", "Invalid email") }
            row["studentCode"]?.let { if (students.findByStudentCode(it) == null) errors += ImportError("studentCode", "unknown-student", "Student $it not found") }
            if (row["studentCode"] != null && Parse.relation(row["relation"]) == null) errors += ImportError("relation", "invalid-relation", "A valid relation is required with a student code")
            return errors
        }

        override fun commit(row: ImportRow): ImportCommitted {
            val existed = guardians.findByPhoneAndDeletedAtIsNull(ImportChecks.normalizePhone(row["phone"])!!) != null
            val input = GuardianInput(LocalizedText(row["fullNameAr"]!!, row["fullNameEn"]), row["phone"]!!, row["email"], null, row["occupation"])
            val g = service.findOrCreateGuardian(input)
            row["studentCode"]?.let { code ->
                val s = students.findByStudentCode(code) ?: throw DomainException("unknown-student", "Student $code not found")
                service.link(s.id, LinkInput(g.id, null, Parse.relation(row["relation"])!!, null, null, null, true))
            }
            return ImportCommitted(if (existed) ImportRowOutcome.UPDATED else ImportRowOutcome.CREATED, g.id)
        }
    }
}

/** STAFF import: profile plus teachable subjects given as comma-separated subject codes. */
@Component
class StaffImportHandler(
    private val staff: StaffRepository,
    private val service: StaffService,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
) : ImportHandler {
    override val entity = "STAFF"
    override val columns = listOf(
        col("branchCode", "رمز الفرع", "Branch code", example = "MAIN"),
        col("staffCode", "كود الموظف", "Staff code"),
        col("fullNameAr", "الاسم بالعربية", "Name (Arabic)", true, "سارة أحمد"),
        col("fullNameEn", "الاسم بالإنجليزية", "Name (English)"),
        col("jobTitle", "الوظيفة", "Job title", true, "معلم رياضيات"),
        col("phone", "الهاتف", "Phone", example = "01112345678"),
        col("email", "البريد الإلكتروني", "Email"),
        col("maxWeeklyPeriods", "أقصى حصص أسبوعية", "Max weekly periods", example = "24"),
        col("subjectCodes", "أكواد المواد", "Subject codes", example = "MATH,SCI"),
    )

    override fun open(options: Map<String, Any?>): ImportSession {
        val branches = BranchResolver(tenancy.branches(), branchOption(options))
        val seenPhones = HashSet<String>()
        val seenCodes = HashSet<String>()
        return object : ImportSession {
            override fun validate(row: ImportRow): List<ImportError> {
                val errors = ImportChecks.required(row, listOf("fullNameAr", "jobTitle")).toMutableList()
                branches.resolve(row, errors)
                row["phone"]?.let { raw ->
                    val p = ImportChecks.normalizePhone(raw)
                    if (p == null) errors += ImportError("phone", "invalid-phone", "Not a valid mobile number")
                    else if (!seenPhones.add(p)) errors += ImportError("phone", "duplicate-in-file", "The phone appears twice in the file")
                    else if (staff.findByPhoneAndDeletedAtIsNull(p) != null) errors += ImportError("phone", "duplicate", "A staff member with this phone exists")
                }
                row["staffCode"]?.let { c ->
                    if (!seenCodes.add(c.uppercase())) errors += ImportError("staffCode", "duplicate-in-file", "The code appears twice in the file")
                    else if (staff.findByStaffCode(c) != null) errors += ImportError("staffCode", "duplicate", "Staff code $c exists")
                }
                row["maxWeeklyPeriods"]?.let { if (ImportChecks.parseInt(it)?.takeIf { n -> n in 0..60 } == null) errors += ImportError("maxWeeklyPeriods", "invalid-number", "Use a number 0-60") }
                subjectCodes(row).forEach { if (academic.subjectByCode(it) == null) errors += ImportError("subjectCodes", "unknown-subject", "Unknown subject $it") }
                return errors
            }

            override fun commit(row: ImportRow): ImportCommitted {
                val branch = branches.resolve(row, mutableListOf()) ?: throw DomainException("unknown-branch", "Branch not found")
                val d = service.create(
                    StaffInput(
                        branch.id, LocalizedText(row["fullNameAr"]!!, row["fullNameEn"]), row["phone"], row["email"], row["jobTitle"]!!,
                        ImportChecks.parseInt(row["maxWeeklyPeriods"]), subjectCodes(row).map { academic.subjectByCode(it)!!.id to null }, null,
                    ),
                    row["staffCode"],
                )
                return ImportCommitted(ImportRowOutcome.CREATED, d.staff.id)
            }
        }
    }

    private fun subjectCodes(row: ImportRow) = row["subjectCodes"]?.split(',', '،', ';')?.map { it.trim().uppercase() }?.filter { it.isNotEmpty() }.orEmpty()
}
