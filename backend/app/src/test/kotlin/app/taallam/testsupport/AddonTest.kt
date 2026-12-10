package app.taallam.testsupport

import app.taallam.addons.internal.Meeting
import app.taallam.addons.internal.MeetingProvider
import app.taallam.addons.internal.MeetingRequest
import app.taallam.ai.AiAnswer
import app.taallam.ai.AiModel
import app.taallam.tenancy.TenantAdministration
import org.springframework.beans.factory.annotation.Autowired
import tools.jackson.databind.JsonNode
import java.time.LocalDate
import java.util.concurrent.CopyOnWriteArrayList

/** Stands in for Zoom: hands out meetings and remembers which were removed. */
class FakeMeetings : MeetingProvider {
    override val key = "ZOOM"
    val created = CopyOnWriteArrayList<MeetingRequest>()
    val cancelled = CopyOnWriteArrayList<String>()

    override fun create(request: MeetingRequest): Meeting {
        created += request
        return Meeting("m${created.size}", "https://zoom.test/j/${created.size}", "https://zoom.test/s/${created.size}")
    }

    override fun cancel(ref: String) { cancelled += ref }
}

/** Stands in for Claude: answers with [answer] and records everything it was sent. */
class FakeAi : AiModel {
    val sent = CopyOnWriteArrayList<String>()
    @Volatile var answer: String = """{"questions":[]}"""

    override fun generate(instructions: String, prompt: String, schema: Map<String, Any>): AiAnswer {
        sent += "$instructions\n$prompt\n$schema"
        return AiAnswer(answer, "fake-model", 120, 340)
    }
}

/** A school with one add-on switched on, a pupil in G1-A with a parent who has the app, and one in G1-B without. */
data class AddonSchool(val s: School, val code: String, val owner: String, val pupil: String, val other: String, val parent: String, val today: LocalDate)

abstract class AddonTest : TutoringTest() {
    @Autowired protected lateinit var tenants: TenantAdministration

    protected fun addonSchool(code: String, base: Int, vararg features: String): AddonSchool {
        val id = provision(code, "+20100000$base")
        val (owner, _) = loginOtp(code, "+20100000$base")
        val today = schoolToday()
        val s = setupSchool(owner, yearStart = today.minusDays(60), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        tenants.setFlags(id, features.associateWith { true })
        val pupil = createStudent(s, "ليلى أحمد").also { enroll(s, it, "G1-A", today.minusDays(30)) }
        val other = createStudent(s, "آدم سمير").also { enroll(s, it, "G1-B", today.minusDays(30)) }
        guardian(owner, pupil, "+2010${base}0001", "والدة ليلى")
        val (parent, _) = loginOtp(code, "+2010${base}0001")
        return AddonSchool(s, code, owner, pupil, other, parent, today)
    }

    /** A staff member with a system role, signed in. Returns (staff id, token). */
    protected fun staffWith(a: AddonSchool, phone: String, name: String, role: String, scope: String = "BRANCH"): Pair<String, String> {
        val id = createStaff(a.s, name, phone, listOf("MATH"))
        val user = call("GET", "/api/v1/staff/$id", token = a.owner).expect(200).get("userId").asString()
        grantRole(a.owner, user, role, scope, if (scope == "BRANCH") a.s.branchId else id)
        return id to loginOtp(a.code, phone).first
    }

    protected fun code(r: Response): String? = r.body?.get("code")?.asString()
    protected fun inbox(token: String): List<JsonNode> = call("GET", "/api/v1/notifications", token = token).expect(200).get("items").values().toList()
    protected fun idem(k: String = key()) = mapOf("Idempotency-Key" to k)
    protected fun minor(n: JsonNode): Long = n.get("amountMinor").asLong()
    protected fun name(ar: String, en: String = ar) = mapOf("ar" to ar, "en" to en)
    protected fun openShift(a: AddonSchool, token: String): String = call("POST", "/api/v1/cashier-shifts", mapOf("branchId" to a.s.branchId, "openingFloat" to money(0)), token).expect(201).get("id").asString()

    protected fun product(a: AddonSchool, sku: String, price: Long, stock: Int, category: String = "FOOD", allergens: List<String> = emptyList()): String {
        val id = call("POST", "/api/v1/addons/inventory/products", mapOf("sku" to sku, "name" to name(sku), "category" to category, "price" to money(price), "allergens" to allergens, "reorderLevel" to 2), a.owner)
            .expect(201).get("id").asString()
        call("POST", "/api/v1/addons/inventory/stock-movements", mapOf("productId" to id, "kind" to "RECEIPT", "quantity" to stock), a.owner).expect(201)
        return id
    }
}
