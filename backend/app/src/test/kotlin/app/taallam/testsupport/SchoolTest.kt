package app.taallam.testsupport

import tools.jackson.databind.JsonNode
import java.time.LocalDate

/** Ids of a school configured through the API from `fixtures/school-setup.json`. */
data class School(
    val token: String,
    val branchId: String,
    val yearId: String,
    val termIds: List<String>,
    val grades: Map<String, String>,
    val classes: Map<String, String>,
    val subjects: Map<String, String>,
)

/** Integration tests that need a configured school (structure, year, classes, subjects). */
abstract class SchoolTest : IntegrationTest() {

    protected fun fixture(): JsonNode = json.readTree(javaClass.getResource("/fixtures/school-setup.json")!!.readText())

    /**
     * Configures the school exactly as an administrator would in the setup wizard: node types, the stage → grade tree,
     * the academic year with terms and monthly grading periods, subjects, grade subjects and classes.
     * [yearStart]/[yearEnd] override the fixture dates for tests that depend on "today".
     */
    protected fun setupSchool(
        token: String,
        yearStart: LocalDate? = null,
        yearEnd: LocalDate? = null,
        gradeCodes: Set<String>? = null,
        subjectCodes: Set<String>? = null,
        activate: Boolean = true,
    ): School {
        val fx = fixture()
        val branch = branchId(token)
        val types = call("PUT", "/api/v1/structure/node-types", fx.get("nodeTypes"), token).expect(200)
        val stageType = types.values().first { it.get("key").asString() == "STAGE" }.get("id").asString()
        val gradeType = types.values().first { it.get("key").asString() == "GRADE" }.get("id").asString()

        val grades = linkedMapOf<String, String>()
        for (stage in fx.get("stages").values()) {
            val stageGrades = stage.get("grades").values().filter { gradeCodes == null || it.get("code").asString() in gradeCodes }
            if (stageGrades.isEmpty()) continue
            val s = call(
                "POST", "/api/v1/structure/nodes",
                mapOf("branchId" to branch, "typeId" to stageType, "code" to stage.get("code").asString(), "name" to stage.get("name"), "sortOrder" to stage.get("sortOrder").asInt()),
                token,
            ).expect(201)
            for (g in stageGrades) {
                val node = call(
                    "POST", "/api/v1/structure/nodes",
                    mapOf("branchId" to branch, "parentId" to s.get("id").asString(), "typeId" to gradeType, "code" to g.get("code").asString(), "name" to g.get("name"), "sortOrder" to g.get("sortOrder").asInt()),
                    token,
                ).expect(201)
                grades[g.get("code").asString()] = node.get("id").asString()
            }
        }

        val y = fx.get("year")
        val start = yearStart ?: LocalDate.parse(y.get("startsOn").asString())
        val end = yearEnd ?: LocalDate.parse(y.get("endsOn").asString())
        val year = call("POST", "/api/v1/academic-years", mapOf("branchId" to branch, "name" to y.get("name"), "startsOn" to start, "endsOn" to end), token).expect(201)
        val yearId = year.get("id").asString()

        // Two terms split around the middle of the year, then one grading period per calendar month inside each term.
        val mid = start.plusDays((end.toEpochDay() - start.toEpochDay()) / 2)
        val termDates = listOf(start to mid, mid.plusDays(1) to end)
        val terms = call(
            "PUT", "/api/v1/academic-years/$yearId/terms",
            fx.get("terms").values().mapIndexed { i, t -> mapOf("name" to t.get("name"), "ordinal" to t.get("ordinal").asInt(), "startsOn" to termDates[i].first, "endsOn" to termDates[i].second) },
            token,
        ).expect(200)
        val termIds = terms.values().map { it.get("id").asString() }
        terms.values().forEachIndexed { i, t ->
            var m = termDates[i].first.withDayOfMonth(1)
            while (!m.isAfter(termDates[i].second)) {
                val from = maxOf(m, termDates[i].first)
                val to = minOf(m.plusMonths(1).minusDays(1), termDates[i].second)
                call(
                    "POST", "/api/v1/academic-years/$yearId/grading-periods",
                    mapOf("termId" to t.get("id").asString(), "kind" to "MONTH", "name" to mapOf("ar" to "شهر ${m.monthValue}", "en" to "Month ${m.monthValue}"), "startsOn" to from, "endsOn" to to),
                    token,
                ).expect(201)
                m = m.plusMonths(1)
            }
        }

        val subjects = linkedMapOf<String, String>()
        for (s in fx.get("subjects").values()) {
            if (subjectCodes != null && s.get("code").asString() !in subjectCodes) continue
            subjects[s.get("code").asString()] = call("POST", "/api/v1/subjects", s, token).expect(201).get("id").asString()
        }
        val gs = fx.get("gradeSubjects")
        val offered = gs.get("codes").values().map { it.asString() }.filter { it in subjects }
        for (gradeId in grades.values) {
            call("PUT", "/api/v1/structure/nodes/$gradeId/subjects", offered.map { mapOf("subjectId" to subjects[it], "weeklyPeriods" to gs.get("weeklyPeriods").asInt()) }, token).expect(200)
        }

        val classes = linkedMapOf<String, String>()
        for ((code, gradeId) in grades) {
            for (letter in fx.get("classesPerGrade").values().map { it.asString() }) {
                val classCode = "$code-$letter"
                classes[classCode] = call(
                    "POST", "/api/v1/classes",
                    mapOf("gradeNodeId" to gradeId, "academicYearId" to yearId, "code" to classCode, "name" to mapOf("ar" to "$code $letter"), "capacity" to fx.get("classCapacity").asInt()),
                    token,
                ).expect(201).get("id").asString()
            }
        }
        if (activate) call("POST", "/api/v1/academic-years/$yearId/activate", token = token).expect(200)
        return School(token, branch, yearId, termIds, grades, classes, subjects)
    }

    protected fun createStudent(s: School, nameAr: String, birth: String = "2018-05-01", gender: String = "MALE"): String =
        call("POST", "/api/v1/students", mapOf("branchId" to s.branchId, "fullName" to mapOf("ar" to nameAr), "birthDate" to birth, "gender" to gender), s.token)
            .expect(201).get("id").asString()

    protected fun enroll(s: School, studentId: String, classCode: String, on: LocalDate) =
        call("POST", "/api/v1/students/$studentId/enrollments", mapOf("academicYearId" to s.yearId, "classSectionId" to s.classes.getValue(classCode), "enrolledOn" to on), s.token).expect(201)

    protected fun createStaff(s: School, nameAr: String, phone: String, subjectCodes: List<String> = emptyList()): String =
        call(
            "POST", "/api/v1/staff",
            mapOf(
                "branchId" to s.branchId, "fullName" to mapOf("ar" to nameAr), "phone" to phone, "jobTitle" to "معلم",
                "teachables" to subjectCodes.map { mapOf("subjectId" to s.subjects.getValue(it)) },
            ),
            s.token,
        ).expect(201).get("id").asString()

    /** Grants a system role to the user linked to a person, by role key and scope. */
    protected fun grantRole(token: String, userId: String, roleKey: String, scopeType: String, scopeId: String? = null) {
        val role = call("GET", "/api/v1/roles", token = token).expect(200).values().first { it.get("key").asString() == roleKey }
        call("POST", "/api/v1/users/$userId/role-assignments", mapOf("roleId" to role.get("id").asString(), "scopeType" to scopeType, "scopeId" to scopeId), token).expect(201)
    }
}
