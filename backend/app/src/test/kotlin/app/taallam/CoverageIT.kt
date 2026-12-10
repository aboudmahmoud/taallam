package app.taallam

import app.taallam.testsupport.School
import app.taallam.testsupport.SchoolTest
import org.apache.poi.xssf.usermodel.XSSFWorkbook
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import tools.jackson.databind.JsonNode
import java.io.ByteArrayOutputStream
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.time.temporal.TemporalAdjusters
import java.util.UUID

/**
 * AT-5.1: a plan of 12 lessons over 6 weeks; by week 3 (6 planned) only 4 taught → BEHIND; after 6 taught → ON_TRACK.
 * Also: offline mark-taught replay, lessons in use cannot be removed, teachers see only their classes, SYLLABUS import.
 */
class CoverageIT : SchoolTest() {
    private data class Setup(val s: School, val teacherToken: String, val teacherId: String, val syllabus: JsonNode)

    private fun setup(code: String, base: Int): Setup {
        provision(code, "+20100000$base")
        val (token, _) = loginOtp(code, "+20100000$base")
        val today = LocalDate.now()
        val s = setupSchool(token, yearStart = today.minusDays(60), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val teacher = createStaff(s, "المعلم أحمد", "+2010${base}0009", listOf("MATH"))
        call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to s.yearId, "teacherId" to teacher, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes["G1-A"], "validFrom" to today.minusDays(60)),
            token,
        ).expect(201)
        val userId = call("GET", "/api/v1/staff/$teacher", token = token).expect(200).get("userId").asString()
        grantRole(token, userId, "teacher", "ASSIGNMENTS", teacher)
        val (teacherToken, _) = loginOtp(code, "+2010${base}0009")

        val units = (1..2).map { u ->
            mapOf(
                "code" to "U$u", "title" to mapOf("ar" to "الوحدة $u"),
                "lessons" to (1..6).map { l ->
                    mapOf(
                        "code" to "U$u-L$l", "title" to mapOf("ar" to "الدرس $l"), "plannedPeriods" to 2,
                        "objectives" to listOf(mapOf("code" to "O1", "text" to mapOf("ar" to "هدف الدرس $l"), "bloomLevel" to "UNDERSTAND")),
                    )
                },
            )
        }
        val syllabus = call(
            "POST", "/api/v1/syllabi",
            mapOf("subjectId" to s.subjects["MATH"], "gradeNodeId" to s.grades["G1"], "academicYearId" to s.yearId, "units" to units),
            token,
        ).expect(201)
        return Setup(s, teacherToken, teacher, syllabus)
    }

    private fun lessonIds(syllabus: JsonNode) = syllabus.get("units").values().flatMap { u -> u.get("lessons").values().map { it.get("id").asString() } }

    @Test
    fun `coverage is behind at week three with four of six taught and on track after six`() {
        val c = setup("cov-alpha", 8101)
        val lessons = lessonIds(c.syllabus)
        assertThat(lessons).hasSize(12)
        assertThat(c.syllabus.get("units").get(0).get("lessons").get(0).get("objectives").get(0).get("bloomLevel").asString()).isEqualTo("UNDERSTAND")

        // Week 1 starts on the Monday at least 14 days ago, so week 3 has already begun today.
        val week1 = LocalDate.now().minusDays(14).with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
        val items = lessons.mapIndexed { i, id -> mapOf("lessonId" to id, "weekStart" to week1.plusWeeks((i / 2).toLong()), "ordinal" to i % 2 + 1) }
        val plan = call(
            "POST", "/api/v1/teaching-plans",
            mapOf("syllabusId" to c.syllabus.get("id").asString(), "classSectionId" to c.s.classes["G1-A"], "termId" to c.s.termIds[0], "items" to items),
            c.teacherToken,
        ).expect(201)
        val planId = plan.get("id").asString()
        assertThat(plan.get("items").values()).hasSize(12)

        val asOf = week1.plusWeeks(2).plusDays(2)
        fun teach(i: Int, on: LocalDate) =
            call("POST", "/api/v1/teaching-plans/$planId/deliveries", mapOf("lessonId" to lessons[i], "taughtOn" to on, "periodNo" to 1), c.teacherToken, mapOf("Idempotency-Key" to "teach-$i")).expect(201)
        (0 until 4).forEach { teach(it, week1.plusDays(it.toLong())) }
        // A retry with the same key does not record the lesson twice.
        teach(3, week1.plusDays(3))
        assertThat(call("GET", "/api/v1/teaching-plans/$planId/deliveries", token = c.teacherToken).expect(200).values()).hasSize(4)

        fun coverage(): JsonNode = call("GET", "/api/v1/coverage?classId=${c.s.classes["G1-A"]}&asOf=$asOf", token = c.s.token).expect(200).values().single()
        val behind = coverage()
        assertThat(behind.get("plannedToDate").asInt()).isEqualTo(6)
        assertThat(behind.get("taughtToDate").asInt()).isEqualTo(4)
        assertThat(behind.get("totalLessons").asInt()).isEqualTo(12)
        assertThat(behind.get("weeksDelta").decimalValue()).isEqualByComparingTo("-1.0")
        assertThat(behind.get("status").asString()).isEqualTo("BEHIND")
        assertThat(behind.get("teacherId").asString()).isEqualTo(c.teacherId)

        // Lesson 5 taught offline; the phone replays the op after a lost response.
        val op = mapOf(
            "opId" to UUID.randomUUID().toString(), "type" to "curriculum.mark-taught", "createdAt" to Instant.now(),
            "payload" to mapOf("planId" to planId, "lessonId" to lessons[4], "taughtOn" to week1.plusDays(7)),
        )
        assertThat(call("POST", "/api/v1/sync/ops", listOf(op), c.teacherToken).expect(200).values().single().get("status").asString()).isEqualTo("APPLIED")
        assertThat(call("POST", "/api/v1/sync/ops", listOf(op), c.teacherToken).expect(200).values().single().get("status").asString()).isEqualTo("DUPLICATE")
        teach(5, week1.plusDays(8))

        val onTrack = coverage()
        assertThat(onTrack.get("taughtToDate").asInt()).isEqualTo(6)
        assertThat(onTrack.get("weeksDelta").decimalValue()).isEqualByComparingTo("0.0")
        assertThat(onTrack.get("status").asString()).isEqualTo("ON_TRACK")

        // A wider tolerance and a teacher filter behave.
        call("PUT", "/api/v1/curriculum/settings", mapOf("coverageToleranceWeeks" to 2.0), c.s.token).expect(200)
        assertThat(call("GET", "/api/v1/coverage?teacherId=${UUID.randomUUID()}&asOf=$asOf", token = c.s.token).expect(200).values()).isEmpty()

        // Taught lessons cannot be removed from the syllabus.
        val trimmed = c.syllabus.get("units").values().map { u ->
            mapOf("id" to u.get("id").asString(), "code" to u.get("code").asString(), "title" to u.get("title"), "lessons" to u.get("lessons").values().drop(1).map { l ->
                mapOf("id" to l.get("id").asString(), "code" to l.get("code").asString(), "title" to l.get("title"))
            })
        }
        val refused = call(
            "PUT", "/api/v1/syllabi/${c.syllabus.get("id").asString()}", mapOf("subjectId" to c.s.subjects["MATH"], "gradeNodeId" to c.s.grades["G1"], "academicYearId" to c.s.yearId, "units" to trimmed),
            c.s.token, mapOf("If-Match" to "\"${c.syllabus.get("version").asLong()}\""),
        )
        assertThat(refused.status).isEqualTo(409)
        assertThat(refused.body!!.get("code").asString()).isEqualTo("lesson-in-use")
    }

    @Test
    fun `teachers cannot plan or mark for classes they do not teach`() {
        val c = setup("cov-beta", 8102)
        val lessons = lessonIds(c.syllabus)
        val week1 = LocalDate.now().with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
        val other = call(
            "POST", "/api/v1/teaching-plans",
            mapOf("syllabusId" to c.syllabus.get("id").asString(), "classSectionId" to c.s.classes["G1-B"], "termId" to c.s.termIds[0], "items" to listOf(mapOf("lessonId" to lessons[0], "weekStart" to week1))),
            c.teacherToken,
        )
        assertThat(other.status).isEqualTo(404)
        // The office plans G1-B; the teacher neither sees nor marks it.
        val plan = call(
            "POST", "/api/v1/teaching-plans",
            mapOf("syllabusId" to c.syllabus.get("id").asString(), "classSectionId" to c.s.classes["G1-B"], "termId" to c.s.termIds[0], "items" to listOf(mapOf("lessonId" to lessons[0], "weekStart" to week1))),
            c.s.token,
        ).expect(201)
        assertThat(call("GET", "/api/v1/teaching-plans", token = c.teacherToken).expect(200).values()).isEmpty()
        assertThat(call("POST", "/api/v1/teaching-plans/${plan.get("id").asString()}/deliveries", mapOf("lessonId" to lessons[0], "taughtOn" to LocalDate.now()), c.teacherToken).status).isEqualTo(404)
        // Future dates are refused.
        val mine = call(
            "POST", "/api/v1/teaching-plans",
            mapOf("syllabusId" to c.syllabus.get("id").asString(), "classSectionId" to c.s.classes["G1-A"], "termId" to c.s.termIds[0], "items" to listOf(mapOf("lessonId" to lessons[0], "weekStart" to week1))),
            c.teacherToken,
        ).expect(201)
        val future = call("POST", "/api/v1/teaching-plans/${mine.get("id").asString()}/deliveries", mapOf("lessonId" to lessons[0], "taughtOn" to LocalDate.now().plusDays(3)), c.teacherToken)
        assertThat(future.status).isEqualTo(422)
        assertThat(future.body!!.get("code").asString()).isEqualTo("taught-in-future")
    }

    @Test
    fun `syllabus import builds the tree and a second import updates it`() {
        provision("cov-gamma", "+201000008103")
        val (token, _) = loginOtp("cov-gamma", "+201000008103")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val headers = listOf("subjectCode", "gradeCode", "unitCode", "unitTitleAr", "lessonCode", "lessonTitleAr", "plannedPeriods", "objectiveCode", "objectiveAr", "bloomLevel")
        fun file(title: String, rows: List<List<String?>>): ByteArray = XSSFWorkbook().use { wb ->
            val sheet = wb.createSheet("المنهج")
            sheet.createRow(0).also { r -> headers.forEachIndexed { i, h -> r.createCell(i).setCellValue(h) } }
            rows.forEachIndexed { i, row -> sheet.createRow(i + 1).also { r -> row.forEachIndexed { c, v -> if (v != null) r.createCell(c).setCellValue(v) } } }
            ByteArrayOutputStream().also { wb.write(it) }.toByteArray().also { assertThat(title).isNotBlank() }
        }
        fun import(bytes: ByteArray): JsonNode {
            val fileId = upload(token, "syllabus.xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", bytes)
            val dry = call("POST", "/api/v1/imports", mapOf("entity" to "SYLLABUS", "fileId" to fileId, "dryRun" to true, "options" to mapOf("academicYearId" to s.yearId)), token).expect(202)
            awaitJob(token, dry.get("jobId")?.asString() ?: dry.get("id").asString())
            val commit = call("POST", "/api/v1/imports/${dry.get("id").asString()}/commit", mapOf("skipInvalidRows" to true), token).expect(202)
            awaitJob(token, commit.get("jobId")?.asString() ?: commit.get("id").asString())
            return call("GET", "/api/v1/imports/${commit.get("id").asString()}/report", token = token).expect(200)
        }
        import(
            file("first", listOf(
                listOf("MATH", "G1", "U1", "الأعداد", "U1-L1", "العد حتى ١٠", "٢", "O1", "يعد حتى ١٠", "REMEMBER"),
                listOf("MATH", "G1", "U1", "الأعداد", "U1-L1", "العد حتى ١٠", "2", "O2", "يقارن عددين", "APPLY"),
                listOf("MATH", "G1", "U1", "الأعداد", "U1-L2", "الجمع", "1", null, null, null),
                listOf("MATH", "G9", "U1", "الأعداد", "U1-L3", "خطأ", "1", null, null, null),
            )),
        )
        val list = call("GET", "/api/v1/syllabi?subjectId=${s.subjects["MATH"]}", token = token).expect(200).values().single()
        val tree = call("GET", "/api/v1/syllabi/${list.get("id").asString()}", token = token).expect(200)
        val lessonNodes = tree.get("units").values().single().get("lessons").values().toList()
        assertThat(lessonNodes.map { it.get("code").asString() }).containsExactly("U1-L1", "U1-L2")
        assertThat(lessonNodes[0].get("plannedPeriods").asInt()).isEqualTo(2)
        assertThat(lessonNodes[0].get("objectives").values().map { it.get("code").asString() }).containsExactly("O1", "O2")

        import(file("second", listOf(listOf("MATH", "G1", "U1", "الأعداد والعد", "U1-L2", "الجمع حتى ٢٠", "3", null, null, null))))
        val again = call("GET", "/api/v1/syllabi/${list.get("id").asString()}", token = token).expect(200)
        assertThat(again.get("units").values().single().get("title").get("ar").asString()).isEqualTo("الأعداد والعد")
        val l2 = again.get("units").values().single().get("lessons").values().first { it.get("code").asString() == "U1-L2" }
        assertThat(l2.get("title").get("ar").asString()).isEqualTo("الجمع حتى ٢٠")
        assertThat(l2.get("plannedPeriods").asInt()).isEqualTo(3)
    }
}
