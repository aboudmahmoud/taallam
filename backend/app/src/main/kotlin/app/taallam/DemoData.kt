package app.taallam

import app.taallam.identity.IdentityApi
import app.taallam.identity.IdentitySignup
import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.ProvisionTenant
import app.taallam.tenancy.TenancyApi
import app.taallam.tenancy.domain.InstitutionType
import org.slf4j.LoggerFactory
import tools.jackson.databind.json.JsonMapper
import java.time.ZoneId

/**
 * Four demonstration institutions: a school, a nursery, a tutoring centre and a university. They are set up the way a real
 * one is, through the public API: an operator onboards each from its type's template, then its owner enters the people.
 * So every rule applies to the demo data too. An institution that already exists is left alone. Who and what each one
 * holds: DemoSchool.kt, DemoInstitutions.kt and the table in the README.
 */
class DemoData(
    private val tenancy: TenancyApi, private val identity: IdentityApi, private val signup: IdentitySignup, private val tx: TenantTransactions, private val json: JsonMapper,
    private val baseUrl: String,
    private val zone: ZoneId = ZoneId.of("Africa/Cairo"),
    /** Lets events be delivered while waiting for their effect. */
    private val pause: () -> Unit = { Thread.sleep(200) },
) {
    private val log = LoggerFactory.getLogger(javaClass)
    private val api = DemoApi(baseUrl, json, zone, pause) { tenantCode, user ->
        val tenant = tenancy.findTenantIdByCode(tenantCode) ?: error("No tenant $tenantCode")
        tx.asSystem(tenant) { signup.issueTokens(user, "Demo data", null).accessToken }
    }

    /** Parts that could not be filled in, with the reason; the rest of the institution is complete. */
    val problems = mutableListOf<String>()

    /** Codes of the institutions created now. */
    fun seed(): List<String> {
        val wanted = listOf<Pair<String, (String) -> DemoPlace>>(
            SCHOOL to { DemoSchool(api, SCHOOL, it) }, NURSERY to { DemoNursery(api, NURSERY, it) },
            CENTER to { DemoCenter(api, CENTER, it) }, UNIVERSITY to { DemoUniversity(api, UNIVERSITY, it) },
        ).filter { (code, _) -> tenancy.findTenantIdByCode(code) == null }
        if (wanted.isEmpty()) return emptyList()
        if (tenancy.findTenantIdByCode(TenancyApi.PLATFORM_CODE) == null) {
            tenancy.provision(
                ProvisionTenant(
                    code = TenancyApi.PLATFORM_CODE, name = LocalizedText("منصة تعلّم", "Ta'allam platform"), institutionType = InstitutionType.SCHOOL,
                    ownerName = "Platform operator", ownerPhone = OPERATOR, ownerEmail = null, firstBranchName = LocalizedText("المنصة", "Platform"),
                ),
            )
        }
        val operator = tokenOfOwner(TenancyApi.PLATFORM_CODE)
        val plan = api.get(operator, "/platform/plans").values().first { it.get("key").asString() == "complete" }.get("id").asString()
        wanted.forEach { (code, fill) ->
            onboard(operator, plan, code)
            val place = fill(tokenOfOwner(code))
            place.fill()
            problems += place.problems.map { "$code: $it" }
            log.info("Demo institution '{}' is ready: sign in by phone, e.g. the owner {}", code, OWNERS.getValue(code).second)
        }
        return wanted.map { it.first }
    }

    private fun onboard(operator: String, plan: String, code: String) {
        val (name, phone, type) = OWNERS.getValue(code)
        val job = api.post(
            operator, "/platform/tenants",
            mapOf("code" to code, "name" to name, "institutionType" to type.name, "ownerName" to "المالك", "ownerPhone" to phone, "planId" to plan), idempotent = true,
        ).get("id").asString()
        val done = api.await(operator, job)
        val features = FEATURES.getValue(type).associateWith { true }
        api.put(operator, "/platform/tenants/${done.get("result").get("tenantId").asString()}/feature-flags", features)
    }

    /** A session for the institution's owner, without a one-time code: this runs inside the server. */
    private fun tokenOfOwner(code: String): String {
        val tenant = tenancy.findTenantIdByCode(code) ?: error("No tenant $code")
        // The account follows the institution by an event, a moment later.
        repeat(150) {
            tx.asSystem(tenant) { identity.usersWithRoles(setOf("owner"), null).firstOrNull()?.let { signup.issueTokens(it, "Demo data", null).accessToken } }?.let { return it }
            pause()
        }
        error("$code has no owner")
    }

    companion object {
        const val SCHOOL = "demo"
        const val NURSERY = "demo-nursery"
        const val CENTER = "demo-center"
        const val UNIVERSITY = "demo-university"
        const val OPERATOR = "+201000000900"

        private val OWNERS = mapOf(
            SCHOOL to Triple(LocalizedText("مدرسة النور الخاصة", "Al Nour Private School"), "+201000000000", InstitutionType.SCHOOL),
            NURSERY to Triple(LocalizedText("حضانة البراعم", "Buds Nursery"), "+201000000100", InstitutionType.NURSERY),
            CENTER to Triple(LocalizedText("مركز التفوق", "Excellence Center"), "+201000000200", InstitutionType.TUTORING),
            UNIVERSITY to Triple(LocalizedText("جامعة المستقبل التجريبية", "Future Demo University"), "+201000000300", InstitutionType.UNIVERSITY),
        )
        private val ADDONS = listOf("transport", "library", "inventory", "hr", "canteen", "events", "certificates", "forms", "liveclass", "tutoring")
        private val FEATURES = mapOf(
            InstitutionType.SCHOOL to ADDONS,
            InstitutionType.NURSERY to listOf("nursery", "events", "forms", "hr"),
            InstitutionType.TUTORING to listOf("tutoring", "forms"),
            InstitutionType.UNIVERSITY to listOf("university", "library", "events", "certificates"),
        )
    }
}
