package app.taallam

import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.SchoolTest
import com.google.zxing.BinaryBitmap
import com.google.zxing.RGBLuminanceSource
import com.google.zxing.common.HybridBinarizer
import com.google.zxing.qrcode.QRCodeReader
import org.apache.pdfbox.Loader
import org.apache.pdfbox.pdmodel.graphics.image.PDImageXObject
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

class PeopleIT : SchoolTest() {
    @Autowired lateinit var tx: TenantTransactions
    @Autowired lateinit var jdbc: JdbcTemplate

    @Test
    fun `a parent sees only the children they may view`() {
        val tenant = provision("people-alpha", "+201000005001")
        val (token, _) = loginOtp("people-alpha", "+201000005001")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val mine = createStudent(s, "ابني")
        val other = createStudent(s, "ابن الجيران")
        call(
            "POST", "/api/v1/students/$mine/guardians",
            mapOf("guardian" to mapOf("fullName" to mapOf("ar" to "الأب"), "phone" to "01005005001"), "relation" to "FATHER", "isPrimary" to true),
            token,
        ).expect(201)
        // The same phone in another format resolves to the same guardian (de-duplication by phone).
        val link2 = call(
            "POST", "/api/v1/students/$other/guardians",
            mapOf("guardian" to mapOf("fullName" to mapOf("ar" to "اسم آخر"), "phone" to "+201005005001"), "relation" to "UNCLE", "canView" to false),
            token,
        ).expect(201)
        assertThat(link2.get("guardian").get("fullName").get("ar").asString()).isEqualTo("الأب")

        val (parent, _) = loginOtp("people-alpha", "+201005005001")
        val children = call("GET", "/api/v1/me/children", token = parent).expect(200)
        assertThat(children.values().map { it.get("id").asString() }).containsExactly(mine)
        assertThat(call("GET", "/api/v1/students/$mine", token = parent).status).isEqualTo(200)
        assertThat(call("GET", "/api/v1/students/$other", token = parent).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/students", token = parent).expect(200).get("items").size()).isEqualTo(1)
        // Parents cannot read medical notes or other guardians.
        assertThat(call("GET", "/api/v1/students/$mine/medical", token = parent).status).isEqualTo(403)
        assertThat(call("GET", "/api/v1/guardians", token = parent).status).isEqualTo(403)
        assertThat(tenant).isNotNull()
    }

    @Test
    fun `medical notes are encrypted at rest and audited`() {
        val tenant = provision("people-beta", "+201000005002")
        val (token, _) = loginOtp("people-beta", "+201000005002")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val st = createStudent(s, "طالب")
        call(
            "PUT", "/api/v1/students/$st/medical",
            mapOf(
                "bloodType" to "O+", "allergies" to "حساسية من الفول السوداني", "alertSummary" to "حساسية طعام",
                "emergencyContacts" to listOf(mapOf("name" to "الأم", "phone" to "01006006006", "relation" to "MOTHER")),
            ),
            token,
        ).expect(200)
        val back = call("GET", "/api/v1/students/$st/medical", token = token).expect(200)
        assertThat(back.get("allergies").asString()).isEqualTo("حساسية من الفول السوداني")
        assertThat(back.get("emergencyContacts").get(0).get("phone").asString()).isEqualTo("+201006006006")

        val stored = tx.asSystem(UUID.fromString(tenant.toString())) {
            jdbc.queryForMap("select allergies_enc, emergency_contacts_enc, alert_summary from people.medical_profile where student_id = ?", UUID.fromString(st))
        }
        assertThat(stored["allergies_enc"].toString()).doesNotContain("الفول").isNotBlank()
        assertThat(stored["emergency_contacts_enc"].toString()).doesNotContain("01006006006")
        assertThat(stored["alert_summary"]).isEqualTo("حساسية طعام")

        val summary = call("GET", "/api/v1/students?limit=10", token = token).expect(200).get("items").get(0)
        assertThat(summary.get("hasMedicalAlert").asBoolean()).isTrue()
        val audit = call("GET", "/api/v1/audit-events?limit=200", token = token).expect(200)
        assertThat(audit.get("items").values().map { it.get("action").asString() }).contains("people.medical.update", "people.medical.view")
    }

    @Test
    fun `id card QR decodes to a signed payload the API verifies`() {
        provision("people-gamma", "+201000005003")
        val (token, _) = loginOtp("people-gamma", "+201000005003")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val st = createStudent(s, "حامل البطاقة")
        enroll(s, st, "G1-A", LocalDate.parse("2026-09-01"))

        val data = call("GET", "/api/v1/students/$st/id-card", token = token).expect(200)
        assertThat(data.get("qrPayload").asString()).startsWith("TA1.")

        val (status, pdf) = getBytes("/api/v1/students/$st/id-card?format=PDF", token)
        assertThat(status).isEqualTo(200)
        // These are clean images, not photographs: the detector for photographs now and then mistakes data for a marker, so it stays out.
        val payload = Loader.loadPDF(pdf).use { doc ->
            val page = doc.getPage(0)
            val name = page.resources.xObjectNames.first()
            val image = (page.resources.getXObject(name) as PDImageXObject).image
            val pixels = image.getRGB(0, 0, image.width, image.height, null, 0, image.width)
            QRCodeReader().decode(BinaryBitmap(HybridBinarizer(RGBLuminanceSource(image.width, image.height, pixels))), mapOf(com.google.zxing.DecodeHintType.PURE_BARCODE to true)).text
        }
        assertThat(payload).startsWith("TA1.")
        // The image used by the mobile apps carries the same signed payload.
        val (pngStatus, png) = getBytes("/api/v1/students/$st/id-card?format=PNG", token)
        assertThat(pngStatus).isEqualTo(200)
        val img = javax.imageio.ImageIO.read(java.io.ByteArrayInputStream(png))
        val fromPng = QRCodeReader().decode(
            BinaryBitmap(HybridBinarizer(RGBLuminanceSource(img.width, img.height, img.getRGB(0, 0, img.width, img.height, null, 0, img.width)))),
            mapOf(com.google.zxing.DecodeHintType.PURE_BARCODE to true),
        ).text
        // The PNG is signed when rendered, so its issue time may differ from [payload] by a second: it must verify as the same student.
        fun claims(p: String) = json.readTree(java.util.Base64.getUrlDecoder().decode(p.split(".")[1])).let { n -> listOf("t", "s", "c").map { n.get(it).asString() } }
        assertThat(claims(fromPng)).isEqualTo(claims(payload))
        assertThat(call("POST", "/api/v1/id-cards/verify", mapOf("payload" to fromPng), token).expect(200).get("id").asString()).isEqualTo(st)
        val holder = call("POST", "/api/v1/id-cards/verify", mapOf("payload" to payload), token).expect(200)
        assertThat(holder.get("id").asString()).isEqualTo(st)
        assertThat(holder.get("className").get("ar").asString()).isEqualTo("G1 A")

        // Tampering breaks the signature; a card of another institution is rejected.
        val parts = payload.split('.')
        val forged = "TA1.${parts[1].reversed()}.${parts[2]}"
        assertThat(call("POST", "/api/v1/id-cards/verify", mapOf("payload" to forged), token).expect(422).get("code").asString()).isEqualTo("invalid-card")
        provision("people-gamma2", "+201000005013")
        val (other, _) = loginOtp("people-gamma2", "+201000005013")
        assertThat(call("POST", "/api/v1/id-cards/verify", mapOf("payload" to payload), other).status).isEqualTo(422)
    }

    @Test
    fun `admission moves from application to enrolled student`() {
        provision("people-delta", "+201000005004")
        val (token, _) = loginOtp("people-delta", "+201000005004")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val stages = call("GET", "/api/v1/admissions/stages", token = token).expect(200).values().associate { it.get("key").asString() to it.get("id").asString() }
        assertThat(stages.keys).containsExactly("application", "interview", "accepted", "enrolled", "rejected")
        val app = call(
            "POST", "/api/v1/admissions/applications",
            mapOf(
                "branchId" to s.branchId, "academicYearId" to s.yearId, "targetGradeNodeId" to s.grades["G1"],
                "applicant" to mapOf("branchId" to s.branchId, "fullName" to mapOf("ar" to "متقدم جديد"), "birthDate" to "2020-02-02", "gender" to "FEMALE", "nationalId" to "32002020100023"),
                "guardian" to mapOf("fullName" to mapOf("ar" to "ولية الأمر"), "phone" to "01207007007"),
            ),
            token,
        ).expect(201)
        assertThat(app.get("number").asString()).matches("APP-\\d{2}-00001")
        val id = app.get("id").asString()
        // Enrolling before acceptance is refused.
        assertThat(call("POST", "/api/v1/admissions/applications/$id/enroll", mapOf("classSectionId" to s.classes["G1-A"]), token).status).isEqualTo(409)

        val interviewer = createStaff(s, "مسؤول القبول", "+201000005104")
        call("POST", "/api/v1/admissions/applications/$id/interviews", mapOf("at" to Instant.now().plusSeconds(86_400), "interviewerId" to interviewer), token).expect(201)
        call("POST", "/api/v1/admissions/applications/$id/transition", mapOf("toStageId" to stages["accepted"], "note" to "ممتاز"), token).expect(200)
        val student = call("POST", "/api/v1/admissions/applications/$id/enroll", mapOf("classSectionId" to s.classes["G1-A"]), token).expect(200)
        assertThat(student.get("status").asString()).isEqualTo("ACTIVE")
        assertThat(student.get("currentEnrollment").get("classSectionId").asString()).isEqualTo(s.classes["G1-A"])
        assertThat(student.get("guardians").get(0).get("guardian").get("phone").asString()).isEqualTo("+201207007007")
        assertThat(student.get("nationalIdMasked").asString()).endsWith("0023")

        val list = call("GET", "/api/v1/admissions/applications?stageId=${stages["enrolled"]}", token = token).expect(200)
        assertThat(list.get("items").get(0).get("status").asString()).isEqualTo("ENROLLED")
    }

    @Test
    fun `lifecycle changes keep enrollment history`() {
        provision("people-epsilon", "+201000005005")
        val (token, _) = loginOtp("people-epsilon", "+201000005005")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val st = createStudent(s, "طالب منقول")
        enroll(s, st, "G1-A", LocalDate.parse("2026-09-01"))
        // A second open enrollment is refused.
        assertThat(call("POST", "/api/v1/students/$st/enrollments", mapOf("academicYearId" to s.yearId, "classSectionId" to s.classes["G1-B"], "enrolledOn" to "2026-10-01"), token).status).isEqualTo(409)

        call("POST", "/api/v1/students/$st/lifecycle", mapOf("action" to "TRANSFER_CLASS", "effectiveOn" to "2026-11-01", "targetClassId" to s.classes["G1-B"]), token).expect(200)
        val oct = call("GET", "/api/v1/classes/${s.classes["G1-A"]}/students?asOf=2026-10-15", token = token).expect(200)
        assertThat(oct.values().map { it.get("id").asString() }).containsExactly(st)
        val nov = call("GET", "/api/v1/classes/${s.classes["G1-B"]}/students?asOf=2026-11-15", token = token).expect(200)
        assertThat(nov.values().map { it.get("id").asString() }).containsExactly(st)

        val withdrawn = call("POST", "/api/v1/students/$st/lifecycle", mapOf("action" to "WITHDRAW", "effectiveOn" to "2026-12-01", "reason" to "انتقال سكن"), token).expect(200)
        assertThat(withdrawn.get("status").asString()).isEqualTo("WITHDRAWN")
        val history = call("GET", "/api/v1/students/$st/enrollments", token = token).expect(200).values()
        assertThat(history.map { it.get("status").asString() }).containsExactly("WITHDRAWN", "ENROLLED")
        assertThat(history.first().get("leftOn").asString()).isEqualTo("2026-12-01")
    }

    @Test
    fun `year-end rollover previews then promotes, retains and graduates atomically`() {
        provision("people-zeta", "+201000005006")
        val (token, _) = loginOtp("people-zeta", "+201000005006")
        val s = setupSchool(token, gradeCodes = setOf("G11", "G12"), subjectCodes = setOf("MATH"))
        val a = createStudent(s, "طالب الحادي عشر أ").also { enroll(s, it, "G11-B", LocalDate.parse("2026-09-01")) }
        val b = createStudent(s, "طالب الحادي عشر ب").also { enroll(s, it, "G11-A", LocalDate.parse("2026-09-01")) }
        val c = createStudent(s, "طالب الثاني عشر").also { enroll(s, it, "G12-C", LocalDate.parse("2026-09-01")) }
        val next = call(
            "POST", "/api/v1/academic-years",
            mapOf("branchId" to s.branchId, "name" to mapOf("ar" to "2027/2028"), "startsOn" to "2027-09-01", "endsOn" to "2028-06-30"),
            token,
        ).expect(201).get("id").asString()
        val body = mapOf("targetAcademicYearId" to next, "dryRun" to true, "exceptions" to listOf(mapOf("studentId" to b, "action" to "RETAIN")))

        val preview = call("POST", "/api/v1/academic-years/${s.yearId}/rollover", body, token).expect(202)
        val report = awaitJob(token, preview.get("id").asString()).get("result")
        assertThat(report.get("counts").get("PROMOTE").asInt()).isEqualTo(1)
        assertThat(report.get("counts").get("RETAIN").asInt()).isEqualTo(1)
        assertThat(report.get("counts").get("GRADUATE").asInt()).isEqualTo(1)
        val planned = report.get("items").values().associate { it.get("studentId").asString() to it.get("toClassCode")?.takeIf { n -> !n.isNull }?.asString() }
        assertThat(planned[a]).isEqualTo("G12-B")
        assertThat(planned[b]).isEqualTo("G11-A")
        assertThat(call("GET", "/api/v1/classes?academicYearId=$next", token = token).expect(200).size()).isZero()

        val run = call("POST", "/api/v1/academic-years/${s.yearId}/rollover", body + ("dryRun" to false), token).expect(202)
        assertThat(awaitJob(token, run.get("id").asString()).get("status").asString()).isEqualTo("SUCCEEDED")
        val years = call("GET", "/api/v1/academic-years", token = token).expect(200).values().associate { it.get("id").asString() to it.get("status").asString() }
        assertThat(years).containsEntry(next, "ACTIVE").containsEntry(s.yearId, "CLOSED")
        val newClasses = call("GET", "/api/v1/classes?academicYearId=$next", token = token).expect(200).values().associate { it.get("code").asString() to it.get("id").asString() }
        assertThat(newClasses).hasSize(6)
        assertThat(call("GET", "/api/v1/students/$a", token = token).expect(200).get("currentEnrollment").get("classSectionId").asString()).isEqualTo(newClasses["G12-B"])
        assertThat(call("GET", "/api/v1/students/$b", token = token).expect(200).get("currentEnrollment").get("classSectionId").asString()).isEqualTo(newClasses["G11-A"])
        val graduate = call("GET", "/api/v1/students/$c", token = token).expect(200)
        assertThat(graduate.get("status").asString()).isEqualTo("GRADUATED")
        val oldEnrollments = call("GET", "/api/v1/students/$a/enrollments", token = token).expect(200).values().map { it.get("status").asString() }
        assertThat(oldEnrollments).containsExactly("ENROLLED", "PROMOTED")
    }
}
