package app.taallam

import app.taallam.identity.IdentityApi
import app.taallam.identity.IdentitySignup
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.PlatformTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired

/** The four demonstration institutions are created from nothing, once, and each opens on its own kind of work. */
class DemoTenantsIT : PlatformTest() {
    @Autowired lateinit var identity: IdentityApi
    @Autowired lateinit var signup: IdentitySignup
    @Autowired lateinit var tx: TenantTransactions

    @Test
    fun `a school, a nursery, a tutoring centre and a university are ready to show`() {
        operator() // the platform's own tenant exists already when other tests ran first
        val demo = DemoData(tenancy, identity, signup, tx, json, "http://localhost:$port", pause = ::drain)
        assertThat(demo.seed()).containsExactly("demo", "demo-nursery", "demo-center", "demo-university")
        assertThat(demo.problems).isEmpty()
        assertThat(demo.seed()).isEmpty()
        drain()

        val father = loginOtp("demo", "+201000000007").first
        val children = call("GET", "/api/v1/students", token = father).expect(200).get("items").values()
        assertThat(children.map { it.get("fullName").get("ar").asString() }).containsExactlyInAnyOrder("ليلى طارق", "عمر طارق")
        val layla = children.first { it.get("fullName").get("ar").asString() == "ليلى طارق" }.get("id").asString()
        assertThat(invoicesOf(father, layla)).hasSize(5) // three installments, the trip and the support group
        assertThat(call("GET", "/api/v1/addons/transport/routes", token = father).expect(200).get(0).get("stops").get(0).get("name").asString()).isEqualTo("ميدان تريومف")
        val driver = loginOtp("demo", "+201000000006").first
        assertThat(call("GET", "/api/v1/addons/transport/routes", token = driver).expect(200).get(0).get("canDrive").asBoolean()).isTrue()
        val teacher = loginOtp("demo", "+201000000001").first
        assertThat(call("GET", "/api/v1/teaching-assignments", token = teacher).expect(200).values()).hasSize(2)

        val mother = loginOtp("demo-nursery", "+201000000107").first
        val child = call("GET", "/api/v1/students", token = mother).expect(200).get("items").values().single().get("id").asString()
        assertThat(call("GET", "/api/v1/nursery/pickup-authorizations?studentId=$child", token = mother).expect(200).values().map { it.get("fullName").asString() }).contains("سعاد سامي")

        val centerOwner = loginOtp("demo-center", "+201000000200").first
        val offerings = call("GET", "/api/v1/tutoring/offerings", token = centerOwner).expect(200)
        assertThat(offerings.values()).hasSize(2)

        val karim = loginOtp("demo-university", "+201000000307").first
        assertThat(call("GET", "/api/v1/university/courses", token = karim).expect(200).values()).hasSize(4)

        // The student app: an exam in every state, published results, homework marked and open, and a week of lessons.
        val pupil = loginOtp("demo", "+201000000021").first
        val exams = call("GET", "/api/v1/me/exams", token = pupil).expect(200).values()
        assertThat(exams).hasSize(3)
        assertThat(exams.filter { it.get("myAttemptId")?.isNull == false }).hasSize(1)
        assertThat(call("GET", "/api/v1/results?studentId=$layla", token = pupil).expect(200).size()).isGreaterThanOrEqualTo(3)
        assertThat(call("GET", "/api/v1/students/$layla/exams", token = father).expect(200).size()).isEqualTo(3)
        assertThat(call("GET", "/api/v1/homework", token = pupil).expect(200).get("items").size()).isEqualTo(6)
        assertThat(call("GET", "/api/v1/tickets", token = father).expect(200).get("items").size()).isEqualTo(2)
        assertThat(call("GET", "/api/v1/appeals", token = father).expect(200).get("items").size()).isEqualTo(1)

        // Question pools, shared reports with rows in them, and the school's own report card.
        assertThat(call("GET", "/api/v1/question-pools", token = teacher).expect(200).values().map { it.get("questionIds").size() }).containsExactlyInAnyOrder(6, 4)
        val accountant = loginOtp("demo", "+201000000003").first
        val reports = call("GET", "/api/v1/reports", token = accountant).expect(200).values()
        assertThat(reports.map { it.get("source").asString() }).containsExactlyInAnyOrder("invoices", "payments")
        reports.forEach { r -> assertThat(call("POST", "/api/v1/reports/${r.get("id").asString()}/run", emptyMap<String, Any>(), accountant).expect(200).get("rows").size()).isGreaterThan(0) }
        val schoolOwner = loginOtp("demo", "+201000000000").first
        assertThat(call("GET", "/api/v1/document-templates", token = schoolOwner).expect(200).values().single().get("kind").asString()).isEqualTo("REPORT_CARD")
        // A pupil who is falling behind is brought to the branch manager.
        val manager = loginOtp("demo", "+201000000005").first
        assertThat(call("GET", "/api/v1/notifications", token = manager).expect(200).get("items").values().map { it.get("eventKey").asString() }).contains("analytics.early-warning")
        // The chat hours the school chose are back.
        assertThat(call("GET", "/api/v1/chat/policy", token = schoolOwner).expect(200).get("quietHours").isNull).isFalse()

        // Nothing leaks between them, even to an owner.
        assertThat(call("GET", "/api/v1/students/$layla", token = centerOwner).status).isEqualTo(404)
    }
}
