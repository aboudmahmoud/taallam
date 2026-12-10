package app.taallam.testsupport

import java.time.LocalDate

/** A school with a teacher, a supervisor, two students of the same class (with user accounts) and a parent. */
data class ChatSchool(
    val code: String,
    val s: School,
    val ownerToken: String,
    val teacherUser: String,
    val teacherToken: String,
    val supervisorUser: String,
    val supervisorToken: String,
    val studentIds: List<String>,
    val studentUsers: List<String>,
    val studentTokens: List<String>,
    val parentToken: String,
)

abstract class ChatTest : SchoolTest() {

    protected fun chatSchool(code: String, base: Int): ChatSchool {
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
        val teacherUser = call("GET", "/api/v1/staff/$teacher", token = owner).expect(200).get("userId").asString()
        grantRole(owner, teacherUser, "teacher", "ASSIGNMENTS", teacher)
        val supervisor = createStaff(s, "المشرف عادل", "+2010${base}0008")
        val supervisorUser = call("GET", "/api/v1/staff/$supervisor", token = owner).expect(200).get("userId").asString()
        grantRole(owner, supervisorUser, "supervisor", "BRANCH", s.branchId)

        val studentRole = call("GET", "/api/v1/roles", token = owner).expect(200).values().first { it.get("key").asString() == "student" }.get("id").asString()
        val ids = ArrayList<String>()
        val users = ArrayList<String>()
        val tokens = ArrayList<String>()
        listOf("أحمد محمود", "مريم حسن").forEachIndexed { i, n ->
            val id = createStudent(s, n)
            enroll(s, id, "G1-A", today.minusDays(20))
            ids += id
            val phone = "+2010${base}00${i + 1}1"
            users += call(
                "POST", "/api/v1/users",
                mapOf("displayName" to n, "phone" to phone, "personType" to "STUDENT", "personId" to id, "roles" to listOf(mapOf("roleId" to studentRole, "scopeType" to "SELF", "scopeId" to id))),
                owner,
            ).expect(201).get("id").asString()
            tokens += loginOtp(code, phone).first
            if (i == 0) {
                call("POST", "/api/v1/students/$id/guardians", mapOf("guardian" to mapOf("fullName" to mapOf("ar" to "والدة أحمد"), "phone" to "+2010${base}0077"), "relation" to "MOTHER", "isPrimary" to true), owner).expect(201)
            }
        }
        return ChatSchool(
            code, s, owner, teacherUser, loginOtp(code, "+2010${base}0009").first, supervisorUser, loginOtp(code, "+2010${base}0008").first,
            ids, users, tokens, loginOtp(code, "+2010${base}0077").first,
        )
    }

    /** Replaces the school's chat policy (owner), starting from the current document. */
    protected fun savePolicy(c: ChatSchool, change: (MutableMap<String, Any?>) -> Unit) {
        val current = call("GET", "/api/v1/chat/policy", token = c.ownerToken).expect(200)
        @Suppress("UNCHECKED_CAST")
        val doc = json.convertValue(current, Map::class.java).toMutableMap() as MutableMap<String, Any?>
        change(doc)
        call("PUT", "/api/v1/chat/policy", doc, c.ownerToken, mapOf("If-Match" to "\"${current.get("version").asLong()}\"")).expect(200)
    }
}
