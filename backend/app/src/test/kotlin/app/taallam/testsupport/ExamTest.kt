package app.taallam.testsupport

import tools.jackson.databind.JsonNode
import java.time.LocalDate

/** A school with a math teacher, 20 approved Arabic math questions of all common types, and an approved 3-variant exam. */
data class ExamSetup(
    val s: School,
    val ownerToken: String,
    val teacherToken: String,
    val teacherId: String,
    val questionIds: List<String>,
    val exam: JsonNode,
    val students: List<String>,
)

abstract class ExamTest : SchoolTest() {
    private fun text(s: String) = mapOf("type" to "doc", "content" to listOf(paragraph(s)))

    /** `$…$` becomes an inline equation, as the editor stores it. */
    protected fun paragraph(s: String): Map<String, Any?> {
        val parts = ArrayList<Map<String, Any?>>()
        var rest = s
        while (true) {
            val a = rest.indexOf('$')
            val b = if (a >= 0) rest.indexOf('$', a + 1) else -1
            if (a < 0 || b < 0) { if (rest.isNotEmpty()) parts += mapOf("type" to "text", "text" to rest); break }
            if (a > 0) parts += mapOf("type" to "text", "text" to rest.substring(0, a))
            parts += mapOf("type" to "mathInline", "attrs" to mapOf("latex" to rest.substring(a + 1, b)))
            rest = rest.substring(b + 1)
        }
        return mapOf("type" to "paragraph", "content" to parts)
    }

    protected fun doc(s: String) = text(s)

    /** The 20 questions; markers QnS / QnE (start and last line) let the PDF test find each question's pages. */
    protected fun questionBodies(math: String): List<Map<String, Any?>> {
        val list = ArrayList<Map<String, Any?>>()
        for (i in 1..12) list += mapOf(
            "subjectId" to math, "type" to "SINGLE_CHOICE", "difficulty" to (i % 5) + 1, "defaultMarks" to 1,
            "stem" to doc("Q${i}S احسب ناتج \$$i + ${i * 2}\$ ثم اختر الإجابة الصحيحة من بين الاختيارات التالية"),
            "options" to listOf(
                mapOf("body" to doc("${i * 3}"), "correct" to true),
                mapOf("body" to doc("${i * 3 + 1}")),
                mapOf("body" to doc("${i * 3 - 1}")),
                mapOf("body" to doc("Q${i}E لا شيء مما سبق"), "fixed" to true),
            ),
        )
        for (i in 13..14) list += mapOf(
            "subjectId" to math, "type" to "MULTIPLE_CHOICE", "difficulty" to 3, "defaultMarks" to 2,
            "stem" to doc("Q${i}S اختر كل الأعداد الزوجية"),
            "options" to listOf(mapOf("body" to doc("2"), "correct" to true), mapOf("body" to doc("3")), mapOf("body" to doc("8"), "correct" to true), mapOf("body" to doc("Q${i}E 9"))),
        )
        for (i in 15..16) list += mapOf(
            "subjectId" to math, "type" to "TRUE_FALSE", "difficulty" to 1, "defaultMarks" to 1,
            "stem" to doc("Q${i}S العدد ${if (i == 15) 7 else 9} عدد أولي Q${i}E"), "answerSpec" to mapOf("value" to (i == 15)),
        )
        list += mapOf(
            "subjectId" to math, "type" to "MATCHING", "difficulty" to 2, "defaultMarks" to 3,
            "stem" to doc("Q17S صل كل عملية بناتجها"),
            "answerSpec" to mapOf("pairs" to listOf(mapOf("left" to "2 × 3", "right" to "6"), mapOf("left" to "4 × 2", "right" to "8"), mapOf("left" to "Q17E 5 × 1", "right" to "5"))),
        )
        list += mapOf(
            "subjectId" to math, "type" to "ORDERING", "difficulty" to 2, "defaultMarks" to 2,
            "stem" to doc("Q18S رتب الأعداد تصاعديًا"), "answerSpec" to mapOf("items" to listOf("1", "4", "Q18E 9")),
        )
        list += mapOf(
            "subjectId" to math, "type" to "NUMERIC", "difficulty" to 4, "defaultMarks" to 2,
            "stem" to doc("Q19S أوجد قيمة \$x\$ إذا كان \$2x + 3 = 11\$ Q19E"), "answerSpec" to mapOf("value" to 4, "tolerance" to 0),
        )
        list += mapOf(
            "subjectId" to math, "type" to "ESSAY", "difficulty" to 5, "defaultMarks" to 4,
            "stem" to doc("Q20S اشرح خطوات جمع كسرين \$\\frac{1}{2} + \\frac{1}{3}\$ Q20E"),
            "rubric" to mapOf("criteria" to listOf(mapOf("title" to "توحيد المقامات", "marks" to 2), mapOf("title" to "الناتج الصحيح", "marks" to 2))),
        )
        return list
    }

    protected fun examSetup(code: String, base: Int, students: Int = 0, approve: Boolean = true, mode: String = "PAPER"): ExamSetup {
        provision(code, "+20100000$base")
        val (owner, _) = loginOtp(code, "+20100000$base")
        val today = LocalDate.now()
        val s = setupSchool(owner, yearStart = today.minusDays(30), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val teacher = createStaff(s, "المعلمة سارة", "+2010${base}0009", listOf("MATH"))
        call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to s.yearId, "teacherId" to teacher, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes["G1-A"], "validFrom" to today.minusDays(30)),
            owner,
        ).expect(201)
        val userId = call("GET", "/api/v1/staff/$teacher", token = owner).expect(200).get("userId").asString()
        grantRole(owner, userId, "teacher", "ASSIGNMENTS", teacher)
        val (teacherToken, _) = loginOtp(code, "+2010${base}0009")

        val pupils = (1..students).map { i ->
            createStudent(s, listOf("أحمد", "مريم", "يوسف", "سلمى", "عمر", "ليلى", "خالد", "نور")[i % 8] + " " + listOf("محمود", "حسن", "علي", "إبراهيم")[i % 4] + " $i").also {
                enroll(s, it, if (i % 2 == 0) "G1-A" else "G1-B", today.minusDays(20))
            }
        }

        val math = s.subjects.getValue("MATH")
        val ids = questionBodies(math).map { call("POST", "/api/v1/questions", it, teacherToken).expect(201).get("id").asString() }
        ids.forEach { id ->
            val q = call("GET", "/api/v1/questions/$id", token = owner).expect(200)
            call("POST", "/api/v1/questions/$id/review", mapOf("action" to "APPROVE"), owner, mapOf("If-Match" to "\"${q.get("version").asLong()}\"")).expect(200)
        }
        var exam = call(
            "POST", "/api/v1/exams",
            mapOf(
                "title" to mapOf("ar" to "امتحان الرياضيات — الشهر الأول"), "subjectId" to math, "gradeNodeId" to s.grades["G1"], "academicYearId" to s.yearId,
                "durationMin" to 60, "variantCount" to 3, "mode" to mode, "heldOn" to today.plusDays(7), "instructions" to doc("أجب عن جميع الأسئلة. لا يُسمح باستخدام الآلة الحاسبة."),
            ),
            teacherToken,
        ).expect(201)
        val sections = listOf(
            mapOf("title" to mapOf("ar" to "السؤال الأول: اختر الإجابة الصحيحة"), "questions" to ids.take(14).map { mapOf("questionId" to it) }),
            mapOf("title" to mapOf("ar" to "السؤال الثاني: أجب عما يلي"), "questions" to ids.drop(14).map { mapOf("questionId" to it) }),
        )
        exam = call("PUT", "/api/v1/exams/${exam.get("id").asString()}/structure", mapOf("sections" to sections), teacherToken, ifMatch(exam)).expect(200)
        if (approve) {
            exam = call("POST", "/api/v1/exams/${exam.get("id").asString()}/review", mapOf("action" to "SUBMIT"), teacherToken, ifMatch(exam)).expect(200)
            exam = call("POST", "/api/v1/exams/${exam.get("id").asString()}/review", mapOf("action" to "APPROVE"), owner, ifMatch(exam)).expect(200)
        }
        return ExamSetup(s, owner, teacherToken, teacher, ids, exam, pupils)
    }

    protected fun ifMatch(node: JsonNode) = mapOf("If-Match" to "\"${node.get("version").asLong()}\"")
}
