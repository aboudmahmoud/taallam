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
        assertThat(demo.seed()).isEmpty()
        drain()

        val father = loginOtp("demo", "+201000000007").first
        val children = call("GET", "/api/v1/students", token = father).expect(200).get("items").values()
        assertThat(children.map { it.get("fullName").get("ar").asString() }).containsExactlyInAnyOrder("ليلى طارق", "عمر طارق")
        val layla = children.first { it.get("fullName").get("ar").asString() == "ليلى طارق" }.get("id").asString()
        assertThat(invoicesOf(father, layla)).hasSize(3)
        assertThat(call("GET", "/api/v1/addons/transport/routes", token = father).expect(200).get(0).get("stops").get(0).get("name").asString()).isEqualTo("ميدان تريومف")
        val driver = loginOtp("demo", "+201000000006").first
        assertThat(call("GET", "/api/v1/addons/transport/routes", token = driver).expect(200).get(0).get("canDrive").asBoolean()).isTrue()
        val teacher = loginOtp("demo", "+201000000001").first
        assertThat(call("GET", "/api/v1/teaching-assignments", token = teacher).expect(200).values()).hasSize(1)

        val mother = loginOtp("demo-nursery", "+201000000107").first
        val child = call("GET", "/api/v1/students", token = mother).expect(200).get("items").values().single().get("id").asString()
        assertThat(call("GET", "/api/v1/nursery/pickup-authorizations?studentId=$child", token = mother).expect(200).values().map { it.get("fullName").asString() }).contains("سعاد سامي")

        val centerOwner = loginOtp("demo-center", "+201000000200").first
        val offerings = call("GET", "/api/v1/tutoring/offerings", token = centerOwner).expect(200)
        assertThat(offerings.values()).hasSize(1)

        val karim = loginOtp("demo-university", "+201000000307").first
        assertThat(call("GET", "/api/v1/university/courses", token = karim).expect(200).values()).hasSize(2)

        // Nothing leaks between them, even to an owner.
        assertThat(call("GET", "/api/v1/students/$layla", token = centerOwner).status).isEqualTo(404)
    }
}
