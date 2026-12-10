package app.taallam

import app.taallam.testsupport.School
import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.nio.charset.StandardCharsets
import java.time.DayOfWeek
import java.time.LocalDate

/**
 * AT-3.1: scheduling a teacher, a room or a class twice in one slot returns 409 `schedule-conflict` listing the clash;
 * a valid full week for 6 classes publishes. Also: calendar views with substitutions and holidays, iCal, offline sync.
 */
class TimetableConflictIT : SchoolTest() {
    private val schoolDays = listOf(7, 1, 2, 3, 4) // Sunday to Thursday (ISO numbers)
    private val subjects = listOf("ARB", "ENG", "MATH", "SCI", "REL", "ART")

    private data class Week(
        val s: School, val timetableId: String, val slots: Map<Pair<Int, Int>, String>, val teachers: List<String>, val rooms: List<String>,
        val classCodes: List<String>, val spareTeacher: String,
    )

    /** Six classes, six teachers, six rooms; teacher (class + day + period) mod 6 makes every slot conflict-free. */
    private fun week(code: String, phoneBase: Int): Week {
        provision(code, "+20100000$phoneBase")
        val (token, _) = loginOtp(code, "+20100000$phoneBase")
        val today = LocalDate.now()
        val s = setupSchool(token, yearStart = today.minusDays(30), yearEnd = today.plusDays(300), gradeCodes = setOf("G1", "G2"), subjectCodes = subjects.toSet())
        val slotsBody = schoolDays.flatMap { day ->
            (1..6).map { p -> mapOf("dayOfWeek" to day, "periodNo" to p, "startsAt" to "%02d:00".format(7 + p), "endsAt" to "%02d:45".format(7 + p)) } +
                mapOf("dayOfWeek" to day, "periodNo" to 0, "startsAt" to "07:30", "endsAt" to "07:50", "isBreak" to true)
        }
        val template = call("POST", "/api/v1/period-templates", mapOf("branchId" to s.branchId, "name" to mapOf("ar" to "اليوم الدراسي"), "slots" to slotsBody), token).expect(201)
        val slots = template.get("slots").values().associate { (it.get("dayOfWeek").asInt() to it.get("periodNo").asInt()) to it.get("id").asString() }
        val teachers = (0 until 6).map { createStaff(s, "معلم $it", "+2010$phoneBase%04d".format(it + 1), subjects) }
        val spare = createStaff(s, "معلم احتياط", "+2010$phoneBase%04d".format(9), subjects)
        val rooms = (0 until 6).map {
            call("POST", "/api/v1/rooms", mapOf("branchId" to s.branchId, "code" to "R$it", "name" to mapOf("ar" to "قاعة $it"), "kind" to "CLASSROOM", "capacity" to 30), token)
                .expect(201).get("id").asString()
        }
        val timetable = call(
            "POST", "/api/v1/timetables",
            mapOf("branchId" to s.branchId, "academicYearId" to s.yearId, "periodTemplateId" to template.get("id").asString(), "effectiveFrom" to today.minusDays(30)),
            token,
        ).expect(201)
        assertThat(timetable.get("status").asString()).isEqualTo("DRAFT")
        val classCodes = listOf("G1-A", "G1-B", "G1-C", "G2-A", "G2-B", "G2-C")
        return Week(s, timetable.get("id").asString(), slots, teachers, rooms, classCodes, spare)
    }

    private fun entry(w: Week, day: Int, period: Int, classIndex: Int, teacher: String = w.teachers[(classIndex + day + period) % 6], room: String? = w.rooms[classIndex]) =
        mapOf(
            "periodSlotId" to w.slots.getValue(day to period), "classSectionId" to w.s.classes.getValue(w.classCodes[classIndex]),
            "subjectId" to w.s.subjects.getValue(subjects[(classIndex + period) % 6]), "teacherId" to teacher, "roomId" to room,
        )

    private fun fullWeek(w: Week) = schoolDays.flatMap { day -> (1..6).flatMap { p -> (0 until 6).map { c -> entry(w, day, p, c) } } }

    @Test
    fun `double booking is refused and a full week publishes`() {
        val w = week("tt-alpha", 7001)
        val token = w.s.token
        val all = fullWeek(w)
        assertThat(all).hasSize(180)

        // Dry run over the whole week: no hard conflicts.
        val dry = call("POST", "/api/v1/timetables/${w.timetableId}/conflicts", all, token).expect(200)
        assertThat(dry.values().filter { it.get("severity").asString() == "ERROR" }).isEmpty()
        all.forEach { call("POST", "/api/v1/timetables/${w.timetableId}/entries", it, token).expect(201) }

        val first = all.first()
        val existing = call("GET", "/api/v1/timetables/${w.timetableId}/entries", token = token).expect(200).values()
            .first { it.get("periodSlotId").asString() == first["periodSlotId"] && it.get("classSectionId").asString() == first["classSectionId"] }

        // Teacher twice in a slot (another class, another room).
        val teacherClash = call("POST", "/api/v1/timetables/${w.timetableId}/entries", first + mapOf("classSectionId" to w.s.classes.getValue("G1-B"), "roomId" to null), token)
        assertConflict(teacherClash, "TEACHER", first["teacherId"] as String)
        // Room twice in a slot.
        val roomClash = call("POST", "/api/v1/timetables/${w.timetableId}/entries", first + mapOf("teacherId" to w.spareTeacher, "classSectionId" to w.s.classes.getValue("G1-B")), token)
        assertConflict(roomClash, "ROOM", first["roomId"] as String)
        // Class twice in a slot.
        val classClash = call("POST", "/api/v1/timetables/${w.timetableId}/entries", first + mapOf("teacherId" to w.spareTeacher, "roomId" to null), token)
        assertConflict(classClash, "CLASS", first["classSectionId"] as String)
        assertThat(classClash.body!!.get("conflicts").get(0).get("existingEntryId").asString()).isEqualTo(existing.get("id").asString())

        // Breaks take no lessons; slots of another template are refused.
        val breakSlot = w.slots.getValue(7 to 0)
        assertThat(call("POST", "/api/v1/timetables/${w.timetableId}/entries", first + mapOf("periodSlotId" to breakSlot, "teacherId" to w.spareTeacher), token).body!!.get("code").asString())
            .isEqualTo("break-slot")

        // Soft warning: a room smaller than the class.
        val small = call("POST", "/api/v1/rooms", mapOf("branchId" to w.s.branchId, "code" to "LAB", "name" to mapOf("ar" to "معمل"), "kind" to "LAB", "capacity" to 1), token)
            .expect(201).get("id").asString()
        listOf("طالب 1", "طالب 2").forEach { enroll(w.s, createStudent(w.s, it), "G1-A", LocalDate.now().minusDays(30)) }
        val warn = call("POST", "/api/v1/timetables/${w.timetableId}/conflicts", listOf(first + mapOf("teacherId" to w.spareTeacher, "roomId" to small, "classSectionId" to w.s.classes.getValue("G1-A"))), token)
            .expect(200).values()
        assertThat(warn.map { it.get("kind").asString() to it.get("severity").asString() }).contains("ROOM_CAPACITY" to "WARNING", "CLASS" to "ERROR")

        val published = call("POST", "/api/v1/timetables/${w.timetableId}/publish", token = token).expect(200)
        assertThat(published.get("status").asString()).isEqualTo("PUBLISHED")

        // An empty timetable cannot be published.
        val empty = call(
            "POST", "/api/v1/timetables",
            mapOf("branchId" to w.s.branchId, "academicYearId" to w.s.yearId, "periodTemplateId" to (call("GET", "/api/v1/period-templates", token = token).expect(200).get(0).get("id").asString()), "effectiveFrom" to LocalDate.now()),
            token,
        ).expect(201)
        assertThat(call("POST", "/api/v1/timetables/${empty.get("id").asString()}/publish", token = token).body!!.get("code").asString()).isEqualTo("timetable-empty")
    }

    private fun assertConflict(r: Response, kind: String, resourceId: String) {
        val body = r.expect(409)
        assertThat(body.get("code").asString()).isEqualTo("schedule-conflict")
        val c = body.get("conflicts").values().first()
        assertThat(c.get("kind").asString()).isEqualTo(kind)
        assertThat(c.get("severity").asString()).isEqualTo("ERROR")
        assertThat(c.get("resourceId").asString()).isEqualTo(resourceId)
    }

    @Test
    fun `calendar shows lessons, substitutions and holidays and exports iCal`() {
        val w = week("tt-beta", 7002)
        val token = w.s.token
        fullWeek(w).forEach { call("POST", "/api/v1/timetables/${w.timetableId}/entries", it, token).expect(201) }
        call("POST", "/api/v1/timetables/${w.timetableId}/publish", token = token).expect(200)

        // The next full school week: Sunday to Saturday.
        val from = generateSequence(LocalDate.now().plusDays(1)) { it.plusDays(1) }.first { it.dayOfWeek == DayOfWeek.SUNDAY }
        val to = from.plusDays(6)
        val classId = w.s.classes.getValue("G1-A")
        val week = call("GET", "/api/v1/calendar/view?ownerType=CLASS&ownerId=$classId&from=$from&to=$to", token = token).expect(200).values()
        assertThat(week.filter { it.get("kind").asString() == "LESSON" }).hasSize(30)

        // Substitution on Monday period 1 of G1-A: the substitute is free, a busy teacher is not.
        val monday = from.plusDays(1)
        val entries = call("GET", "/api/v1/timetables/${w.timetableId}/entries", token = token).expect(200).values()
        val lesson = entries.first { it.get("classSectionId").asString() == classId && it.get("periodSlotId").asString() == w.slots.getValue(1 to 1) }
        val regular = lesson.get("teacherId").asString()
        val busy = w.teachers.first { it != regular }
        val clash = call("POST", "/api/v1/substitutions", mapOf("entryId" to lesson.get("id").asString(), "onDate" to monday, "substituteTeacherId" to busy, "reason" to "إجازة"), token)
        assertThat(clash.expect(409).get("conflicts").get(0).get("kind").asString()).isEqualTo("TEACHER")
        assertThat(call("POST", "/api/v1/substitutions", mapOf("entryId" to lesson.get("id").asString(), "onDate" to from, "substituteTeacherId" to w.spareTeacher), token).body!!.get("code").asString())
            .isEqualTo("wrong-day")
        call("POST", "/api/v1/substitutions", mapOf("entryId" to lesson.get("id").asString(), "onDate" to monday, "substituteTeacherId" to w.spareTeacher, "reason" to "إجازة"), token).expect(201)

        val classWeek = call("GET", "/api/v1/calendar/view?ownerType=CLASS&ownerId=$classId&from=$from&to=$to", token = token).expect(200).values()
        val sub = classWeek.single { it.get("kind").asString() == "SUBSTITUTION" }
        assertThat(sub.get("teacherId").asString()).isEqualTo(w.spareTeacher)
        val regularMonday = call("GET", "/api/v1/calendar/view?ownerType=TEACHER&ownerId=$regular&from=$monday&to=$monday", token = token).expect(200).values()
        assertThat(regularMonday).hasSize(5) // six periods minus the covered one
        val spareMonday = call("GET", "/api/v1/calendar/view?ownerType=TEACHER&ownerId=${w.spareTeacher}&from=$monday&to=$monday", token = token).expect(200).values()
        assertThat(spareMonday.map { it.get("kind").asString() }).containsExactly("SUBSTITUTION")

        // The substitute is told in the app.
        val spareUser = call("GET", "/api/v1/staff/${w.spareTeacher}", token = token).expect(200).get("userId").asString()
        grantRole(token, spareUser, "teacher", "ASSIGNMENTS", w.spareTeacher)
        val (spareToken, _) = loginOtp("tt-beta", "+20107002%04d".format(9))
        val inbox = call("GET", "/api/v1/notifications", token = spareToken).expect(200)
        assertThat(inbox.get("items").values().map { it.get("eventKey").asString() }).contains("scheduling.substitution-assigned")
        assertThat(inbox.get("unreadCount").asInt()).isGreaterThanOrEqualTo(1)
        // The teacher's own calendar (ME) has the substitution.
        val me = call("GET", "/api/v1/calendar/view?ownerType=ME&from=$monday&to=$monday", token = spareToken).expect(200).values()
        assertThat(me.map { it.get("kind").asString() }).containsExactly("SUBSTITUTION")
        // A teacher cannot read another teacher's calendar.
        assertThat(call("GET", "/api/v1/calendar/view?ownerType=TEACHER&ownerId=$regular&from=$monday&to=$monday", token = spareToken).status).isEqualTo(404)

        // A holiday on Tuesday removes that day's lessons.
        val tuesday = from.plusDays(2)
        call("POST", "/api/v1/calendar/events", mapOf("kind" to "HOLIDAY", "title" to mapOf("ar" to "إجازة رسمية"), "startsOn" to tuesday, "endsOn" to tuesday), token).expect(201)
        val withHoliday = call("GET", "/api/v1/calendar/view?ownerType=CLASS&ownerId=$classId&from=$from&to=$to", token = token).expect(200).values()
        assertThat(withHoliday.count { it.get("kind").asString() in setOf("LESSON", "SUBSTITUTION") }).isEqualTo(24)
        assertThat(withHoliday.single { it.get("kind").asString() == "HOLIDAY" }.get("allDay").asBoolean()).isTrue()

        // iCal export: one VEVENT per occurrence, lines folded at 75 octets.
        val (status, bytes) = getBytes("/api/v1/calendar/ical?ownerType=CLASS&ownerId=$classId&from=$from&to=$to", token)
        assertThat(status).isEqualTo(200)
        val ics = String(bytes, StandardCharsets.UTF_8)
        assertThat(ics).startsWith("BEGIN:VCALENDAR\r\n").endsWith("END:VCALENDAR\r\n")
        assertThat(Regex("BEGIN:VEVENT").findAll(ics).count()).isEqualTo(withHoliday.size)
        assertThat(ics.split("\r\n").all { it.toByteArray(StandardCharsets.UTF_8).size <= 75 }).isTrue()
        assertThat(ics).contains("DTSTART;VALUE=DATE:${tuesday.toString().replace("-", "")}")
    }

    @Test
    fun `parents see their child's lessons and teachers sync their timetable offline`() {
        val w = week("tt-gamma", 7003)
        val token = w.s.token
        fullWeek(w).forEach { call("POST", "/api/v1/timetables/${w.timetableId}/entries", it, token).expect(201) }
        call("POST", "/api/v1/timetables/${w.timetableId}/publish", token = token).expect(200)

        val child = createStudent(w.s, "ليلى")
        enroll(w.s, child, "G2-B", LocalDate.now().minusDays(30))
        call("POST", "/api/v1/students/$child/guardians", mapOf("guardian" to mapOf("fullName" to mapOf("ar" to "الأم"), "phone" to "01007003777"), "relation" to "MOTHER"), token).expect(201)
        val (parent, _) = loginOtp("tt-gamma", "+201007003777")
        val day = nextSchoolDay(LocalDate.now().plusDays(1))
        val mine = call("GET", "/api/v1/calendar/view?ownerType=ME&from=$day&to=$day", token = parent).expect(200).values()
        assertThat(mine).hasSize(6)
        assertThat(mine.map { it.get("classSectionId").asString() }.toSet()).containsExactly(w.s.classes.getValue("G2-B"))
        // Another class and the full timetable are out of reach for a parent.
        assertThat(call("GET", "/api/v1/calendar/view?ownerType=CLASS&ownerId=${w.s.classes.getValue("G1-A")}&from=$day&to=$day", token = parent).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/timetables/${w.timetableId}/entries", token = parent).status).isEqualTo(403)

        val teacher = w.teachers[0]
        val userId = call("GET", "/api/v1/staff/$teacher", token = token).expect(200).get("userId").asString()
        grantRole(token, userId, "teacher", "ASSIGNMENTS", teacher)
        val (teacherToken, _) = loginOtp("tt-gamma", "+20107003%04d".format(1))
        val page1 = call("GET", "/api/v1/sync/timetable?limit=500", token = teacherToken).expect(200)
        val items = page1.get("items").values()
        assertThat(items).hasSize(30) // one lesson in each of the 30 slots
        assertThat(items.all { it.get("teacherId").asString() == teacher }).isTrue()
        assertThat(items.first().get("subjectName").get("ar").asString()).isNotBlank()
        val cursor = page1.get("nextCursor").asString()
        val again = call("GET", "/api/v1/sync/timetable?since=$cursor", token = teacherToken).expect(200)
        assertThat(again.get("items").values()).isEmpty()
        assertThat(again.get("tombstones").values()).isEmpty()

        // Removing a lesson reaches the device as a tombstone.
        val removed = items.first().get("id").asString()
        call("DELETE", "/api/v1/timetables/${w.timetableId}/entries/$removed", token = token).expect(204)
        val changes = call("GET", "/api/v1/sync/timetable?since=$cursor", token = teacherToken).expect(200)
        assertThat(changes.get("tombstones").values().map { it.asString() }).contains(removed)
        assertThat(call("GET", "/api/v1/sync/timetable?since=garbage", token = teacherToken).body!!.get("code").asString()).isEqualTo("invalid-cursor")
        assertThat(call("GET", "/api/v1/sync/homework", token = teacherToken).body!!.get("code").asString()).isEqualTo("unsupported-collection")
    }

    private fun nextSchoolDay(from: LocalDate): LocalDate = generateSequence(from) { it.plusDays(1) }.first { it.dayOfWeek.value in schoolDays }
}
