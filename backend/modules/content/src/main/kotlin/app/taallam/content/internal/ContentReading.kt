package app.taallam.content.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.LocalizedText
import app.taallam.people.PeopleApi
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.reporting.Dataset
import app.taallam.platform.reporting.DatasetField.Companion.codes
import app.taallam.platform.reporting.DatasetQuery
import app.taallam.platform.reporting.FieldType
import app.taallam.platform.reporting.field
import app.taallam.platform.search.SearchHit
import app.taallam.platform.search.SearchProvider
import app.taallam.platform.search.inLocale
import app.taallam.platform.security.Authz
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional

/** Teaching content in the global search. The library decides what the caller sees; titles are matched there. */
@Component
class ContentSearch(private val content: ContentService, private val academic: AcademicApi) : SearchProvider {
    override val types = setOf("CONTENT")

    override fun search(type: String, q: String, limit: Int): List<SearchHit> {
        if (!Authz.has("content:item:view")) return emptyList()
        val items = content.list(null, null, q, null, limit).items
        val subjects = academic.subjects(items.map { it.subjectId }.toSet())
        val locale = TaallamContext.require().locale
        return items.map { SearchHit("CONTENT", it.id, it.title.inLocale(locale), subjects[it.subjectId]?.name?.inLocale(locale), "/library?item=${it.id}", 0.5) }
    }
}

/** Homework handed in and still missing: one row per student each homework was set for. */
@Component
class HomeworkDataset(
    private val homework: HomeworkService,
    private val people: PeopleApi,
    private val academic: AcademicApi,
    private val access: ContentAccess,
) : Dataset {
    override val key = "homework"
    override val label = LocalizedText("الواجبات والتسليمات", "Homework and submissions")
    override val permission = "homework:submission:view"
    override val dateField = "dueOn"
    override val defaultDays = 90L
    override val fields = listOf(
        field("homework", "الواجب", "Homework"), field("subject", "المادة", "Subject"), field("teacher", "المعلم", "Teacher"), field("class", "الفصل", "Class"),
        field("dueOn", "موعد التسليم", "Due on", FieldType.DATE), field("studentCode", "كود الطالب", "Student code"), field("student", "الطالب", "Student"),
        field("status", "حالة التسليم", "Submission", FieldType.ENUM, codes(
            Triple("MISSING", "لم يُسلَّم", "Missing"), Triple("SUBMITTED", "سُلِّم", "Handed in"), Triple("LATE", "سُلِّم متأخرًا", "Handed in late"),
            Triple("GRADED", "مُصحَّح", "Graded"), Triple("RETURNED", "أُعيد للتعديل", "Returned"))),
        field("submittedOn", "تاريخ التسليم", "Handed in on", FieldType.DATE), field("marks", "الدرجة", "Marks", FieldType.NUMBER), field("maxMarks", "من", "Out of", FieldType.NUMBER),
        field("percent", "النسبة", "Percent", FieldType.PERCENT), field("missing", "غير مُسلَّم", "Missing count", FieldType.NUMBER),
    )

    @Transactional(readOnly = true)
    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val zone = access.zone()
        val list = homework.targetsForReport(query.from.atStartOfDay(zone).toInstant(), query.to.plusDays(1).atStartOfDay(zone).toInstant(), query.maxRows + 1)
        val students = people.studentSummaries(list.map { it.studentId }.distinct()).associateBy { it.id }
        val staff = people.staff(list.map { it.homework.teacherId }.toSet())
        val classes = academic.classes(list.mapNotNull { it.homework.classSectionId }.toSet())
        val subjects = academic.subjects(list.map { it.homework.subjectId }.toSet())
        return list.map { (h, student, s) ->
            mapOf(
                "homework" to h.title, "subject" to subjects[h.subjectId]?.name, "teacher" to staff[h.teacherId]?.fullName, "class" to classes[h.classSectionId]?.name,
                "dueOn" to h.dueAt.atZone(zone).toLocalDate(), "studentCode" to students[student]?.studentCode, "student" to students[student]?.fullName,
                "status" to when { s == null -> "MISSING"; s.status == SubmissionStatus.GRADED -> "GRADED"; s.status == SubmissionStatus.RETURNED -> "RETURNED"; s.late -> "LATE"; else -> "SUBMITTED" },
                "submittedOn" to s?.submittedAt?.atZone(zone)?.toLocalDate(), "marks" to s?.marks, "maxMarks" to h.maxMarks,
                "percent" to s?.marks?.let { it.multiply(java.math.BigDecimal(100)).divide(h.maxMarks, 2, java.math.RoundingMode.HALF_UP) }, "missing" to if (s == null) 1 else 0,
            )
        }
    }
}
