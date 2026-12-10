package app.taallam

import app.taallam.testsupport.School
import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/**
 * AT-3.2: a teacher marks a student absent → the parent receives in-app + push (fake FCM) after the delay window; a
 * correction within the window suppresses it. Also QR scans, excuses, staff check-in and offline attendance ops.
 */
class AbsenceNotificationIT : SchoolTest() {

    private data class Class(val s: School, val teacher: String, val teacherToken: String, val students: List<String>, val parents: List<String>)

    /** G1-A with three students, each with a guardian (parent phones +2010<base>1..3) and a MATH teacher. */
    private fun school(code: String, base: Int): Class {
        provision(code, "+20100000$base")
        val (token, _) = loginOtp(code, "+20100000$base")
        val today = schoolToday()
        val s = setupSchool(token, yearStart = today.minusDays(30), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val names = listOf("يوسف", "مريم", "عمر")
        val students = names.map { createStudent(s, it).also { id -> enroll(s, id, "G1-A", today.minusDays(30)) } }
        val parents = students.mapIndexed { i, id ->
            val phone = "+2010${base}000${i + 1}"
            call("POST", "/api/v1/students/$id/guardians", mapOf("guardian" to mapOf("fullName" to mapOf("ar" to "ولي أمر ${names[i]}"), "phone" to phone), "relation" to "FATHER", "isPrimary" to true), token)
                .expect(201)
            phone
        }
        val teacher = createStaff(s, "المعلمة سلمى", "+2010${base}0009", listOf("MATH"))
        call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to s.yearId, "teacherId" to teacher, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes["G1-A"], "validFrom" to today.minusDays(30)),
            token,
        ).expect(201)
        val userId = call("GET", "/api/v1/staff/$teacher", token = token).expect(200).get("userId").asString()
        grantRole(token, userId, "teacher", "ASSIGNMENTS", teacher)
        val (teacherToken, _) = loginOtp(code, "+2010${base}0009")
        return Class(s, teacher, teacherToken, students, parents)
    }

    private fun session(c: Class, statuses: List<String>, day: LocalDate = schoolToday()) = mapOf(
        "classSectionId" to c.s.classes.getValue("G1-A"), "onDate" to day, "mode" to "DAILY",
        "records" to c.students.zip(statuses).map { (id, st) -> mapOf("studentId" to id, "status" to st) },
    )

    @Test
    fun `absence reaches the parent after the delay and a correction suppresses it`() {
        val c = school("abs-alpha", 8001)
        val (parent1, _) = loginOtp("abs-alpha", c.parents[0])
        call("POST", "/api/v1/devices", mapOf("deviceId" to "phone-1", "platform" to "ANDROID", "pushToken" to "fcm-token-parent-1"), parent1).expect(204)

        val submitted = call("POST", "/api/v1/attendance/sessions", session(c, listOf("ABSENT", "ABSENT", "ABSENT")), c.teacherToken).expect(201)
        val recordOf = submitted.get("records").values().associate { it.get("studentId").asString() to it }
        // Within the window the teacher corrects student 2 (they were in the library).
        val r2 = recordOf.getValue(c.students[1])
        call("PATCH", "/api/v1/attendance/records/${r2.get("id").asString()}", mapOf("status" to "PRESENT"), c.teacherToken, mapOf("If-Match" to "\"${r2.get("version").asLong()}\"")).expect(200)

        // Nothing goes out before the delay.
        releaseDelayed(Instant.now().plus(Duration.ofMinutes(1)))
        assertThat(call("GET", "/api/v1/notifications", token = parent1).expect(200).get("items").values()).isEmpty()

        // After the delay: students 1 and 3 are still absent.
        releaseDelayed(Instant.now().plus(Duration.ofMinutes(4)))
        val inbox = call("GET", "/api/v1/notifications", token = parent1).expect(200)
        val note = inbox.get("items").values().single()
        assertThat(note.get("eventKey").asString()).isEqualTo("attendance.student-absent")
        assertThat(note.get("category").asString()).isEqualTo("ATTENDANCE")
        assertThat(note.get("title").asString()).contains("يوسف")
        assertThat(inbox.get("unreadCount").asInt()).isEqualTo(1)
        // Parent 1 has the app: push. Parent 3 has not: SMS. Parent 2 gets nothing (corrected).
        eventually { pushes.sent.any { it.token == "fcm-token-parent-1" } && sms.sent.any { it.first == c.parents[2] } }
        val push = pushes.sent.single { it.token == "fcm-token-parent-1" }
        assertThat(push.data["deepLink"]).isEqualTo("taallam://students/${c.students[0]}/attendance")
        assertThat(sms.sent.single { it.first == c.parents[2] }.second).contains("عمر")
        assertThat(sms.sent.none { it.first == c.parents[0] || it.first == c.parents[1] }).isTrue()
        val (parent2, _) = loginOtp("abs-alpha", c.parents[1])
        assertThat(call("GET", "/api/v1/notifications", token = parent2).expect(200).get("items").values()).isEmpty()

        // Redelivery and re-marking the same day do not notify twice.
        call("POST", "/api/v1/attendance/sessions", session(c, listOf("ABSENT", "PRESENT", "ABSENT")), c.teacherToken).expect(201)
        releaseDelayed(Instant.now().plus(Duration.ofMinutes(10)))
        assertThat(call("GET", "/api/v1/notifications", token = parent1).expect(200).get("items").values()).hasSize(1)

        call("POST", "/api/v1/notifications/read", mapOf("all" to true), parent1).expect(204)
        assertThat(call("GET", "/api/v1/notifications?unreadOnly=true", token = parent1).expect(200).get("unreadCount").asInt()).isZero()
    }

    @Test
    fun `excuses, QR arrival and data scope`() {
        val c = school("abs-beta", 8002)
        val token = c.s.token
        call("POST", "/api/v1/attendance/sessions", session(c, listOf("ABSENT", "ABSENT", "PRESENT")), c.teacherToken).expect(201)

        // Parent 1 sends an excuse for today: the absence becomes EXCUSED and the alert is cancelled.
        val (parent1, _) = loginOtp("abs-beta", c.parents[0])
        val today = schoolToday()
        call("POST", "/api/v1/attendance/excuses", mapOf("studentId" to c.students[0], "from" to today, "to" to today, "reason" to "موعد طبيب"), parent1).expect(201)
        // A parent cannot excuse someone else's child.
        assertThat(call("POST", "/api/v1/attendance/excuses", mapOf("studentId" to c.students[1], "from" to today, "to" to today, "reason" to "x"), parent1).status).isEqualTo(404)

        // Student 2 arrives and is scanned at the gate: absent becomes late, so no alert either.
        val card = call("GET", "/api/v1/students/${c.students[1]}/id-card?format=JSON", token = token).expect(200)
        val scanned = call("POST", "/api/v1/attendance/scan", mapOf("qrPayload" to card.get("qrPayload").asString(), "scannedAt" to Instant.now()), token).expect(200)
        assertThat(scanned.get("status").asString()).isEqualTo("LATE")
        assertThat(scanned.get("source").asString()).isEqualTo("QR")
        assertThat(call("POST", "/api/v1/attendance/scan", mapOf("qrPayload" to "TA1.forged.sig", "scannedAt" to Instant.now()), token).body!!.get("code").asString())
            .isEqualTo("invalid-card")

        // Other tests in this class may release their own alerts here: check only this school's parents.
        releaseDelayed(Instant.now().plus(Duration.ofMinutes(10)))
        val (parent2, _) = loginOtp("abs-beta", c.parents[1])
        assertThat(call("GET", "/api/v1/notifications", token = parent1).expect(200).get("items").values()).isEmpty()
        assertThat(call("GET", "/api/v1/notifications", token = parent2).expect(200).get("items").values()).isEmpty()

        val sessions = call("GET", "/api/v1/attendance/sessions?classId=${c.s.classes["G1-A"]}&from=$today&to=$today", token = token).expect(200).values()
        val statuses = sessions.single().get("records").values().associate { it.get("studentId").asString() to it.get("status").asString() }
        assertThat(statuses).containsEntry(c.students[0], "EXCUSED").containsEntry(c.students[1], "LATE").containsEntry(c.students[2], "PRESENT")

        // A parent sees only their own child's row.
        val parentView = call("GET", "/api/v1/attendance/sessions?from=$today&to=$today", token = parent1).expect(200).values()
        assertThat(parentView.single().get("records").values().map { it.get("studentId").asString() }).containsExactly(c.students[0])

        val summary = call("GET", "/api/v1/attendance/summary?classId=${c.s.classes["G1-A"]}&from=$today&to=$today", token = token).expect(200).values()
            .associateBy { it.get("studentId").asString() }
        assertThat(summary.getValue(c.students[0]).get("excused").asInt()).isEqualTo(1)
        assertThat(summary.getValue(c.students[0]).get("attendanceRate").isNull).isTrue()
        assertThat(summary.getValue(c.students[1]).get("late").asInt()).isEqualTo(1)
        assertThat(summary.getValue(c.students[1]).get("attendanceRate").asDouble()).isEqualTo(1.0)

        // A teacher who does not teach the class cannot take its attendance; nobody records tomorrow.
        val stranger = createStaff(c.s, "معلم آخر", "+201080020008", listOf("MATH"))
        val strangerUser = call("GET", "/api/v1/staff/$stranger", token = token).expect(200).get("userId").asString()
        grantRole(token, strangerUser, "teacher", "ASSIGNMENTS", stranger)
        val (strangerToken, _) = loginOtp("abs-beta", "+201080020008")
        assertThat(call("POST", "/api/v1/attendance/sessions", session(c, listOf("PRESENT", "PRESENT", "PRESENT")), strangerToken).status).isEqualTo(404)
        assertThat(call("POST", "/api/v1/attendance/sessions", session(c, listOf("PRESENT", "PRESENT", "PRESENT"), today.plusDays(1)), c.teacherToken).body!!.get("code").asString())
            .isEqualTo("future-date")
    }

    @Test
    fun `admin corrections win over late teacher edits and offline ops replay once`() {
        val c = school("abs-gamma", 8003)
        val token = c.s.token
        val first = call("POST", "/api/v1/attendance/sessions", session(c, listOf("PRESENT", "PRESENT", "PRESENT")), c.teacherToken).expect(201)
        val r1 = first.get("records").values().first { it.get("studentId").asString() == c.students[0] }

        // The office corrects student 1 to ABSENT: the record is locked against teachers.
        call("PATCH", "/api/v1/attendance/records/${r1.get("id").asString()}", mapOf("status" to "ABSENT"), token).expect(200)
        assertThat(call("PATCH", "/api/v1/attendance/records/${r1.get("id").asString()}", mapOf("status" to "PRESENT"), c.teacherToken).body!!.get("code").asString())
            .isEqualTo("record-locked")
        // Stale If-Match → 412.
        assertThat(call("PATCH", "/api/v1/attendance/records/${r1.get("id").asString()}", mapOf("status" to "LATE"), token, mapOf("If-Match" to "\"0\"")).status).isEqualTo(412)

        // Offline ops from the teacher's phone.
        val op1 = UUID.randomUUID().toString()
        val submitOp = mapOf(
            "opId" to op1, "type" to "attendance.submit", "createdAt" to Instant.now(),
            "payload" to session(c, listOf("PRESENT", "ABSENT", "PRESENT")),
        )
        val updateOp = mapOf(
            "opId" to UUID.randomUUID().toString(), "type" to "attendance.update", "createdAt" to Instant.now(),
            "payload" to mapOf("recordId" to r1.get("id").asString(), "status" to "PRESENT"),
        )
        val forbiddenOp = mapOf("opId" to UUID.randomUUID().toString(), "type" to "payment.cash", "createdAt" to Instant.now(), "payload" to mapOf<String, Any>())
        val results = call("POST", "/api/v1/sync/ops", listOf(submitOp, updateOp, forbiddenOp), c.teacherToken).expect(200).values().toList()
        assertThat(results.map { it.get("status").asString() }).containsExactly("APPLIED", "CONFLICT", "REJECTED")
        assertThat(results[1].get("serverVersion").get("status").asString()).isEqualTo("ABSENT") // the admin's value stands
        assertThat(results[2].get("problem").get("code").asString()).isIn("unsupported-op", "forbidden")

        // Replaying the batch (lost response) answers DUPLICATE with the first outcome.
        val replay = call("POST", "/api/v1/sync/ops", listOf(submitOp), c.teacherToken).expect(200).values()
        assertThat(replay.single().get("status").asString()).isEqualTo("DUPLICATE")
        assertThat(replay.single().get("result").get("records").values()).hasSize(3)
        val today = schoolToday()
        val records = call("GET", "/api/v1/attendance/sessions?classId=${c.s.classes["G1-A"]}&from=$today&to=$today", token = token).expect(200).values().single()
            .get("records").values().associate { it.get("studentId").asString() to it.get("status").asString() }
        assertThat(records).containsEntry(c.students[0], "ABSENT").containsEntry(c.students[1], "ABSENT")

        // Rosters for offline use.
        val rosters = call("GET", "/api/v1/sync/rosters", token = c.teacherToken).expect(200)
        val roster = rosters.get("items").values().single()
        assertThat(roster.get("students").values().map { it.get("id").asString() }).containsExactlyInAnyOrderElementsOf(c.students)
        assertThat(call("GET", "/api/v1/sync/rosters?since=${rosters.get("nextCursor").asString()}", token = c.teacherToken).expect(200).get("items").values()).isEmpty()

        // Staff check-in: own record; others only by the office.
        val checkIn = call("POST", "/api/v1/staff-attendance", mapOf("direction" to "IN"), c.teacherToken).expect(200)
        assertThat(checkIn.get("staffId").asString()).isEqualTo(c.teacher)
        assertThat(checkIn.get("checkIn").isNull).isFalse()
        call("POST", "/api/v1/staff-attendance", mapOf("direction" to "OUT"), c.teacherToken).expect(200)
        val other = createStaff(c.s, "موظف", "+201080030007")
        assertThat(call("POST", "/api/v1/staff-attendance", mapOf("staffId" to other, "direction" to "IN"), c.teacherToken).status).isEqualTo(403)
        call("POST", "/api/v1/staff-attendance", mapOf("staffId" to other, "direction" to "IN"), token).expect(200)
        val list = call("GET", "/api/v1/staff-attendance?from=$today&to=$today", token = token).expect(200).values()
        assertThat(list.map { it.get("staffId").asString() }).containsExactlyInAnyOrder(c.teacher, other)
        assertThat(list.first { it.get("staffId").asString() == c.teacher }.get("checkOut").isNull).isFalse()
    }
}
