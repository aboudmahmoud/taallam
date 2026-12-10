package app.taallam

import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test

/** AT-2.1: year, 2 terms, monthly periods, KG1–G12 tree, 3 classes per grade and 15 subjects configured via the API. */
class SchoolSetupIT : SchoolTest() {

    @Test
    fun `school is configured from the fixture`() {
        provision("setup-alpha", "+201000002001")
        val (token, _) = loginOtp("setup-alpha", "+201000002001")
        val s = setupSchool(token)

        val tree = call("GET", "/api/v1/structure/nodes?branchId=${s.branchId}", token = token).expect(200)
        assertThat(tree.values().map { it.get("code").asString() }).containsExactly("KG", "PRI", "PREP", "SEC")
        val leaves = tree.values().flatMap { st -> st.get("children").values().map { it.get("code").asString() } }
        assertThat(leaves).containsExactly("KG1", "KG2", "G1", "G2", "G3", "G4", "G5", "G6", "G7", "G8", "G9", "G10", "G11", "G12")

        val classes = call("GET", "/api/v1/classes?academicYearId=${s.yearId}", token = token).expect(200)
        assertThat(classes.size()).isEqualTo(14 * 3)
        assertThat(classes.values().all { it.get("capacity").asInt() == 30 && it.get("enrolledCount").asInt() == 0 }).isTrue()

        assertThat(call("GET", "/api/v1/subjects", token = token).expect(200).size()).isEqualTo(15)
        val terms = call("GET", "/api/v1/academic-years/${s.yearId}/terms", token = token).expect(200)
        assertThat(terms.size()).isEqualTo(2)
        // September 2026 → June 2027: ten calendar months, one split across the term boundary.
        val periods = call("GET", "/api/v1/academic-years/${s.yearId}/grading-periods", token = token).expect(200)
        assertThat(periods.size()).isEqualTo(11)
        assertThat(periods.values().all { it.get("kind").asString() == "MONTH" }).isTrue()

        val g1 = s.grades.getValue("G1")
        val offered = call("GET", "/api/v1/structure/nodes/$g1/subjects", token = token).expect(200)
        assertThat(offered.size()).isEqualTo(6)

        val years = call("GET", "/api/v1/academic-years", token = token).expect(200)
        assertThat(years.values().single().get("status").asString()).isEqualTo("ACTIVE")
    }

    @Test
    fun `structure rules are enforced`() {
        provision("setup-beta", "+201000002002")
        val (token, _) = loginOtp("setup-beta", "+201000002002")
        val s = setupSchool(token, gradeCodes = setOf("G1", "G2"), subjectCodes = setOf("MATH"))

        // Duplicate codes are rejected with 409.
        val type = call("GET", "/api/v1/structure/node-types", token = token).expect(200).values().first { it.get("key").asString() == "GRADE" }.get("id").asString()
        val dup = call("POST", "/api/v1/structure/nodes", mapOf("branchId" to s.branchId, "typeId" to type, "code" to "G1", "name" to mapOf("ar" to "مكرر")), token)
        assertThat(dup.status).isEqualTo(409)
        assertThat(call("POST", "/api/v1/subjects", mapOf("code" to "math", "name" to mapOf("ar" to "رياضيات"), "category" to "CORE"), token).status).isEqualTo(409)
        assertThat(
            call("POST", "/api/v1/classes", mapOf("gradeNodeId" to s.grades["G1"], "academicYearId" to s.yearId, "code" to "G1-A", "name" to mapOf("ar" to "x")), token).status,
        ).isEqualTo(409)

        // A grade with classes cannot be deleted; a stage with children cannot either.
        assertThat(call("DELETE", "/api/v1/structure/nodes/${s.grades["G1"]}", token = token).status).isEqualTo(409)

        // Stale If-Match is rejected with 412.
        val cls = call("GET", "/api/v1/classes/${s.classes["G1-A"]}", token = token).expect(200)
        val body = mapOf("gradeNodeId" to s.grades["G1"], "academicYearId" to s.yearId, "code" to "G1-A", "name" to mapOf("ar" to "الأول أ"), "capacity" to 25)
        call("PUT", "/api/v1/classes/${s.classes["G1-A"]}", body, token, mapOf("If-Match" to "\"${cls.get("version").asLong()}\"")).expect(200)
        assertThat(call("PUT", "/api/v1/classes/${s.classes["G1-A"]}", body, token, mapOf("If-Match" to "\"${cls.get("version").asLong()}\"")).status).isEqualTo(412)

        // Overlapping terms are rejected.
        val overlap = call(
            "PUT", "/api/v1/academic-years/${s.yearId}/terms",
            listOf(
                mapOf("name" to mapOf("ar" to "أ"), "ordinal" to 1, "startsOn" to "2026-09-01", "endsOn" to "2027-01-31"),
                mapOf("name" to mapOf("ar" to "ب"), "ordinal" to 2, "startsOn" to "2027-01-15", "endsOn" to "2027-06-30"),
            ),
            token,
        )
        assertThat(overlap.status).isEqualTo(422)
        assertThat(overlap.body!!.get("code").asString()).isEqualTo("term-overlap")
    }

    @Test
    fun `only one academic year per branch is active`() {
        provision("setup-gamma", "+201000002003")
        val (token, _) = loginOtp("setup-gamma", "+201000002003")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val next = call(
            "POST", "/api/v1/academic-years",
            mapOf("branchId" to s.branchId, "name" to mapOf("ar" to "2027/2028"), "startsOn" to "2027-09-01", "endsOn" to "2028-06-30"),
            token,
        ).expect(201)
        assertThat(
            call("POST", "/api/v1/academic-years", mapOf("branchId" to s.branchId, "name" to mapOf("ar" to "x"), "startsOn" to "2027-05-01", "endsOn" to "2027-12-30"), token).status,
        ).isEqualTo(409)
        call("POST", "/api/v1/academic-years/${next.get("id").asString()}/activate", token = token).expect(200)
        val statuses = call("GET", "/api/v1/academic-years", token = token).expect(200).values().associate { it.get("id").asString() to it.get("status").asString() }
        assertThat(statuses).containsEntry(next.get("id").asString(), "ACTIVE").containsEntry(s.yearId, "CLOSED")
    }

    @Test
    fun `teachers cannot change the structure`() {
        provision("setup-delta", "+201000002004")
        val (token, _) = loginOtp("setup-delta", "+201000002004")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val staffId = createStaff(s, "معلم", "+201000002104")
        val userId = call("GET", "/api/v1/staff/$staffId", token = token).expect(200).get("userId").asString()
        grantRole(token, userId, "teacher", "ASSIGNMENTS", staffId)
        val (teacher, _) = loginOtp("setup-delta", "+201000002104")
        assertThat(call("GET", "/api/v1/subjects", token = teacher).status).isEqualTo(200)
        assertThat(call("POST", "/api/v1/subjects", mapOf("code" to "X1", "name" to mapOf("ar" to "س"), "category" to "CORE"), teacher).status).isEqualTo(403)
    }
}
