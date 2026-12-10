package app.taallam.testsupport

import app.taallam.tenancy.TenancyApi
import org.assertj.core.api.Assertions.assertThat
import tools.jackson.databind.JsonNode

/** Tests of the platform console (M33): an operator of the reserved platform tenant onboards institutions. */
abstract class PlatformTest : TutoringTest() {
    /** One sign-in for all tests while it lasts: a phone may ask for five codes an hour, and every test here needs the operator. */
    protected fun operator(): String {
        provision(TenancyApi.PLATFORM_CODE, OPERATOR)
        signedIn?.takeIf { call("GET", "/api/v1/auth/me", token = it).status == 200 }?.let { return it }
        return loginOtp(TenancyApi.PLATFORM_CODE, OPERATOR).first.also { signedIn = it }
    }

    protected fun plan(operator: String, key: String = "standard"): JsonNode =
        call("GET", "/api/v1/platform/plans", token = operator).expect(200).values().first { it.get("key").asString() == key }

    /** Onboards through the API with nothing but the type's template, and returns the owner's token. */
    protected fun onboard(operator: String, code: String, type: String, ownerPhone: String): String {
        val job = call(
            "POST", "/api/v1/platform/tenants",
            mapOf("code" to code, "name" to mapOf("ar" to "مؤسسة $code", "en" to "Institution $code"), "institutionType" to type, "ownerName" to "المالك", "ownerPhone" to ownerPhone, "planId" to plan(operator).get("id").asString()),
            operator, mapOf("Idempotency-Key" to key()),
        ).expect(202)
        val done = awaitJob(operator, job.get("id").asString())
        assertThat(done.get("status").asString()).describedAs(done.toString()).isEqualTo("SUCCEEDED")
        drain()
        return loginOtp(code, ownerPhone).first
    }

    /** The institution as its template set it up, in the shape the school tests use. */
    protected fun seeded(token: String): School {
        val branch = branchId(token)
        val year = call("GET", "/api/v1/academic-years?branchId=$branch", token = token).expect(200).values().single { it.get("status").asString() == "ACTIVE" }
        val yearId = year.get("id").asString()
        fun byCode(n: JsonNode) = n.values().associate { it.get("code").asString() to it.get("id").asString() }
        return School(
            token, branch, yearId, terms(token, yearId).map { it.get("id").asString() },
            flat(call("GET", "/api/v1/structure/nodes?branchId=$branch", token = token).expect(200)).associate { it.get("code").asString() to it.get("id").asString() },
            byCode(call("GET", "/api/v1/classes?academicYearId=$yearId", token = token).expect(200).let { if (it.isArray) it else it.get("items") }),
            byCode(call("GET", "/api/v1/subjects", token = token).expect(200)),
        )
    }

    protected fun terms(token: String, yearId: String): List<JsonNode> = call("GET", "/api/v1/academic-years/$yearId/terms", token = token).expect(200).values().sortedBy { it.get("startsOn").asString() }

    private fun flat(n: JsonNode): List<JsonNode> = n.values().flatMap { listOf(it) + (it.get("children")?.let(::flat) ?: emptyList()) }

    protected fun staffUser(token: String, staffId: String) = call("GET", "/api/v1/staff/$staffId", token = token).expect(200).get("userId").asString()

    companion object {
        const val OPERATOR = "+201000099001"
        @Volatile private var signedIn: String? = null
    }
}
