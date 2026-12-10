package app.taallam

import app.taallam.kernel.LocalizedText
import java.time.LocalDate
import java.time.temporal.ChronoUnit

/** The demonstration nursery. One mother's child, and the youngest of the father whose elder two are at the school. */
internal class DemoNursery(api: DemoApi, code: String, owner: String) : DemoPlace(api, code, owner) {
    override fun fill() {
        val mona = staff("منى رأفت", "Mona Raafat", "+201000000101", "معلمة", "teacher")
        val room = classes.getValue("TODDLER-1")
        put(
            owner, "/classes/${room.id()}",
            mapOf("gradeNodeId" to nodes.getValue("TODDLER"), "academicYearId" to year, "code" to "TODDLER-1", "name" to room.get("name"), "capacity" to 15, "homeroomTeacherId" to mona),
            version(room),
        )
        val born = today.minusMonths(22)
        val selim = student("سليم كريم", "Selim Karim", born, "TODDLER-1")
        val jana = student("جنى أحمد", "Jana Ahmed", born, "TODDLER-1", female = true)
        val zein = student("زين علي", "Zein Ali", born, "TODDLER-1")
        val talia = student("تاليا طارق", "Talia Tarek", born.plusDays(15), "TODDLER-1", female = true)
        guardian(selim, "دينا سامي", "Dina Samy", "+201000000107", "MOTHER")
        guardian(talia, "طارق محمود", "Tarek Mahmoud", "+201000000007", "FATHER")
        val teacher = signIn(staffUser(mona))

        fun report(child: String, day: LocalDate, mood: String, vararg entries: Map<String, Any>) =
            post(teacher, "/nursery/daily-reports", mapOf("studentId" to child, "day" to day, "mood" to mood, "entries" to entries.toList()))
        fun entry(kind: String, time: String, vararg data: Pair<String, Any>) = mapOf("kind" to kind, "at" to time, "data" to mapOf(*data))
        part("daily reports") {
            report(
                selim, today, "HAPPY", entry("MEAL", "10:30", "meal" to "فطور", "amount" to "ALL"), entry("NAP", "12:00", "from" to "12:00", "to" to "13:15"),
                entry("ACTIVITY", "11:15", "text" to "رسم بالألوان"),
            )
            report(talia, today, "TIRED", entry("MEAL", "10:30", "meal" to "فطور", "amount" to "HALF"), entry("HEALTH", "11:40", "text" to "حرارة ٣٧٫٥"))
            report(jana, today, "CALM", entry("NAP", "12:10", "from" to "12:10", "to" to "13:00"))
            // Sent to the families; Zein's is written after that and is still a draft.
            post(teacher, "/nursery/daily-reports/send", mapOf("day" to today))
            report(zein, today, "UPSET", entry("MEAL", "10:30", "meal" to "فطور", "amount" to "NONE"))
        }
        part("milestones") {
            val due = get(teacher, "/nursery/milestones?studentId=$selim").values().flatMap { it.get("milestones").values() }.filter { it.get("due").asBoolean() }
            listOf("ACHIEVED", "EMERGING").zip(due).forEach { (rating, m) ->
                post(teacher, "/nursery/milestones", mapOf("studentId" to selim, "milestoneId" to m.get("milestoneId").asString(), "rating" to rating))
            }
        }
        part("pick-up") {
            post(owner, "/nursery/pickup-authorizations", mapOf("studentId" to selim, "fullName" to "سعاد سامي", "relation" to "خالة", "phone" to "+201000000108"))
            post(owner, "/nursery/pickup-authorizations", mapOf("studentId" to talia, "fullName" to "محمود عبد الرحمن", "relation" to "جد", "phone" to "+201000000109", "validTo" to today.plusDays(14)))
        }
        part("incidents") {
            post(teacher, "/nursery/incidents", mapOf("studentId" to selim, "kind" to "INJURY", "description" to "خدش بسيط في الركبة أثناء اللعب", "actionTaken" to "نُظّف ووُضع لاصق", "at" to now, "notifyParentNow" to true))
        }
        part("attendance") {
            generateSequence(start) { it.plusDays(1) }.takeWhile { it <= today }.filter(::schoolDay).toList().takeLast(10).forEachIndexed { n, day ->
                post(
                    owner, "/attendance/sessions",
                    mapOf("classSectionId" to room.id(), "onDate" to day, "mode" to "DAILY", "records" to listOf(selim, jana, zein, talia).mapIndexed { i, c -> mapOf("studentId" to c, "status" to if ((n + i) % 7 == 3) "ABSENT" else "PRESENT") }),
                )
            }
        }
        part("events") {
            val party = at(nextSchoolDay(today.plusDays(9)), "10:00")
            post(owner, "/addons/events", mapOf("kind" to "EVENT", "title" to text("حفلة الربيع", "Garden party"), "startsAt" to party, "endsAt" to party.plus(2, ChronoUnit.HOURS)))
        }
        part("chat") {
            anyHourChat {
                val mother = signIn(userOf("+201000000107"))
                val talk = post(mother, "/conversations", mapOf("kind" to "DIRECT", "memberIds" to listOf(staffUser(mona)))).id()
                post(mother, "/conversations/$talk/messages", mapOf("clientMsgId" to "demo-1", "body" to "هل نام سليم جيدًا اليوم؟"))
                post(teacher, "/conversations/$talk/messages", mapOf("clientMsgId" to "demo-2", "body" to "نعم، نام ساعة وربعًا وأكل فطوره كله."))
            }
        }
    }
}

/** The demonstration tutoring centre: sessions with room, a full one with a waiting list, and one called off. */
internal class DemoCenter(api: DemoApi, code: String, owner: String) : DemoPlace(api, code, owner) {
    override fun fill() {
        val hassan = staff("حسن عبد الله", "Hassan Abdallah", "+201000000201", "معلم رياضيات", "teacher", listOf("MATH"))
        val reem = staff("ريم فتحي", "Reem Fathy", "+201000000202", "معلمة لغة إنجليزية", "teacher", listOf("EN"))
        val born = today.minusYears(15)
        // Layla studies at the school too: in the student app her phone opens either.
        val layla = student("ليلى طارق", "Layla Tarek", today.minusYears(12), null, female = true)
        val seif = student("سيف أشرف", "Seif Ashraf", born, null)
        val judy = student("جودي ماجد", "Judy Maged", born.minusDays(50), null, female = true)
        studentPhone(layla, "+201000000021")
        studentPhone(seif, "+201000000203")
        guardian(judy, "ماجد رمزي", "Maged Ramzy", "+201000000207", "FATHER")

        fun offering(teacher: String, subject: String, title: LocalizedText, price: Long, capacity: Int) = post(
            owner, "/tutoring/offerings",
            mapOf(
                "branchId" to branch, "subjectId" to subjects.getValue(subject), "gradeNodeId" to nodes.getValue("G9"), "teacherId" to teacher, "title" to title,
                "pricing" to "PER_SESSION", "price" to money(price), "capacity" to capacity, "teacherSharePct" to 60, "openToExternal" to true,
                "cancellationPolicy" to mapOf("fullRefundHoursBefore" to 24, "partialRefundHoursBefore" to 6, "partialRefundPct" to 50),
            ),
        ).id()
        fun sessions(offering: String, day: Long, time: String, weeks: Long) = at(today.plusDays(day), time).let { first ->
            post(owner, "/tutoring/offerings/$offering/sessions", (0 until weeks).map { w -> first.plus(7 * w, ChronoUnit.DAYS).let { mapOf("startsAt" to it, "endsAt" to it.plusSeconds(5_400)) } }).values().map { it.id() }
        }
        val maths = sessions(offering(hassan, "MATH", text("مراجعة رياضيات", "Maths revision"), 10_000, 20), 1, "17:00", 4)
        val english = sessions(offering(reem, "EN", text("محادثة إنجليزية", "English conversation"), 15_000, 1), 2, "18:00", 3)

        part("bookings") {
            fun book(student: String, session: String) = post(owner, "/tutoring/bookings", mapOf("sessionId" to session, "payAt" to "CENTER", "learnerId" to student), idempotent = true).id()
            book(seif, maths[0])
            book(judy, maths[0])
            book(layla, maths[1])
            post(owner, "/tutoring/bookings/${book(judy, maths[1])}/cancel")
            book(seif, english[0]) // the only seat
            book(judy, english[0]) // waits for it
            post(owner, "/tutoring/sessions/${english[2]}/cancel", mapOf("reason" to "سفر المعلمة"))
        }
    }
}

/** The demonstration university: a registration window with a prerequisite, a full section, grades and two standings. */
internal class DemoUniversity(api: DemoApi, code: String, owner: String) : DemoPlace(api, code, owner) {
    override fun fill() {
        val hala = staff("د. هالة منير", "Dr Hala Mounir", "+201000000301", "أستاذ مساعد", "teacher")
        val term = get(owner, "/academic-years/$year/terms").values().first { LocalDate.parse(it.get("endsOn").asString()) >= today }.id()
        val department = nodes["CS"] ?: nodes.getValue("MATH")
        fun course(code: String, name: LocalizedText, prerequisite: Map<String, String>? = null) =
            post(owner, "/university/courses", mapOf("departmentNodeId" to department, "code" to code, "title" to name, "creditHours" to 3, "prerequisite" to prerequisite)).id()
        fun section(course: String, day: Int, from: String, to: String, capacity: Int) = post(
            owner, "/university/sections",
            mapOf("courseId" to course, "termId" to term, "code" to "01", "instructorId" to hala, "capacity" to capacity, "meetings" to listOf(mapOf("dayOfWeek" to day, "startsAt" to from, "endsAt" to to))),
        ).id()
        val programming = section(course("CS101", text("مقدمة في البرمجة", "Introduction to programming")), 1, "09:00", "10:30", 40)
        section(course("CS201", text("هياكل البيانات", "Data structures"), mapOf("course" to "CS101")), 2, "09:00", "10:30", 40)
        val calculus = section(course("MA101", text("تفاضل وتكامل ١", "Calculus 1")), 3, "11:00", "12:30", 40)
        val ethics = section(course("HU110", text("أخلاقيات المهنة", "Professional ethics")), 4, "13:00", "14:30", 1)
        put(owner, "/university/registration-windows/$term", mapOf("opensAt" to now.minusSeconds(60), "closesAt" to now.plus(30, ChronoUnit.DAYS), "withdrawUntil" to now.plus(60, ChronoUnit.DAYS)))

        fun enrolled(ar: String, en: String, phone: String, years: Long): Pair<String, String> {
            val id = student(ar, en, today.minusYears(years), null)
            studentPhone(id, phone)
            return id to signIn(studentUser(id))
        }
        val (karim, karimToken) = enrolled("كريم سامي", "Karim Samy", "+201000000307", 19)
        val (nourhan, nourhanToken) = enrolled("نورهان عصام", "Nourhan Essam", "+201000000308", 20)
        part("registrations and grades") {
            fun register(token: String, section: String) = post(token, "/university/registrations", mapOf("sectionId" to section), idempotent = true).id()
            register(nourhanToken, programming)
            register(nourhanToken, ethics) // the only seat
            register(karimToken, calculus)
            register(karimToken, ethics) // waiting
            register(karimToken, programming)
            post(nourhanToken, "/university/registrations/${register(nourhanToken, calculus)}/drop")
            val doctor = signIn(staffUser(hala))
            post(doctor, "/university/sections/$programming/grades", listOf(mapOf("studentId" to nourhan, "letter" to "A")))
            check(karim.isNotEmpty())
        }
        part("library and certificates") {
            post(owner, "/addons/library/items", mapOf("title" to "Introduction to Algorithms", "authors" to listOf("Cormen"), "language" to "en", "copies" to listOf(mapOf("barcode" to "U-1"))))
            post(owner, "/addons/library/loans", mapOf("itemCopyBarcode" to "U-1", "borrowerId" to nourhan, "dueOn" to today.plusDays(14)))
        }
        part("events") {
            val fair = at(today.plusDays(12), "11:00")
            post(owner, "/addons/events", mapOf("kind" to "EVENT", "title" to text("ملتقى التوظيف", "Careers day"), "startsAt" to fair, "endsAt" to fair.plus(5, ChronoUnit.HOURS)))
        }
    }
}
