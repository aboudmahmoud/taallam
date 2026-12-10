package app.taallam

import app.taallam.identity.IdentityApi
import app.taallam.identity.IdentitySignup
import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.ProvisionTenant
import app.taallam.tenancy.TenancyApi
import app.taallam.tenancy.domain.InstitutionType
import org.slf4j.LoggerFactory
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.temporal.ChronoUnit
import java.util.UUID

/**
 * Four demonstration institutions: a school, a nursery, a tutoring centre and a university. They are set up the way a real
 * one is, through the public API: an operator onboards each from its type's template, then its owner enters the people.
 * So every rule applies to the demo data too. An institution that already exists is left alone.
 */
class DemoData(
    private val tenancy: TenancyApi, private val identity: IdentityApi, private val signup: IdentitySignup, private val tx: TenantTransactions, private val json: JsonMapper,
    private val baseUrl: String,
    private val zone: ZoneId = ZoneId.of("Africa/Cairo"),
    /** Lets events be delivered while waiting for their effect. */
    private val pause: () -> Unit = { Thread.sleep(200) },
) {
    private val log = LoggerFactory.getLogger(javaClass)
    private val http = HttpClient.newHttpClient()
    private val today: LocalDate get() = LocalDate.now(zone)

    /** Codes of the institutions created now. */
    fun seed(): List<String> {
        val wanted = listOf<Pair<String, (String) -> Unit>>(
            SCHOOL to ::school, NURSERY to ::nursery, CENTER to ::center, UNIVERSITY to ::university,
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
        val plan = get(operator, "/platform/plans").values().first { it.get("key").asString() == "complete" }.id()
        wanted.forEach { (code, fill) ->
            onboard(operator, plan, code)
            fill(tokenOfOwner(code))
            log.info("Demo institution '{}' is ready: sign in by phone, e.g. the owner {}", code, OWNERS.getValue(code).second)
        }
        return wanted.map { it.first }
    }

    private fun onboard(operator: String, plan: String, code: String) {
        val (name, phone, type) = OWNERS.getValue(code)
        val job = post(
            operator, "/platform/tenants",
            mapOf("code" to code, "name" to name, "institutionType" to type.name, "ownerName" to "المالك", "ownerPhone" to phone, "planId" to plan), idempotent = true,
        ).id()
        val done = await(operator, job)
        val features = FEATURES.getValue(type).associateWith { true }
        put(operator, "/platform/tenants/${done.get("result").get("tenantId").asString()}/feature-flags", features)
    }

    private fun await(token: String, job: String): JsonNode {
        repeat(600) {
            val j = get(token, "/jobs/$job")
            when (j.get("status").asString()) {
                "SUCCEEDED" -> return j
                "FAILED" -> error("Job failed: $j")
            }
            Thread.sleep(100)
        }
        error("Job $job did not finish")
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

    private inner class Place(val owner: String) {
        val branch = get(owner, "/branches").values().first().id()
        val year = get(owner, "/academic-years?branchId=$branch").values().first { it.get("status").asString() == "ACTIVE" }.id()
        val nodes = flat(get(owner, "/structure/nodes?branchId=$branch")).associate { it.get("code").asString() to it.id() }
        val classes = get(owner, "/classes?academicYearId=$year").values().associateBy { it.get("code").asString() }
        val subjects = get(owner, "/subjects").values().associate { it.get("code").asString() to it.id() }

        fun student(ar: String, en: String, birth: LocalDate, classCode: String?, female: Boolean = false): String {
            val id = post(owner, "/students", mapOf("branchId" to branch, "fullName" to text(ar, en), "birthDate" to birth, "gender" to if (female) "FEMALE" else "MALE")).id()
            if (classCode != null) post(owner, "/students/$id/enrollments", mapOf("academicYearId" to year, "classSectionId" to classes.getValue(classCode).id(), "enrolledOn" to today))
            return id
        }

        fun guardian(student: String, ar: String, en: String, phone: String, relation: String) =
            post(owner, "/students/$student/guardians", mapOf("guardian" to mapOf("fullName" to text(ar, en), "phone" to phone), "relation" to relation, "isPrimary" to true))

        fun staff(ar: String, en: String, phone: String, title: String, role: String, subjects: List<String> = emptyList()): String {
            val id = post(
                owner, "/staff",
                mapOf("branchId" to branch, "fullName" to text(ar, en), "phone" to phone, "jobTitle" to title, "teachables" to subjects.map { mapOf("subjectId" to this.subjects.getValue(it)) }),
            ).id()
            val user = get(owner, "/staff/$id").get("userId").asString()
            val assigned = role == "teacher"
            post(owner, "/users/$user/role-assignments", mapOf("roleId" to role(role), "scopeType" to if (assigned) "ASSIGNMENTS" else "BRANCH", "scopeId" to if (assigned) id else branch))
            return id
        }

        fun role(key: String) = get(owner, "/roles").values().first { it.get("key").asString() == key }.id()

        fun account(student: String, name: String, phone: String) = post(
            owner, "/users",
            mapOf("displayName" to name, "phone" to phone, "personType" to "STUDENT", "personId" to student, "roles" to listOf(mapOf("roleId" to role("student"), "scopeType" to "SELF", "scopeId" to student))),
        )

        private fun flat(n: JsonNode): List<JsonNode> = n.values().flatMap { listOf(it) + (it.get("children")?.let(::flat) ?: emptyList()) }
    }

    private fun school(owner: String) {
        val p = Place(owner)
        val ahmed = p.staff("أحمد فؤاد", "Ahmed Fouad", "+201000000001", "معلم رياضيات", "teacher", listOf("MATH"))
        val mona = p.staff("منى صلاح", "Mona Salah", "+201000000002", "معلمة لغة عربية", "teacher", listOf("AR"))
        p.staff("هدى كمال", "Hoda Kamal", "+201000000003", "محاسبة", "accountant")
        p.staff("سامح نبيل", "Sameh Nabil", "+201000000004", "شؤون الطلاب", "registrar")
        p.staff("نادية حسن", "Nadia Hassan", "+201000000005", "مديرة الفرع", "branch-manager")
        post(owner, "/roles", mapOf("key" to "bus-driver", "name" to text("سائق", "Bus driver"), "permissions" to listOf("addons:transport:view", "addons:transport:drive")))
        val driver = p.staff("سعيد مرسي", "Saeed Morsi", "+201000000006", "سائق", "bus-driver")

        val class1 = p.classes.getValue("G1-A").id()
        listOf(ahmed to "MATH", mona to "AR").forEach { (teacher, subject) ->
            post(owner, "/teaching-assignments", mapOf("academicYearId" to p.year, "teacherId" to teacher, "subjectId" to p.subjects.getValue(subject), "classSectionId" to class1, "validFrom" to today))
        }
        val born = today.minusYears(7)
        val layla = p.student("ليلى طارق", "Layla Tarek", born, "G1-A", female = true)
        val omar = p.student("عمر طارق", "Omar Tarek", born.minusYears(1), "G2-A")
        val others = listOf("يوسف هاني" to "Youssef Hany", "مريم عادل" to "Mariam Adel", "آدم سمير" to "Adam Samir", "فريدة خالد" to "Farida Khaled").mapIndexed { i, (ar, en) ->
            p.student(ar, en, born.minusDays(i * 20L), "G1-A", female = i % 2 == 1)
        }
        listOf(layla, omar).forEach { p.guardian(it, "طارق محمود", "Tarek Mahmoud", "+201000000007", "FATHER") }

        val tuition = get(owner, "/fee-items").values().first { it.get("code").asString() == "TUITION" }.id()
        val fees = post(
            owner, "/fee-structures",
            mapOf(
                "academicYearId" to p.year, "gradeNodeId" to p.nodes.getValue("G1"), "name" to text("مصروفات الصف الأول", "Grade 1 fees"), "currency" to "EGP",
                "lines" to listOf(mapOf("feeItemId" to tuition, "amount" to money(3_000_000))),
                "installmentPlans" to listOf(
                    mapOf(
                        "name" to text("ثلاثة أقساط", "Three installments"), "isDefault" to true,
                        "installments" to listOf(mapOf("dueOn" to today.plusDays(7), "sharePct" to 40), mapOf("dueOn" to today.plusDays(60), "sharePct" to 30), mapOf("dueOn" to today.plusDays(120), "sharePct" to 30)),
                    ),
                ),
            ),
        )
        await(
            owner,
            post(owner, "/fee-structures/${fees.id()}/assign", mapOf("installmentPlanId" to fees.get("installmentPlans").get(0).id(), "studentIds" to emptyList<String>(), "classIds" to listOf(class1)), idempotent = true).id(),
        )

        post(
            owner, "/addons/transport/routes",
            mapOf(
                "name" to text("خط مصر الجديدة", "Heliopolis line"), "vehiclePlate" to "أ ب ج 123", "driverStaffId" to driver, "capacity" to 30,
                "stops" to listOf(
                    mapOf("name" to "ميدان روكسي", "lat" to 30.0917, "lng" to 31.3133, "studentIds" to listOf(others[0])),
                    mapOf("name" to "ميدان تريومف", "lat" to 30.1030, "lng" to 31.3405, "studentIds" to listOf(layla, omar)),
                ),
            ),
        )
        listOf(Triple("JUICE", text("عصير برتقال", "Orange juice"), 1_000L), Triple("SANDWICH", text("ساندويتش جبنة", "Cheese sandwich"), 1_500L)).forEach { (sku, name, price) -> product(owner, sku, name, "FOOD", price) }
        product(owner, "SHIRT", text("قميص مدرسي", "School shirt"), "UNIFORM", 25_000)
        post(owner, "/addons/library/items", mapOf("title" to "حكايات من مصر", "language" to "ar", "copies" to listOf(mapOf("barcode" to "LIB-1"), mapOf("barcode" to "LIB-2"))))
    }

    private fun product(owner: String, sku: String, name: LocalizedText, category: String, price: Long) {
        val id = post(owner, "/addons/inventory/products", mapOf("sku" to sku, "name" to name, "category" to category, "price" to money(price), "reorderLevel" to 5)).id()
        post(owner, "/addons/inventory/stock-movements", mapOf("productId" to id, "kind" to "RECEIPT", "quantity" to 50))
    }

    private fun nursery(owner: String) {
        val p = Place(owner)
        val mona = p.staff("منى رأفت", "Mona Raafat", "+201000000101", "معلمة", "teacher")
        val room = p.classes.getValue("TODDLER-1")
        put(
            owner, "/classes/${room.id()}",
            mapOf("gradeNodeId" to p.nodes.getValue("TODDLER"), "academicYearId" to p.year, "code" to "TODDLER-1", "name" to room.get("name"), "capacity" to 15, "homeroomTeacherId" to mona),
            mapOf("If-Match" to "\"${room.get("version").asLong()}\""),
        )
        val born = today.minusMonths(22)
        val children = listOf(Triple("سليم كريم", "Selim Karim", false), Triple("جنى أحمد", "Jana Ahmed", true), Triple("زين علي", "Zein Ali", false)).map { (ar, en, girl) -> p.student(ar, en, born, "TODDLER-1", girl) }
        p.guardian(children[0], "دينا سامي", "Dina Samy", "+201000000107", "MOTHER")
        post(
            owner, "/nursery/daily-reports",
            mapOf(
                "studentId" to children[0], "day" to today, "mood" to "HAPPY",
                "entries" to listOf(mapOf("kind" to "MEAL", "at" to "10:30", "data" to mapOf("meal" to "فطور", "amount" to "ALL")), mapOf("kind" to "NAP", "at" to "12:00")),
            ),
        )
        post(owner, "/nursery/pickup-authorizations", mapOf("studentId" to children[0], "fullName" to "سعاد سامي", "relation" to "خالة", "phone" to "+201000000108"))
    }

    private fun center(owner: String) {
        val p = Place(owner)
        val teacher = p.staff("حسن عبد الله", "Hassan Abdallah", "+201000000201", "معلم رياضيات", "teacher", listOf("MATH"))
        val offering = post(
            owner, "/tutoring/offerings",
            mapOf(
                "branchId" to p.branch, "subjectId" to p.subjects.getValue("MATH"), "gradeNodeId" to p.nodes.getValue("G9"), "teacherId" to teacher, "title" to text("مراجعة رياضيات", "Maths revision"),
                "pricing" to "PER_SESSION", "price" to money(10_000), "capacity" to 20, "teacherSharePct" to 60, "openToExternal" to true,
                "cancellationPolicy" to mapOf("fullRefundHoursBefore" to 24, "partialRefundHoursBefore" to 6, "partialRefundPct" to 50),
            ),
        ).id()
        val first = today.plusDays(1).atTime(17, 0).atZone(zone).toInstant()
        post(owner, "/tutoring/offerings/$offering/sessions", (0L..3L).map { w -> first.plus(7 * w, ChronoUnit.DAYS).let { mapOf("startsAt" to it, "endsAt" to it.plusSeconds(5_400)) } })
    }

    private fun university(owner: String) {
        val p = Place(owner)
        val doctor = p.staff("د. هالة منير", "Dr Hala Mounir", "+201000000301", "أستاذ مساعد", "teacher")
        val term = get(owner, "/academic-years/${p.year}/terms").values().first { LocalDate.parse(it.get("endsOn").asString()) >= today }.id()
        val department = p.nodes["CS"] ?: p.nodes.getValue("MATH")
        fun course(code: String, name: LocalizedText, prerequisite: Map<String, String>? = null) =
            post(owner, "/university/courses", mapOf("departmentNodeId" to department, "code" to code, "title" to name, "creditHours" to 3, "prerequisite" to prerequisite)).id()
        val programming = course("CS101", text("مقدمة في البرمجة", "Introduction to programming"))
        val structures = course("CS201", text("هياكل البيانات", "Data structures"), mapOf("course" to "CS101"))
        listOf(programming to 1, structures to 2).forEach { (id, day) ->
            post(owner, "/university/sections", mapOf("courseId" to id, "termId" to term, "code" to "01", "instructorId" to doctor, "capacity" to 40, "meetings" to listOf(mapOf("dayOfWeek" to day, "startsAt" to "09:00", "endsAt" to "10:30"))))
        }
        val now = Instant.now()
        put(owner, "/university/registration-windows/$term", mapOf("opensAt" to now, "closesAt" to now.plus(30, ChronoUnit.DAYS), "withdrawUntil" to now.plus(60, ChronoUnit.DAYS)))
        p.account(p.student("كريم سامي", "Karim Samy", today.minusYears(19), null), "كريم سامي", "+201000000307")
    }

    // ── the API ──

    private fun get(token: String, path: String) = call("GET", path, token, null, emptyMap())
    private fun put(token: String, path: String, body: Any, headers: Map<String, String> = emptyMap()) = call("PUT", path, token, body, headers)
    private fun post(token: String, path: String, body: Any, idempotent: Boolean = false) =
        call("POST", path, token, body, if (idempotent) mapOf("Idempotency-Key" to UUID.randomUUID().toString()) else emptyMap())

    private fun call(method: String, path: String, token: String, body: Any?, headers: Map<String, String>): JsonNode {
        val publisher = if (body == null) HttpRequest.BodyPublishers.noBody() else HttpRequest.BodyPublishers.ofString(json.writeValueAsString(body))
        val request = HttpRequest.newBuilder(URI.create("$baseUrl/api/v1$path")).method(method, publisher)
            .header("Authorization", "Bearer $token").header("Content-Type", "application/json")
        headers.forEach { (k, v) -> request.header(k, v) }
        val response = http.send(request.build(), HttpResponse.BodyHandlers.ofString())
        check(response.statusCode() in 200..299) { "$method $path answered ${response.statusCode()}: ${response.body()}" }
        return if (response.body().isBlank()) json.createObjectNode() else json.readTree(response.body())
    }

    private fun JsonNode.id(): String = get("id").asString()

    companion object {
        const val SCHOOL = "demo"
        const val NURSERY = "demo-nursery"
        const val CENTER = "demo-center"
        const val UNIVERSITY = "demo-university"
        const val OPERATOR = "+201000000900"

        private fun text(ar: String, en: String) = LocalizedText(ar, en)
        private fun money(minor: Long) = mapOf("amountMinor" to minor, "currency" to "EGP")

        private val OWNERS = mapOf(
            SCHOOL to Triple(text("مدرسة النور الخاصة", "Al Nour Private School"), "+201000000000", InstitutionType.SCHOOL),
            NURSERY to Triple(text("حضانة البراعم", "Buds Nursery"), "+201000000100", InstitutionType.NURSERY),
            CENTER to Triple(text("مركز التفوق", "Excellence Center"), "+201000000200", InstitutionType.TUTORING),
            UNIVERSITY to Triple(text("جامعة المستقبل التجريبية", "Future Demo University"), "+201000000300", InstitutionType.UNIVERSITY),
        )
        private val ADDONS = listOf("transport", "library", "inventory", "hr", "canteen", "events", "certificates", "forms")
        private val FEATURES = mapOf(
            InstitutionType.SCHOOL to ADDONS,
            InstitutionType.NURSERY to listOf("nursery", "events", "forms"),
            InstitutionType.TUTORING to listOf("tutoring"),
            InstitutionType.UNIVERSITY to listOf("university", "library", "events", "certificates"),
        )
    }
}
