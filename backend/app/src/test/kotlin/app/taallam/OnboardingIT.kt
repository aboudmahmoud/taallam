package app.taallam

import app.taallam.backoffice.internal.PlatformMetering
import app.taallam.nursery.internal.DailyReportSender
import app.taallam.testsupport.Center
import app.taallam.testsupport.PlatformTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import java.time.Instant
import java.time.LocalDate

/** AT-11.1: a nursery, a university and a tutoring centre are onboarded with their templates alone, and each works at once. */
class OnboardingIT : PlatformTest() {
    @Autowired lateinit var metering: PlatformMetering
    @Autowired lateinit var sender: DailyReportSender

    @Test
    fun `nursery - report to the family, milestones and a verified pickup`() {
        val op = operator()
        val owner = onboard(op, "ob-nursery", "NURSERY", "+201000099010")
        val s = seeded(owner)
        assertThat(s.classes.keys).contains("TODDLER-1")
        val today = schoolToday()
        val child = createStudent(s, "ليلى أحمد", birth = today.minusMonths(20).toString(), gender = "FEMALE")
        val other = createStudent(s, "عمر علي", birth = today.minusMonths(20).toString())
        enroll(s, child, "TODDLER-1", today)
        enroll(s, other, "PRESCHOOL-1", today)
        guardian(owner, child, "+201000099011", "والد ليلى")
        guardian(owner, other, "+201000099014", "والد عمر")
        val teacher = createStaff(s, "ميس منى", "+201000099012")
        val toddlers = call("GET", "/api/v1/classes?academicYearId=${s.yearId}", token = owner).expect(200).values().first { it.get("code").asString() == "TODDLER-1" }
        call(
            "PUT", "/api/v1/classes/${toddlers.get("id").asString()}",
            mapOf("gradeNodeId" to s.grades["TODDLER"], "academicYearId" to s.yearId, "code" to "TODDLER-1", "name" to toddlers.get("name"), "capacity" to 15, "homeroomTeacherId" to teacher),
            owner, mapOf("If-Match" to "\"${toddlers.get("version").asLong()}\""),
        ).expect(200)
        grantRole(owner, staffUser(owner, teacher), "teacher", "ASSIGNMENTS", teacher)
        val mona = loginOtp("ob-nursery", "+201000099012").first
        val father = loginOtp("ob-nursery", "+201000099011").first
        val stranger = loginOtp("ob-nursery", "+201000099014").first

        // The teacher writes the day for her own class only; the family sees it once it is sent.
        val report = mapOf("studentId" to child, "day" to today, "mood" to "HAPPY", "entries" to listOf(mapOf("kind" to "MEAL", "at" to "10:30", "data" to mapOf("meal" to "فطور", "amount" to "ALL"))))
        assertThat(call("POST", "/api/v1/nursery/daily-reports", report, mona).expect(200).get("status").asString()).isEqualTo("DRAFT")
        assertThat(call("POST", "/api/v1/nursery/daily-reports", mapOf("studentId" to other, "day" to today, "mood" to "CALM"), mona).status).isEqualTo(404)
        call("POST", "/api/v1/nursery/daily-reports", mapOf("studentId" to child, "day" to today, "entries" to listOf(mapOf("kind" to "NAP", "at" to "12:00"))), mona).expect(200)
        assertThat(call("GET", "/api/v1/nursery/daily-reports?studentId=$child", token = father).expect(200)).isEmpty()
        assertThat(call("POST", "/api/v1/nursery/daily-reports/send", mapOf("day" to today), mona).expect(202).get("sent").asInt()).isEqualTo(1)
        val seen = call("GET", "/api/v1/nursery/daily-reports?studentId=$child", token = father).expect(200).values().single()
        assertThat(seen.get("mood").asString()).isEqualTo("HAPPY")
        assertThat(seen.get("entries").values().map { it.get("kind").asString() }).containsExactly("MEAL", "NAP")
        assertThat(call("GET", "/api/v1/nursery/daily-reports?studentId=$child", token = stranger).status).isEqualTo(404)

        // The sweep sends what is left once the sending time is reached.
        call("PUT", "/api/v1/nursery/settings", mapOf("sendAt" to "00:00", "autoSend" to true), owner).expect(200)
        call("POST", "/api/v1/nursery/daily-reports", mapOf("studentId" to other, "day" to today, "mood" to "CALM"), owner).expect(200)
        assertThat(sender.sweep(tenancy.findTenantIdByCode("ob-nursery")!!)).isEqualTo(1)

        // Milestones come from the template and follow the child's age.
        val due = call("GET", "/api/v1/nursery/milestones?studentId=$child", token = mona).expect(200).values().flatMap { it.get("milestones").values() }.first { it.get("due").asBoolean() }
        call("POST", "/api/v1/nursery/milestones", mapOf("studentId" to child, "milestoneId" to due.get("milestoneId").asString(), "rating" to "EMERGING"), mona).expect(201)
        assertThat(call("GET", "/api/v1/nursery/milestones?studentId=$child", token = father).expect(200).toString()).contains("EMERGING")

        // Pickup: someone not on the list is refused; the added aunt needs the code sent to her phone; only once a day.
        val aunt = call("POST", "/api/v1/nursery/pickup-authorizations", mapOf("studentId" to child, "fullName" to "سعاد محمد", "relation" to "خالة", "phone" to "+201000099013"), father).expect(201).get("id").asString()
        fun pickup(auth: String?, method: String, code: String? = null) = call("POST", "/api/v1/nursery/pickups", mapOf("studentId" to child, "authorizationId" to auth, "method" to method, "code" to code), mona)
        assertThat(pickup(java.util.UUID.randomUUID().toString(), "PHOTO").raw).contains("not-authorized")
        assertThat(pickup(aunt, "PHOTO").raw).contains("no-photo")
        assertThat(pickup(aunt, "OTP", "123456").raw).contains("code-expired")
        val sent = call("POST", "/api/v1/nursery/pickup-authorizations/$aunt/code", mapOf("studentId" to child), mona).expect(201)
        assertThat(sent.get("code")?.isNull ?: true).isTrue()
        val code = otp.codes.getValue("+201000099013")
        val wrong = pickup(aunt, "OTP", if (code == "000000") "111111" else "000000")
        assertThat(wrong.status).isEqualTo(403)
        assertThat(wrong.raw).contains("wrong-code")
        assertThat(pickup(aunt, "OTP", code).expect(201).get("personName").asString()).isEqualTo("سعاد محمد")
        assertThat(pickup(aunt, "OTP", code).status).isEqualTo(403)
        eventually { drain(); call("GET", "/api/v1/notifications", token = father).raw.contains("سعاد محمد") }

        // The platform meters and bills it by its students, once per period.
        val tenantId = tenancy.findTenantIdByCode("ob-nursery")!!
        metering.measure(LocalDate.now())
        val usage = call("GET", "/api/v1/platform/usage?tenantId=$tenantId", token = op).expect(200).get(0)
        assertThat(usage.get("activeStudents").asInt()).isEqualTo(2)
        val next = LocalDate.now().plusMonths(1).plusDays(2)
        assertThat(metering.bill(next)).isPositive()
        metering.bill(next)
        val invoice = call("GET", "/api/v1/platform/invoices?tenantId=$tenantId", token = op).expect(200).values().single()
        assertThat(invoice.get("amount").get("amountMinor").asLong()).isEqualTo(2 * 1500L)
        assertThat(call("GET", "/api/v1/subscription/invoices", token = owner).expect(200).values().single().get("id")).isEqualTo(invoice.get("id"))
        call("POST", "/api/v1/platform/invoices/${invoice.get("id").asString()}/settlement", mapOf("status" to "PAID"), op).expect(200)
    }

    @Test
    fun `university - register with a waitlist, letters and standing`() {
        val owner = onboard(operator(), "ob-uni", "UNIVERSITY", "+201000099020")
        val s = seeded(owner)
        val today = schoolToday()
        val term = terms(owner, s.yearId)
            .first { LocalDate.parse(it.get("endsOn").asString()) >= today }.get("id").asString()
        val doctor = createStaff(s, "د. هالة", "+201000099021")
        grantRole(owner, staffUser(owner, doctor), "teacher", "ASSIGNMENTS", doctor)
        val instructor = loginOtp("ob-uni", "+201000099021").first
        val course = call("POST", "/api/v1/university/courses", mapOf("departmentNodeId" to s.grades["MATH"], "code" to "math101", "title" to mapOf("ar" to "تفاضل 1"), "creditHours" to 3), owner).expect(201).get("id").asString()
        fun section(code: String, room: String? = null, day: Int = 1) = call(
            "POST", "/api/v1/university/sections",
            mapOf("courseId" to course, "termId" to term, "code" to code, "instructorId" to doctor, "capacity" to 1, "roomId" to room, "meetings" to listOf(mapOf("dayOfWeek" to day, "startsAt" to "09:00", "endsAt" to "10:30"))), owner,
        )
        val sec = section("01").expect(201).get("id").asString()
        assertThat(section("02").raw).contains("instructor-busy")

        val students = listOf("كريم سامي" to "+201000099022", "نورا حسن" to "+201000099023").map { (name, phone) ->
            val id = createStudent(s, name, birth = "2006-03-01")
            val role = call("GET", "/api/v1/roles", token = owner).expect(200).values().first { it.get("key").asString() == "student" }.get("id").asString()
            call("POST", "/api/v1/users", mapOf("displayName" to name, "phone" to phone, "personType" to "STUDENT", "personId" to id, "roles" to listOf(mapOf("roleId" to role, "scopeType" to "SELF", "scopeId" to id))), owner).expect(201)
            id to loginOtp("ob-uni", phone).first
        }
        fun register(token: String) = call("POST", "/api/v1/university/registrations", mapOf("sectionId" to sec), token, mapOf("Idempotency-Key" to key()))
        assertThat(register(students[0].second).raw).contains("registration-closed")
        val now = Instant.now()
        call("PUT", "/api/v1/university/registration-windows/$term", mapOf("opensAt" to now.minusSeconds(60), "closesAt" to now.plusSeconds(86_400), "withdrawUntil" to now.plusSeconds(172_800)), owner).expect(200)
        val first = register(students[0].second).expect(201)
        assertThat(first.get("status").asString()).isEqualTo("REGISTERED")
        assertThat(register(students[0].second).status).isEqualTo(409)
        val second = register(students[1].second).expect(201)
        assertThat(second.get("status").asString()).isEqualTo("WAITLISTED")
        assertThat(call("POST", "/api/v1/university/registrations/${first.get("id").asString()}/drop", token = students[1].second).status).isEqualTo(404)

        call("POST", "/api/v1/university/registrations/${first.get("id").asString()}/drop", token = students[0].second).expect(200)
        assertThat(call("GET", "/api/v1/university/registrations", token = students[1].second).expect(200).values().single().get("status").asString()).isEqualTo("REGISTERED")
        eventually { drain(); call("GET", "/api/v1/notifications", token = students[1].second).raw.contains("تفاضل 1") }

        val grades = listOf(mapOf("studentId" to students[1].first, "letter" to "B"))
        assertThat(call("POST", "/api/v1/university/sections/$sec/grades", grades, students[1].second).status).isEqualTo(403)
        call("POST", "/api/v1/university/sections/$sec/grades", grades, instructor).expect(200)
        val standing = call("GET", "/api/v1/university/students/${students[1].first}/standing", token = students[1].second).expect(200)
        assertThat(standing.get("cumulativeGpa").asDouble()).isEqualTo(3.0)
        assertThat(standing.get("creditsEarned").asDouble()).isEqualTo(3.0)
        assertThat(standing.get("standing").asString()).isEqualTo("GOOD")
        assertThat(call("GET", "/api/v1/university/students/${students[1].first}/standing", token = students[0].second).status).isEqualTo(404)
    }

    @Test
    fun `tutoring centre - offer, book and check in`() {
        val op = operator()
        val owner = onboard(op, "ob-tutor", "TUTORING", "+201000099030")
        val s = seeded(owner)
        assertThat(s.subjects.keys).contains("MATH", "PHY")
        val c = Center(s.copy(grades = s.grades + ("G1" to s.grades.getValue("G9"))), "ob-tutor", createStaff(s, "أ. حسن", "+201000099031", listOf("MATH")))
        val session = session(c, offering(c, price = 10_000, capacity = 5).get("id").asString(), Instant.now().plusSeconds(1800)).get("id").asString()
        val learner = registerLearner("ob-tutor", "+201000099032", "هاني فؤاد", schoolToday().minusYears(20))
        val booking = book(learner, session, payAt = "CENTER").expect(201).get("id").asString()
        assertThat(call("GET", "/api/v1/tutoring/bookings/$booking", token = owner).expect(200).get("status").asString()).isIn("HELD", "CONFIRMED")

        // The code is now taken, and so is the platform's own; a template must match the type.
        fun again(code: String, template: String? = null) = call(
            "POST", "/api/v1/platform/tenants",
            mapOf("code" to code, "name" to mapOf("ar" to "أخرى"), "institutionType" to "TUTORING", "templateKey" to template, "ownerName" to "x", "ownerPhone" to "+201000099039", "planId" to plan(op).get("id").asString()),
            op, mapOf("Idempotency-Key" to key()),
        )
        assertThat(again("ob-tutor").status).isEqualTo(409)
        assertThat(again("taallam-platform").status).isEqualTo(409)
        assertThat(again("ob-other", "nursery-basic").raw).contains("template-mismatch")

        // A suspended institution cannot sign in; its modules stay within its plan.
        val id = tenancy.findTenantIdByCode("ob-tutor").toString()
        assertThat(call("PUT", "/api/v1/platform/tenants/$id/feature-flags", mapOf("ai" to true), op).raw).contains("not-in-plan")
        call("PATCH", "/api/v1/platform/tenants/$id", mapOf("status" to "SUSPENDED"), op).expect(200)
        assertThat(call("POST", "/api/v1/auth/otp/request", mapOf("tenantCode" to "ob-tutor", "destination" to "+201000099030")).raw).contains("tenant-suspended")
        call("PATCH", "/api/v1/platform/tenants/$id", mapOf("status" to "ACTIVE"), op).expect(200)
        loginOtp("ob-tutor", "+201000099030")
        assertThat(call("GET", "/api/v1/platform/tenants?q=ob-tutor", token = op).expect(200).get("items").values().single().get("status").asString()).isEqualTo("ACTIVE")
        assertThat(call("GET", "/api/v1/dashboards/platform", token = op).expect(200).get("widgets")).isNotEmpty()

        // An institution's owner holds "*", which is not a key to the platform.
        listOf("/api/v1/platform/tenants", "/api/v1/platform/plans", "/api/v1/platform/usage", "/api/v1/platform/invoices").forEach { assertThat(call("GET", it, token = owner).status).describedAs(it).isEqualTo(403) }
        assertThat(call("GET", "/api/v1/dashboards/platform", token = owner).status).isIn(403, 404)
    }
}
