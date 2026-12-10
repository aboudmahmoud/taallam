package app.taallam

import tools.jackson.databind.JsonNode
import java.time.Instant
import java.time.LocalDate
import java.time.YearMonth
import java.time.temporal.ChronoUnit

/**
 * The demonstration school. Grade 7 A has a full life: two months of lessons and attendance, homework in every state,
 * an exam that is over, one that is open and one to come, results and appeals, fees paid, part paid and late. Around it
 * are the office, the shop, the bus, the library and the families.
 */
internal class DemoSchool(api: DemoApi, code: String, owner: String) : DemoPlace(api, code, owner) {
    private val classA = classes.getValue("G7-A").id()
    private val juniors = classes.getValue("G4-A").id()

    private lateinit var ahmed: String
    private lateinit var mona: String
    private lateinit var karim: String
    private lateinit var driver: String
    private lateinit var ahmedToken: String
    private lateinit var monaToken: String
    private lateinit var karimToken: String
    private lateinit var accountant: String
    private lateinit var registrar: String
    private lateinit var manager: String
    private lateinit var driverToken: String

    private lateinit var layla: String
    private lateinit var omar: String
    private lateinit var youssef: String
    private lateinit var mariam: String
    private lateinit var adam: String
    private lateinit var farida: String
    private lateinit var tarek: String
    private lateinit var hany: String

    /** Class G7-A, in the order marks are written below. */
    private val pupils get() = listOf(layla, youssef, mariam, adam, farida)
    private val pupilTokens = mutableMapOf<String, String>()
    private val assignments = mutableMapOf<String, String>()
    private val lessons = mutableListOf<String>()
    private var bank = emptyList<String>()

    override fun fill() {
        people() // everything else needs them
        part("family and health details") { details() }
        part("timetable") { timetable() }
        part("calendar") { calendar() }
        part("syllabus, plan and content") { curriculum() }
        part("attendance") { attendance() }
        part("homework") { homework() }
        part("exams") { exams() }
        part("marks, results and appeals") { marks() }
        part("fees, payments and expenses") { finance() }
        part("salaries") { payroll() }
        part("chat") { anyHourChat { chat() } }
        part("tickets") { tickets() }
        part("announcements") { announcements() }
        part("admissions") { admissions() }
        part("bus") { bus() }
        part("shop and canteen") { shop() }
        part("library") { library() }
        part("events, forms and certificates") { events() }
        part("leave and staff attendance") { staffDays() }
        part("follow-up and evaluation") { followUp() }
        part("private lessons") { tutoring() }
        part("students who moved") { moves() }
        part("question pools") { pools(bank) }
        part("saved reports") { reports() }
        part("document templates") { templates() }
        part("statistics") { post(owner, "/analytics/rebuild") }
    }

    // ── people ──

    private fun people() {
        ahmed = staff("أحمد فؤاد", "Ahmed Fouad", "+201000000001", "معلم رياضيات", "teacher", listOf("MATH"))
        mona = staff("منى صلاح", "Mona Salah", "+201000000002", "معلمة لغة عربية", "teacher", listOf("AR"))
        // A teacher whose own son is at the school: one phone, two roles.
        karim = staff("كريم عادل", "Karim Adel", "+201000000008", "معلم علوم", "teacher", listOf("SCI", "MATH"))
        accountant = signIn(staffUser(staff("هدى كمال", "Hoda Kamal", "+201000000003", "محاسبة", "accountant")))
        registrar = signIn(staffUser(staff("سامح نبيل", "Sameh Nabil", "+201000000004", "شؤون الطلاب", "registrar")))
        manager = signIn(staffUser(staff("نادية حسن", "Nadia Hassan", "+201000000005", "مديرة الفرع", "branch-manager")))
        newRole("bus-driver", text("سائق", "Bus driver"), "addons:transport:view", "addons:transport:drive")
        driver = staff("سعيد مرسي", "Saeed Morsi", "+201000000006", "سائق", "bus-driver")

        listOf("A" to classA, "J" to juniors).forEach { (key, klass) ->
            listOf(Triple("MATH", ahmed, "MATH"), Triple("AR", mona, "AR"), Triple("SCI", karim, "SCI")).forEach { (subject, teacher, _) ->
                assignments["$key-$subject"] = post(
                    owner, "/teaching-assignments",
                    mapOf("academicYearId" to year, "teacherId" to teacher, "subjectId" to subjects.getValue(subject), "classSectionId" to klass, "validFrom" to start),
                ).id()
            }
        }
        ahmedToken = signIn(staffUser(ahmed))
        monaToken = signIn(staffUser(mona))
        karimToken = signIn(staffUser(karim))
        driverToken = signIn(staffUser(driver))

        val born = today.minusYears(12)
        layla = student("ليلى طارق", "Layla Tarek", born, "G7-A", female = true)
        omar = student("عمر طارق", "Omar Tarek", born.plusYears(3), "G4-A")
        youssef = student("يوسف هاني", "Youssef Hany", born.minusDays(20), "G7-A")
        mariam = student("مريم عادل", "Mariam Adel", born.minusDays(40), "G7-A", female = true)
        adam = student("آدم كريم", "Adam Karim", born.minusDays(60), "G7-A")
        farida = student("فريدة خالد", "Farida Khaled", born.minusDays(80), "G7-A", female = true)
        listOf(layla, omar).forEach { guardian(it, "طارق محمود", "Tarek Mahmoud", "+201000000007", "FATHER") }
        guardian(youssef, "هاني شوقي", "Hany Shawky", "+201000000009", "FATHER")
        guardian(mariam, "سلوى فهمي", "Salwa Fahmy", "+201000000010", "MOTHER")
        guardian(farida, "خالد عزت", "Khaled Ezzat", "+201000000011", "OTHER")
        part("a teacher who is a parent") { guardian(adam, "كريم عادل", "Karim Adel", "+201000000008", "FATHER") }
        studentPhone(layla, "+201000000021")
        studentPhone(youssef, "+201000000022")
        studentPhone(mariam, "+201000000023")
        pupils.forEach { pupilTokens[it] = signIn(studentUser(it)) }
        tarek = signIn(userOf("+201000000007"))
        hany = signIn(userOf("+201000000009"))
    }

    private fun details() {
        put(
            owner, "/students/$mariam/medical",
            mapOf(
                "bloodType" to "O+", "allergies" to "حساسية من الفول السوداني", "alertSummary" to "حساسية طعام",
                "emergencyContacts" to listOf(mapOf("name" to "سلوى فهمي", "phone" to "+201000000010", "relation" to "MOTHER")),
            ),
        )
        put(owner, "/students/$adam/medical", mapOf("bloodType" to "A+", "alertSummary" to "ربو: البخّاخ مع الطالب"))
    }

    // ── lessons ──

    private fun timetable() {
        val room = post(owner, "/rooms", mapOf("branchId" to branch, "code" to "R7", "name" to text("فصل ٧", "Room 7"), "kind" to "CLASSROOM", "capacity" to 35)).id()
        post(owner, "/rooms", mapOf("branchId" to branch, "code" to "LAB", "name" to text("معمل العلوم", "Science lab"), "kind" to "LAB", "capacity" to 25))
        val hours = listOf("08:00" to "08:45", "08:50" to "09:35", "10:00" to "10:45", "10:50" to "11:35")
        val template = post(
            owner, "/period-templates",
            mapOf(
                "branchId" to branch, "name" to text("اليوم الدراسي", "School day"),
                "slots" to listOf(7, 1, 2, 3, 4).flatMap { d -> hours.mapIndexed { i, (from, to) -> mapOf("dayOfWeek" to d, "periodNo" to i + 1, "startsAt" to from, "endsAt" to to) } },
            ),
        )
        val table = post(owner, "/timetables", mapOf("branchId" to branch, "academicYearId" to year, "periodTemplateId" to template.id(), "effectiveFrom" to start)).id()
        val taught = listOf("MATH" to ahmed, "AR" to mona, "SCI" to karim)
        var mathOnSunday: String? = null
        template.get("slots").values().forEach { slot ->
            val turn = slot.get("dayOfWeek").asInt() + slot.get("periodNo").asInt()
            listOf(classA to 0, juniors to 1).forEach { (klass, shift) ->
                val (subject, teacher) = taught[(turn + shift) % 3]
                val entry = post(
                    owner, "/timetables/$table/entries",
                    mapOf("periodSlotId" to slot.id(), "classSectionId" to klass, "subjectId" to subjects.getValue(subject), "teacherId" to teacher) + if (klass == classA) mapOf("roomId" to room) else emptyMap(),
                ).id()
                if (klass == classA && slot.get("dayOfWeek").asInt() == 7 && subject == "MATH" && mathOnSunday == null) mathOnSunday = entry
            }
        }
        post(owner, "/timetables/$table/publish")
        val sunday = generateSequence(today.plusDays(1)) { it.plusDays(1) }.first { it.dayOfWeek.value == 7 }
        // Whoever is free then; a clash is refused, so the first who can take it does.
        val sub = listOf(karim, mona).firstNotNullOfOrNull { who ->
            runCatching { post(owner, "/substitutions", mapOf("entryId" to mathOnSunday, "onDate" to sunday, "substituteTeacherId" to who, "reason" to "إجازة مرضية")) }.getOrNull()
        }
        checkNotNull(sub) { "no teacher was free to substitute" }
        part("live class") {
            post(ahmedToken, "/addons/live-classes", mapOf("provider" to "ZOOM", "timetableEntryId" to mathOnSunday, "startsAt" to at(sunday.plusDays(7), "08:00"), "durationMinutes" to 45))
        }
    }

    private fun calendar() {
        fun event(kind: String, ar: String, en: String, from: LocalDate, to: LocalDate = from) =
            post(owner, "/calendar/events", mapOf("kind" to kind, "title" to text(ar, en), "startsOn" to from, "endsOn" to to))
        event("HOLIDAY", "إجازة رسمية", "Public holiday", nextSchoolDay(today.plusDays(12)))
        event("EVENT", "معرض العلوم", "Science fair", nextSchoolDay(today.plusDays(4)))
        event("MEETING", "اجتماع أولياء الأمور", "Parents' meeting", nextSchoolDay(today.plusDays(6)))
        val exams = nextSchoolDay(today.plusDays(28))
        event("EXAM_PERIOD", "امتحانات نصف العام", "Midyear exams", exams, exams.plusDays(6))
    }

    private fun curriculum() {
        fun lesson(code: String, ar: String, en: String, goal: String) = mapOf(
            "code" to code, "title" to text(ar, en), "plannedPeriods" to 2,
            "objectives" to listOf(mapOf("code" to "$code-O1", "text" to text(goal, goal), "bloomLevel" to "APPLY")),
        )
        val syllabus = post(
            owner, "/syllabi",
            mapOf(
                "subjectId" to subjects.getValue("MATH"), "gradeNodeId" to nodes.getValue("G7"), "academicYearId" to year,
                "units" to listOf(
                    mapOf(
                        "code" to "U1", "title" to text("الأعداد النسبية", "Rational numbers"),
                        "lessons" to listOf(
                            lesson("L1", "جمع الأعداد النسبية", "Adding rational numbers", "يجمع عددين نسبيين"),
                            lesson("L2", "ضرب الأعداد النسبية", "Multiplying rational numbers", "يضرب عددين نسبيين"),
                        ),
                    ),
                    mapOf(
                        "code" to "U2", "title" to text("الجبر", "Algebra"),
                        "lessons" to listOf(
                            lesson("L3", "الحدود الجبرية", "Algebraic terms", "يميز الحد الجبري ومعامله"),
                            lesson("L4", "حل المعادلات", "Solving equations", "يحل معادلة من الدرجة الأولى"),
                        ),
                    ),
                ),
            ),
        )
        lessons += syllabus.get("units").values().flatMap { it.get("lessons").values() }.map { it.id() }
        val term = get(owner, "/academic-years/$year/terms").values().first { LocalDate.parse(it.get("endsOn").asString()) >= today }
        val first = maxOf(start, LocalDate.parse(term.get("startsOn").asString()))
        val week = { n: Long -> first.plusWeeks(n).let { d -> d.minusDays((d.dayOfWeek.value % 7).toLong()).let { if (it < first) first else it } } }
        val plan = post(
            owner, "/teaching-plans",
            mapOf("syllabusId" to syllabus.id(), "classSectionId" to classA, "termId" to term.id(), "items" to lessons.mapIndexed { i, l -> mapOf("lessonId" to l, "weekStart" to week(listOf(0L, 2L, 6L, 12L)[i])) }),
        ).id()
        // One lesson on time, one late, one not taught though its week has passed, one still to come.
        listOf(0L, 4L).map { generateSequence(week(it).plusDays(1)) { d -> d.plusDays(1) }.first(::schoolDay) }.filter { it <= today }.forEachIndexed { i, day ->
            post(ahmedToken, "/teaching-plans/$plan/deliveries", mapOf("lessonId" to lessons[i], "taughtOn" to day, "periodNo" to 1), idempotent = true)
        }

        fun content(token: String, subject: String, title: String, more: Map<String, Any>, publish: Boolean = true) {
            val id = post(token, "/content", mapOf("title" to text(title, title), "subjectId" to subjects.getValue(subject)) + more).id()
            if (publish) post(token, "/content/$id/publish", mapOf("classIds" to listOf(classA)))
        }
        content(ahmedToken, "MATH", "ملخص جمع الكسور", mapOf("kind" to "DOC", "lessonId" to lessons[0], "body" to doc("لجمع كسرين مختلفي المقام نوحّد المقامين أولًا.\nمثال: \$\\frac{1}{2} + \\frac{1}{3} = \\frac{5}{6}\$")))
        content(ahmedToken, "MATH", "شرح مصوّر: حل المعادلات", mapOf("kind" to "VIDEO_LINK", "lessonId" to lessons[3], "videoUrl" to "https://www.youtube.com/watch?v=dQw4w9WgXcQ"))
        content(monaToken, "AR", "قواعد كتابة الهمزة", mapOf("kind" to "DOC", "body" to doc("تُكتب الهمزة المتوسطة على الحرف الذي يناسب أقوى الحركتين: الكسرة ثم الضمة ثم الفتحة.")))
        content(karimToken, "SCI", "تجربة الكثافة (مسودة)", mapOf("kind" to "DOC", "body" to doc("الكثافة = الكتلة ÷ الحجم")), publish = false)

        val question = post(pupilTokens.getValue(layla), "/lessons/${lessons[0]}/questions", mapOf("body" to "هل يمكن توحيد المقامات بضربهما دائمًا؟")).id()
        post(ahmedToken, "/lesson-questions/$question/answers", mapOf("body" to "نعم، لكن المضاعف المشترك الأصغر يعطيك أرقامًا أصغر."))
        post(pupilTokens.getValue(youssef), "/lessons/${lessons[1]}/questions", mapOf("body" to "ما ناتج ضرب عددين نسبيين سالبين؟"))
    }

    private fun attendance() {
        val days = generateSequence(start) { it.plusDays(1) }.takeWhile { it <= today }.filter(::schoolDay).toList().takeLast(25)
        val excused = days.getOrNull(days.size - 4)
        days.forEachIndexed { n, day ->
            val marks = mapOf(
                layla to if (n % 12 == 5) "LATE" else "PRESENT", youssef to if (n % 9 == 2) "ABSENT" else "PRESENT", mariam to if (day == excused) "ABSENT" else "PRESENT",
                adam to when (n % 4) { 1 -> "ABSENT"; 3 -> "LATE"; else -> "PRESENT" }, // often away: the school is warned about him
                farida to "PRESENT",
            )
            post(owner, "/attendance/sessions", mapOf("classSectionId" to classA, "onDate" to day, "mode" to "DAILY", "records" to marks.map { (s, status) -> mapOf("studentId" to s, "status" to status) }))
            post(owner, "/attendance/sessions", mapOf("classSectionId" to juniors, "onDate" to day, "mode" to "DAILY", "records" to listOf(mapOf("studentId" to omar, "status" to if (n % 8 == 3) "LATE" else "PRESENT"))))
        }
        if (excused != null) post(signIn(userOf("+201000000010")), "/attendance/excuses", mapOf("studentId" to mariam, "from" to excused, "to" to excused, "reason" to "موعد طبيب"))
    }

    private fun homework() {
        fun give(token: String, subject: String, title: String, due: Instant, more: Map<String, Any> = emptyMap()) = post(
            token, "/homework",
            mapOf("teachingAssignmentId" to assignments.getValue("A-$subject"), "title" to text(title, title), "dueAt" to due, "maxMarks" to 10, "latePolicy" to "ACCEPT_WITH_PENALTY", "latePenaltyPctPerDay" to 10) + more,
        )
        fun hand(student: String, homework: JsonNode, answer: String) =
            post(pupilTokens.getValue(student), "/homework/${homework.id()}/submissions", mapOf("text" to answer), idempotent = true).id()
        fun late(homework: JsonNode, title: String, subject: String, token: String, due: Instant, policy: Map<String, Any>) = put(
            token, "/homework/${homework.id()}", mapOf("teachingAssignmentId" to assignments.getValue("A-$subject"), "title" to text(title, title), "dueAt" to due, "maxMarks" to 10) + policy, version(homework),
        )

        // Marked: full marks, some, sent back, and one who never handed in.
        val marked = give(ahmedToken, "MATH", "تمارين جمع الكسور ص ١٢", now.plus(1, ChronoUnit.HOURS), mapOf("body" to doc("حل المسائل من ١ إلى ٥.\nمثال: \$\\frac{3}{4} + \\frac{1}{8}\$"), "allowResubmit" to true))
        post(ahmedToken, "/submissions/${hand(layla, marked, "٧/٨ ، ٥/٦ ، ١/٢ ، ٣/١٠ ، ١")}/grade", mapOf("marks" to 10, "feedback" to doc("ممتاز يا ليلى، خطواتك واضحة.")))
        post(ahmedToken, "/submissions/${hand(mariam, marked, "٧/٨ ، ٥/٦ ، ١/٣ ، ٣/١٠")}/grade", mapOf("marks" to 7, "feedback" to doc("راجعي المسألة الثالثة، والخامسة ناقصة.")))
        post(ahmedToken, "/submissions/${hand(farida, marked, "الإجابات في الكراسة")}/grade", mapOf("returnForRevision" to true, "feedback" to doc("اكتبي الخطوات هنا من فضلك.")))
        // Handed in, waiting for the teacher.
        val waiting = give(monaToken, "AR", "تعبير: يوم في حياتي", now.plus(2, ChronoUnit.DAYS), mapOf("body" to doc("اكتب فقرة من ثمانية أسطر.")))
        hand(youssef, waiting, "استيقظت مبكرًا وذهبت إلى المدرسة مع أخي…")
        // Open, and due tomorrow.
        give(karimToken, "SCI", "ارسم الخلية النباتية", now.plus(5, ChronoUnit.DAYS))
        give(ahmedToken, "MATH", "ورقة عمل: المعادلات", now.plus(20, ChronoUnit.HOURS))
        // Past its time: one handed in late with the penalty; and one that takes nothing late.
        val lateTitle = "حفظ جدول المضاعفات"
        val penalty = mapOf("latePolicy" to "ACCEPT_WITH_PENALTY", "latePenaltyPctPerDay" to 10)
        late(give(ahmedToken, "MATH", lateTitle, now.plus(1, ChronoUnit.DAYS)), lateTitle, "MATH", ahmedToken, now.minus(30, ChronoUnit.HOURS), penalty).let { hand(youssef, it, "تم الحفظ، وهذا الجدول كاملًا") }
        val closed = "أسئلة الدرس الأول"
        late(give(karimToken, "SCI", closed, now.plus(1, ChronoUnit.DAYS)), closed, "SCI", karimToken, now.minus(3, ChronoUnit.DAYS), mapOf("latePolicy" to "REJECT"))
        give(
            ahmedToken, "MATH", "مسائل الضرب", now.plus(3, ChronoUnit.DAYS),
            mapOf("teachingAssignmentId" to assignments.getValue("J-MATH"), "body" to doc("احسب \$12 \\times 4\$ و \$7 \\times 8\$")),
        )
    }

    // ── exams, marks and results ──

    private val periods by lazy { get(owner, "/academic-years/$year/grading-periods").values().filter { it.get("kind").asString() == "MONTH" } }

    private fun period(day: LocalDate) = periods.firstOrNull { LocalDate.parse(it.get("startsOn").asString()) <= day && LocalDate.parse(it.get("endsOn").asString()) >= day } ?: periods.first()

    private fun questions(): List<String> {
        val math = mapOf("subjectId" to subjects.getValue("MATH"))
        fun choice(stem: String, right: String, vararg wrong: String) = math + mapOf(
            "type" to "SINGLE_CHOICE", "difficulty" to 2, "defaultMarks" to 2, "stem" to doc(stem),
            "options" to listOf(mapOf("body" to doc(right), "correct" to true)) + wrong.map { mapOf("body" to doc(it)) },
        )
        val bodies = listOf(
            choice("ناتج \$\\frac{1}{2} + \\frac{1}{4}\$ يساوي", "\$\\frac{3}{4}\$", "\$\\frac{2}{6}\$", "\$\\frac{1}{6}\$", "\$1\$"),
            choice("ناتج \$-3 + 8\$ يساوي", "٥", "١١", "-٥", "-١١"),
            choice("معامل الحد الجبري \$7x^2\$ هو", "٧", "٢", "x", "٩"),
            choice("ناتج \$(-4) \\times (-2)\$ يساوي", "٨", "-٨", "٦", "-٦"),
            math + mapOf("type" to "TRUE_FALSE", "difficulty" to 1, "defaultMarks" to 1, "stem" to doc("العدد صفر عدد نسبي"), "answerSpec" to mapOf("value" to true)),
            math + mapOf("type" to "TRUE_FALSE", "difficulty" to 1, "defaultMarks" to 1, "stem" to doc("\$\\frac{2}{3}\$ أكبر من \$\\frac{3}{4}\$"), "answerSpec" to mapOf("value" to false)),
            math + mapOf("type" to "NUMERIC", "difficulty" to 3, "defaultMarks" to 3, "stem" to doc("أوجد قيمة \$x\$ إذا كان \$2x + 3 = 11\$"), "answerSpec" to mapOf("value" to 4, "tolerance" to 0)),
            math + mapOf(
                "type" to "MATCHING", "difficulty" to 2, "defaultMarks" to 3, "stem" to doc("صل كل عملية بناتجها"),
                "answerSpec" to mapOf("pairs" to listOf(mapOf("left" to "2 × 3", "right" to "6"), mapOf("left" to "4 × 2", "right" to "8"), mapOf("left" to "5 × 1", "right" to "5"))),
            ),
            math + mapOf("type" to "ORDERING", "difficulty" to 2, "defaultMarks" to 2, "stem" to doc("رتب الأعداد تصاعديًا"), "answerSpec" to mapOf("items" to listOf("-3", "0", "2"))),
            math + mapOf(
                "type" to "ESSAY", "difficulty" to 5, "defaultMarks" to 4, "stem" to doc("اشرح خطوات جمع \$\\frac{1}{2} + \\frac{1}{3}\$"),
                "rubric" to mapOf("criteria" to listOf(mapOf("title" to "توحيد المقامات", "marks" to 2), mapOf("title" to "الناتج الصحيح", "marks" to 2))),
            ),
        )
        val ids = bodies.map { post(ahmedToken, "/questions", it).id() }
        ids.forEach { id -> post(owner, "/questions/$id/review", mapOf("action" to "APPROVE"), headers = version(get(owner, "/questions/$id"))) }
        // One more that waits for its reviewer.
        post(ahmedToken, "/questions", choice("ناتج \$\\frac{2}{5} \\times 10\$ يساوي", "٤", "٢٠", "٥", "٢"))
        return ids
    }

    private fun exam(title: String, en: String, questions: List<String>, heldOn: LocalDate, mode: String = "BOTH", minutes: Int = 45, approve: Boolean = true): String {
        var exam = post(
            ahmedToken, "/exams",
            mapOf(
                "title" to text(title, en), "subjectId" to subjects.getValue("MATH"), "gradeNodeId" to nodes.getValue("G7"), "academicYearId" to year, "durationMin" to minutes,
                "variantCount" to 2, "mode" to mode, "heldOn" to heldOn, "instructions" to doc("أجب عن جميع الأسئلة."),
            ),
        )
        val id = exam.id()
        val sections = listOf(mapOf("title" to text("أجب عن الأسئلة الآتية", "Answer all questions"), "questions" to questions.map { mapOf("questionId" to it) }))
        exam = put(ahmedToken, "/exams/$id/structure", mapOf("sections" to sections), version(exam))
        if (approve) {
            exam = post(ahmedToken, "/exams/$id/review", mapOf("action" to "SUBMIT"), headers = version(exam))
            post(owner, "/exams/$id/review", mapOf("action" to "APPROVE"), headers = version(exam))
        }
        return id
    }

    private fun sitting(exam: String, from: Instant, to: Instant, more: Map<String, Any> = emptyMap()) =
        post(ahmedToken, "/exams/$exam/sittings", mapOf("classIds" to listOf(classA), "windowStart" to from, "windowEnd" to to) + more).id()

    private fun assessment(token: String, subject: String, category: String, title: String, en: String, day: LocalDate, max: Int, exam: String? = null) = post(
        token, "/assessments",
        mapOf(
            "teachingAssignmentId" to assignments.getValue("A-$subject"), "categoryKey" to category, "gradingPeriodId" to period(day).id(), "title" to text(title, en),
            "heldOn" to day, "maxMarks" to max,
        ) + if (exam != null) mapOf("examId" to exam) else emptyMap(),
    ).id()

    private fun publish(token: String, assessment: String) {
        post(token, "/assessments/$assessment/workflow", mapOf("action" to "SUBMIT"))
        post(owner, "/assessments/$assessment/workflow", mapOf("action" to "APPROVE", "comment" to "مراجَع"))
        post(owner, "/assessments/$assessment/workflow", mapOf("action" to "PUBLISH"))
    }

    /** Sits the exam as [student] and answers the first [right] questions correctly; the rest are left out. */
    private fun sit(student: String, sitting: String, exam: String, right: Int, handIn: Boolean = true): String {
        val token = pupilTokens.getValue(student)
        val device = mapOf("X-Device-Id" to "demo-phone")
        val paper = post(token, "/sittings/$sitting/attempts", mapOf("deviceId" to "demo-phone", "clientTime" to Instant.now()))
        val attempt = paper.get("attemptId").asString()
        val key = get(owner, "/exams/$exam/variants").values().first { it.get("label").asString() == paper.get("variantLabel").asString() }.get("answerKey")
        val answers = key.values().take(right).mapIndexed { i, k ->
            val numbers = { name: String -> k.get(name).values().map { it.asInt() } }
            val response = when (k.get("type").asString()) {
                "SINGLE_CHOICE", "MULTIPLE_CHOICE" -> mapOf("keys" to numbers("correct").map { it.toString() })
                "TRUE_FALSE" -> mapOf("value" to k.get("answer").get("value").asBoolean())
                "MATCHING" -> mapOf("pairs" to numbers("sequence").withIndex().associate { (left, r) -> left.toString() to r })
                "ORDERING" -> mapOf("order" to numbers("sequence"))
                "NUMERIC" -> mapOf("number" to k.get("answer").get("value").asInt())
                else -> mapOf("text" to "نوحّد المقامات: ٣/٦ + ٢/٦ = ٥/٦")
            }
            mapOf("examQuestionId" to k.get("examQuestionId").asString(), "clientSeq" to i + 1, "clientSavedAt" to Instant.now(), "response" to response)
        }
        post(token, "/attempts/$attempt/answers", answers, headers = device)
        if (handIn) post(token, "/attempts/$attempt/submit", emptyList<Any>(), headers = device)
        return attempt
    }

    private fun exams() {
        bank = questions()

        // Over: four sat it, one was away; marked, approved, published.
        val done = exam("امتحان الرياضيات الشهري", "Monthly maths exam", bank, today)
        val gradebook = assessment(ahmedToken, "MATH", "MONTHLY", "امتحان الرياضيات الشهري", "Monthly maths exam", today, 20, done)
        val over = sitting(done, now.minusSeconds(60), now.plus(10, ChronoUnit.MINUTES), mapOf("assessmentId" to gradebook, "durationMinutes" to 45, "showResultsAt" to now))
        listOf(layla to 10, youssef to 6, mariam to 8, adam to 3).forEach { (who, right) -> sit(who, over, done, right) }
        get(ahmedToken, "/grading-queue?sittingId=$over").values().forEach { item ->
            post(
                ahmedToken, "/attempts/${item.get("attemptId").asString()}/essay-grades",
                mapOf("examQuestionId" to item.get("examQuestionId").asString(), "marks" to 3, "rubricScores" to mapOf("0" to 2, "1" to 1), "feedback" to "الناتج صحيح، واذكر خطوة توحيد المقامات."),
            )
        }
        eventually("the online marks") {
            get(ahmedToken, "/assessments/$gradebook/marks").get("rows").values().filter { it.get("value")?.isNumber == true }.takeIf { it.size == 4 }
        }
        put(ahmedToken, "/assessments/$gradebook/marks", listOf(mapOf("studentId" to farida, "special" to "ABS")), version2(get(ahmedToken, "/assessments/$gradebook/marks")))
        publish(ahmedToken, gradebook)

        // Open for nearly two weeks: Adam has begun and not finished; the others can still enter.
        val open = exam("اختبار تدريبي: الجبر", "Practice quiz: algebra", bank.drop(2).take(6), today, minutes = 30)
        val practice = sitting(open, now.minusSeconds(60), now.plus(13, ChronoUnit.DAYS), mapOf("showResultsAt" to now))
        put(ahmedToken, "/sittings/$practice/accommodations", listOf(mapOf("studentId" to mariam, "extraMinutes" to 15)))
        sit(adam, practice, open, 2, handIn = false)

        // To come, in three days; and one on paper, and one its teacher is still writing.
        val next = nextSchoolDay(today.plusDays(3))
        sitting(exam("امتحان منتصف الفصل", "Midterm exam", bank, next, minutes = 60), at(next, "09:00"), at(next, "11:00"))
        exam("امتحان ورقي: الأعداد النسبية", "Paper exam: rational numbers", bank, next.plusDays(7), mode = "PAPER")
        exam("مسودة امتحان نهاية الفصل", "Final exam (draft)", bank.take(4), today.plusDays(30), approve = false)
    }

    private fun version2(sheet: JsonNode) = mapOf("If-Match" to sheet.get("etag").asString())

    private fun marks() {
        fun enter(token: String, assessment: String, values: List<Any?>) = put(
            token, "/assessments/$assessment/marks",
            pupils.zip(values).mapNotNull { (who, v) -> v?.let { if (it is String) mapOf("studentId" to who, "special" to it) else mapOf("studentId" to who, "value" to it) } },
            version2(get(token, "/assessments/$assessment/marks")),
        )
        // Last month, published for every subject.
        val before = maxOf(start, LocalDate.parse(period(today).get("startsOn").asString()).minusDays(8))
        val marks = mapOf(
            Triple(ahmedToken, "MATH", "اختبار الكسور" to "Fractions test") to listOf(19, 13, 17, 8, 16),
            Triple(monaToken, "AR", "اختبار النحو" to "Grammar test") to listOf(18, 15, 19, 11, 14.5),
            Triple(karimToken, "SCI", "اختبار المادة" to "Matter test") to listOf(17, 16, 14, 9, "EXC"),
        ).map { (key, values) ->
            val (token, subject, title) = key
            val id = assessment(token, subject, "MONTHLY", title.first, title.second, before, 20)
            enter(token, id, values)
            publish(token, id)
            subject to id
        }.toMap()
        // This month: one waits for approval, one its teacher is still entering.
        val sent = assessment(karimToken, "SCI", "CLASSWORK", "أعمال المعمل", "Lab work", today, 10)
        enter(karimToken, sent, listOf(9, 8, 10, 5, 7))
        post(karimToken, "/assessments/$sent/workflow", mapOf("action" to "SUBMIT"))
        enter(monaToken, assessment(monaToken, "AR", "CLASSWORK", "إملاء", "Dictation", today, 10), listOf(9, null, 10, null, null))

        fun markOf(subject: String, who: String) =
            get(owner, "/assessments/${marks.getValue(subject)}/marks").get("rows").values().first { it.get("student").id() == who }.get("markId").asString()
        fun appeal(token: String, subject: String, who: String, reason: String) = post(token, "/appeals", mapOf("markId" to markOf(subject, who), "reason" to reason)).id()
        fun step(token: String, id: String, vararg body: Pair<String, Any>) = post(token, "/appeals/$id/transition", mapOf(*body))
        put(owner, "/grading/settings", mapOf("appealWindowDays" to 30, "appealFeeMinor" to 0, "currency" to "EGP"))
        // New; accepted after a second marking; and refused.
        appeal(tarek, "AR", layla, "أرجو مراجعة السؤال الثالث، الإجابة مطابقة للكتاب")
        val accepted = appeal(hany, "MATH", youssef, "جمع الدرجات في الصفحة الثانية غير صحيح")
        step(owner, accepted, "action" to "START_REVIEW")
        step(owner, accepted, "action" to "ASSIGN_REMARKER", "remarkerIds" to listOf(karim))
        step(karimToken, accepted, "action" to "SUBMIT_REMARK", "remarkValue" to 15, "reason" to "أُعيد الجمع")
        step(owner, accepted, "action" to "DECIDE", "decision" to "ACCEPTED", "reason" to "ثبت الخطأ في الجمع")
        val refused = appeal(hany, "AR", youssef, "أرى أن الإجابة تستحق درجة أعلى")
        step(owner, refused, "action" to "START_REVIEW")
        step(owner, refused, "action" to "ASSIGN_REMARKER", "remarkerIds" to listOf(karim))
        step(karimToken, refused, "action" to "SUBMIT_REMARK", "remarkValue" to 15, "reason" to "الدرجة صحيحة")
        step(owner, refused, "action" to "DECIDE", "decision" to "REJECTED", "reason" to "المراجعة أكدت الدرجة")

        // Report cards are PDFs: without a browser engine on the server they are left out.
        runCatching { await(post(owner, "/report-cards", mapOf("gradingPeriodId" to period(before).id(), "classIds" to listOf(classA)))) }
    }

    // ── money ──

    private fun finance() {
        val items = get(owner, "/fee-items").values().associate { it.get("code").asString() to it.id() }
        val merit = post(
            owner, "/discount-rules",
            mapOf("kind" to "MERIT", "name" to text("منحة تفوق", "Merit award"), "valueType" to "PERCENT", "value" to 25, "conditions" to emptyMap<String, Any>(), "feeItemIds" to listOf(items.getValue("TUITION")), "requiresApproval" to true),
        ).id()
        post(
            owner, "/discount-rules",
            mapOf("kind" to "SIBLING", "name" to text("خصم الأخوة", "Sibling discount"), "valueType" to "PERCENT", "value" to 10, "conditions" to mapOf("siblingOrderFrom" to 2), "feeItemIds" to listOf(items.getValue("TUITION")), "requiresApproval" to false),
        )
        val granted = post(accountant, "/discount-grants", mapOf("studentId" to farida, "ruleId" to merit, "justification" to "الأولى على الصف العام الماضي")).id()
        post(owner, "/discount-grants/$granted/review", mapOf("decision" to "APPROVE"))
        post(accountant, "/discount-grants", mapOf("studentId" to adam, "ruleId" to merit, "justification" to "طلب ولي الأمر"))

        fun charge(grade: String, klass: String, ar: String, en: String, tuition: Long) {
            val fees = post(
                owner, "/fee-structures",
                mapOf(
                    "academicYearId" to year, "gradeNodeId" to nodes.getValue(grade), "name" to text(ar, en), "currency" to "EGP",
                    "lines" to listOf(mapOf("feeItemId" to items.getValue("TUITION"), "amount" to money(tuition)), mapOf("feeItemId" to items.getValue("BOOKS"), "amount" to money(150_000))),
                    "installmentPlans" to listOf(
                        mapOf(
                            "name" to text("ثلاثة أقساط", "Three installments"), "isDefault" to true,
                            "installments" to listOf(mapOf("dueOn" to today.minusDays(10), "sharePct" to 40), mapOf("dueOn" to today.plusDays(45), "sharePct" to 30), mapOf("dueOn" to today.plusDays(110), "sharePct" to 30)),
                        ),
                    ),
                ),
            )
            await(post(owner, "/fee-structures/${fees.id()}/assign", mapOf("installmentPlanId" to fees.get("installmentPlans").get(0).id(), "studentIds" to emptyList<String>(), "classIds" to listOf(klass)), idempotent = true))
        }
        charge("G7", classA, "مصروفات الصف الأول الإعدادي", "Grade 7 fees", 3_000_000)
        charge("G4", juniors, "مصروفات الصف الرابع", "Grade 4 fees", 2_500_000)

        fun owed(student: String) = get(owner, "/students/$student/ledger").get("balance").get("amountMinor").asLong()
        fun first(student: String) = get(owner, "/invoices?studentId=$student&limit=50").get("items").values().minBy { it.get("dueOn").asString() }.get("total").get("amountMinor").asLong()
        fun pay(student: String, amount: Long, method: String, more: Map<String, Any> = emptyMap()) =
            post(accountant, "/payments", mapOf("studentId" to student, "method" to method, "amount" to money(amount)) + more, idempotent = true)

        // Yesterday's drawer is counted and closed, a little short; today's is open.
        val closed = post(accountant, "/cashier-shifts", mapOf("branchId" to branch, "openingFloat" to money(50_000))).id()
        val everything = owed(youssef)
        pay(youssef, everything, "CASH", mapOf("shiftId" to closed)) // paid in full
        post(
            accountant, "/cashier-shifts/$closed/close",
            mapOf("denominations" to listOf(mapOf("valueMinor" to 20_000, "count" to (everything + 50_000) / 20_000)), "note" to "فرق بسيط في العهدة"),
        )
        val drawer = post(accountant, "/cashier-shifts", mapOf("branchId" to branch, "openingFloat" to money(50_000))).id()
        pay(layla, first(layla), "TRANSFER", mapOf("reference" to "TRX-55012")) // first installment paid
        val part = pay(mariam, 500_000, "CASH", mapOf("shiftId" to drawer)) // part paid; Adam has paid nothing and is late
        pay(farida, first(farida), "CARD", mapOf("reference" to "POS-7781"))
        post(accountant, "/payments/${part.id()}/reversals", mapOf("kind" to "REFUND", "amount" to money(100_000), "reason" to "سُجّل المبلغ بالزيادة"), idempotent = true)

        put(owner, "/finance/settings", mapOf("lateFee" to money(5_000), "lateFeeGraceDays" to 15, "reminderDaysBefore" to 3))
        post(owner, "/exchange-rates", mapOf("base" to "USD", "quote" to "EGP", "rate" to "48.25000000", "validFrom" to today))
        val repairs = post(owner, "/expense-categories", mapOf("name" to text("صيانة", "Maintenance"))).id()
        val supplies = post(owner, "/expense-categories", mapOf("name" to text("أدوات مكتبية", "Stationery"))).id()
        fun spend(category: String, amount: Long, what: String) = post(accountant, "/expenses", mapOf("branchId" to branch, "categoryId" to category, "amount" to money(amount), "spentOn" to today, "description" to what)).id()
        post(owner, "/expenses/${spend(repairs, 120_000, "إصلاح تكييف غرفة المعلمين")}/review", mapOf("decision" to "APPROVE"))
        post(owner, "/expenses/${spend(supplies, 900_000, "طابعة ملونة")}/review", mapOf("decision" to "REJECT", "comment" to "خارج الميزانية"))
        spend(supplies, 35_000, "أوراق وأقلام")
    }

    private fun payroll() {
        fun contract(staff: String, body: Map<String, Any>) = post(owner, "/staff/$staff/contracts", mapOf("startsOn" to today.minusMonths(6).withDayOfMonth(1)) + body)
        contract(ahmed, mapOf("kind" to "FULL_TIME", "payBasis" to "MONTHLY", "monthlySalary" to money(900_000)))
        contract(mona, mapOf("kind" to "FULL_TIME", "payBasis" to "MONTHLY", "monthlySalary" to money(850_000)))
        contract(karim, mapOf("kind" to "PART_TIME", "payBasis" to "MIXED", "monthlySalary" to money(500_000), "perSessionRate" to money(5_000)))
        // Last month is paid; this month is a draft.
        val paid = post(accountant, "/payroll-runs", mapOf("period" to YearMonth.from(today).minusMonths(1).toString(), "branchId" to branch)).id()
        post(owner, "/payroll-runs/$paid/workflow", mapOf("action" to "APPROVE"))
        post(owner, "/payroll-runs/$paid/workflow", mapOf("action" to "POST"))
        post(accountant, "/payroll-runs", mapOf("period" to YearMonth.from(today).toString(), "branchId" to branch))
    }

    // ── contact ──

    private fun chat() {
        fun say(token: String, conversation: String, vararg words: String) = words.map { post(token, "/conversations/$conversation/messages", mapOf("clientMsgId" to java.util.UUID.randomUUID().toString(), "body" to it)).id() }
        fun direct(token: String, other: String) = post(token, "/conversations", mapOf("kind" to "DIRECT", "memberIds" to listOf(other))).id()
        val teacher = staffUser(ahmed)

        val room = post(ahmedToken, "/conversations", mapOf("kind" to "CLASS", "contextRef" to classA)).id()
        say(ahmedToken, room, "صباح الخير، لا تنسوا ورقة عمل المعادلات غدًا.")
        say(pupilTokens.getValue(youssef), room, "تمام يا أستاذ، هل السؤال الخامس مطلوب؟")
        say(ahmedToken, room, "نعم، كل الأسئلة مطلوبة.")
        val question = direct(pupilTokens.getValue(layla), teacher)
        say(pupilTokens.getValue(layla), question, "السلام عليكم يا أستاذ، لم أفهم مثال الصفحة ١٤.")
        say(ahmedToken, question, "وعليكم السلام يا ليلى، نبدأ بتوحيد المقامات ثم نجمع البسطين. جربي وأخبريني.")
        val family = direct(tarek, teacher)
        say(tarek, family, "مساء الخير، كيف مستوى ليلى هذا الشهر؟")
        say(ahmedToken, family, "ممتازة، الأولى على الفصل في اختبار الكسور.")
        // Something a moderator has to look at.
        val rude = say(pupilTokens.getValue(adam), room, "هذا الواجب سخيف ولن أحله").single()
        post(pupilTokens.getValue(mariam), "/messages/$rude/report", mapOf("reason" to "INAPPROPRIATE", "note" to "أسلوب غير لائق"))
    }

    private fun tickets() {
        fun open(token: String, kind: String, category: String, subject: String, body: String, student: String? = null) =
            post(token, "/tickets", mapOf("kind" to kind, "category" to category, "subject" to subject, "body" to body) + if (student != null) mapOf("studentId" to student) else emptyMap())
        fun change(id: String, vararg body: Pair<String, Any>) = api.patch(owner, "/tickets/$id", mapOf(*body), version(get(owner, "/tickets/$id")))
        open(tarek, "COMPLAINT", "TRANSPORT", "تأخر الباص", "الباص يتأخر كل يوم نصف ساعة", layla)
        val working = open(hany, "REQUEST", "ACADEMIC", "مراجعة إضافية في الرياضيات", "هل يمكن تنظيم حصة تقوية؟", youssef).id()
        change(working, "priority" to "HIGH", "assigneeId" to staffUser(ahmed))
        post(ahmedToken, "/tickets/$working/comments", mapOf("body" to "سنفتح مجموعة يوم الثلاثاء بعد المدرسة."))
        post(owner, "/tickets/$working/comments", mapOf("body" to "يحتاج موافقة المديرة على القاعة", "internal" to true))
        val solved = open(tarek, "REQUEST", "FINANCE", "إيصال السداد", "لم يصلني إيصال القسط الأول", layla).id()
        post(owner, "/tickets/$solved/comments", mapOf("body" to "أُرسل الإيصال، ويمكنك تنزيله من شاشة المصروفات."))
        change(solved, "status" to "RESOLVED")
        val closed = open(hany, "SUGGESTION", "FACILITIES", "مظلة في الفناء", "الشمس شديدة وقت الفسحة").id()
        post(owner, "/tickets/$closed/comments", mapOf("body" to "فكرة جيدة، رُكّبت المظلة."))
        change(closed, "status" to "RESOLVED")
        change(closed, "status" to "CLOSED")
    }

    private fun announcements() {
        fun tell(title: String, en: String, body: String, audience: Map<String, Any>, critical: Boolean = false) =
            await(post(owner, "/announcements", mapOf("title" to text(title, en), "body" to text(body, body), "audience" to audience, "channels" to listOf("IN_APP"), "critical" to critical), idempotent = true))
        tell("اجتماع أولياء الأمور", "Parents' meeting", "يسعدنا حضوركم الأسبوع القادم الساعة السادسة مساءً.", mapOf("roles" to listOf("parent")))
        tell("تعديل موعد الحضور", "New starting time", "يبدأ الطابور الساعة ٧:٤٥ صباحًا.", mapOf("classIds" to listOf(classA)), critical = true)
        tell("تسليم الدرجات", "Marks are due", "برجاء إنهاء رصد درجات الشهر قبل الخميس.", mapOf("roles" to listOf("teacher")))
    }

    // ── office ──

    private fun admissions() {
        val stages = get(owner, "/admissions/stages").values().associate { it.get("key").asString() to it.id() }
        fun apply(ar: String, en: String, phone: String, day: Long, girl: Boolean = false) = post(
            registrar, "/admissions/applications",
            mapOf(
                "branchId" to branch, "academicYearId" to year, "targetGradeNodeId" to nodes.getValue("G1"),
                "applicant" to mapOf("branchId" to branch, "fullName" to text(ar, en), "birthDate" to today.minusYears(6).minusDays(day), "gender" to if (girl) "FEMALE" else "MALE"),
                "guardian" to mapOf("fullName" to text("ولي أمر $ar", "Guardian of $en"), "phone" to phone),
            ),
        ).id()
        fun move(id: String, stage: String, note: String) = post(owner, "/admissions/applications/$id/transition", mapOf("toStageId" to stages.getValue(stage), "note" to note))
        apply("نور وليد", "Nour Walid", "+201000000031", 10, girl = true)
        val interview = apply("حمزة شريف", "Hamza Sherif", "+201000000032", 20)
        move(interview, "interview", "مقابلة مع الأخصائية")
        post(owner, "/admissions/applications/$interview/interviews", mapOf("at" to at(nextSchoolDay(today.plusDays(2)), "10:00"), "interviewerId" to mona))
        val accepted = apply("جودي أيمن", "Joudy Ayman", "+201000000033", 30, girl = true)
        move(accepted, "interview", "تمت")
        move(accepted, "accepted", "ممتازة")
        val enrolled = apply("مالك ياسر", "Malek Yasser", "+201000000034", 40)
        move(enrolled, "interview", "تمت")
        move(enrolled, "accepted", "مقبول")
        post(owner, "/admissions/applications/$enrolled/enroll", mapOf("classSectionId" to classes.getValue("G1-A").id()))
        move(apply("ياسين حاتم", "Yassin Hatem", "+201000000035", 50), "rejected", "السن أقل من المطلوب")
    }

    private fun bus() {
        val route = post(
            owner, "/addons/transport/routes",
            mapOf(
                "name" to text("خط مصر الجديدة", "Heliopolis line"), "vehiclePlate" to "أ ب ج 123", "driverStaffId" to driver, "capacity" to 30,
                "stops" to listOf(
                    mapOf("name" to "ميدان روكسي", "lat" to 30.0917, "lng" to 31.3133, "studentIds" to listOf(youssef)),
                    mapOf("name" to "ميدان تريومف", "lat" to 30.1030, "lng" to 31.3405, "studentIds" to listOf(layla, omar)),
                ),
            ),
        ).id()
        // One trip finished, one on the road now.
        val morning = post(driverToken, "/addons/transport/routes/$route/trips", mapOf("direction" to "TO_SCHOOL")).id()
        post(driverToken, "/addons/transport/trips/$morning/end")
        val home = post(driverToken, "/addons/transport/routes/$route/trips", mapOf("direction" to "FROM_SCHOOL")).id()
        post(driverToken, "/addons/transport/trips/$home/positions", listOf(mapOf("lat" to 30.0950, "lng" to 31.3200, "speedKmh" to 32, "at" to Instant.now())))
    }

    private fun product(sku: String, ar: String, en: String, category: String, price: Long, stock: Int, allergens: List<String> = emptyList()): String {
        val id = post(owner, "/addons/inventory/products", mapOf("sku" to sku, "name" to text(ar, en), "category" to category, "price" to money(price), "allergens" to allergens, "reorderLevel" to 5)).id()
        post(owner, "/addons/inventory/stock-movements", mapOf("productId" to id, "kind" to "RECEIPT", "quantity" to stock))
        return id
    }

    private fun shop() {
        val juice = product("JUICE", "عصير برتقال", "Orange juice", "FOOD", 1_000, 50)
        val sandwich = product("SANDWICH", "ساندويتش جبنة", "Cheese sandwich", "FOOD", 1_500, 40)
        val biscuit = product("BISCUIT", "بسكويت بالفول السوداني", "Peanut biscuit", "FOOD", 700, 4) // below its reorder level
        val shirt = product("SHIRT", "قميص مدرسي", "School shirt", "UNIFORM", 25_000, 50)
        product("BOOK7", "كتاب الرياضيات", "Maths book", "BOOK", 12_000, 30)

        part("shop sales") {
            post(accountant, "/addons/pos/sales", mapOf("lines" to listOf(mapOf("productId" to shirt, "quantity" to 2)), "method" to "CASH"), idempotent = true)
        }
        part("canteen wallets") {
            // Layla has money and a daily limit, and may not buy the biscuit; Youssef's wallet is nearly empty.
            api.patch(tarek, "/addons/canteen/wallets/$layla", mapOf("dailyLimit" to money(5_000), "blockedProductIds" to listOf(biscuit)))
            post(accountant, "/addons/canteen/wallets/$layla/deposits", mapOf("amount" to money(20_000), "method" to "CASH"), idempotent = true)
            post(accountant, "/addons/canteen/wallets/$youssef/deposits", mapOf("amount" to money(3_000), "method" to "CASH"), idempotent = true)
            fun buy(student: String, vararg lines: Pair<String, Int>) = post(
                owner, "/addons/canteen/purchases",
                mapOf("studentQr" to get(owner, "/students/$student/id-card").get("qrPayload").asString(), "lines" to lines.map { (p, n) -> mapOf("productId" to p, "quantity" to n) }), idempotent = true,
            )
            buy(layla, juice to 1, sandwich to 1)
            buy(youssef, sandwich to 1)
            post(tarek, "/addons/canteen/wallets/$omar/top-ups", mapOf("amount" to money(10_000)))
        }
    }

    private fun library() {
        fun book(title: String, author: String, vararg barcodes: String) =
            post(owner, "/addons/library/items", mapOf("title" to title, "authors" to listOf(author), "language" to "ar", "copies" to barcodes.map { mapOf("barcode" to it) }))
        book("حكايات من مصر", "هدى علي", "LIB-1", "LIB-2")
        book("رحلة إلى المريخ", "نبيل فاروق", "LIB-3")
        book("كليلة ودمنة", "ابن المقفع", "LIB-4")
        put(owner, "/addons/library/settings", mapOf("finePerDay" to money(200), "maxLoans" to 2))
        fun lend(barcode: String, who: String, days: Long) = post(owner, "/addons/library/loans", mapOf("itemCopyBarcode" to barcode, "borrowerId" to who, "dueOn" to today.plusDays(days))).id()
        lend("LIB-1", layla, 7)
        lend("LIB-3", youssef, 1)
        post(owner, "/addons/library/loans/${lend("LIB-4", mariam, 7)}/return")
        post(owner, "/addons/library/copies/LIB-2/status", mapOf("status" to "LOST"))
    }

    private fun events() {
        val trip = at(nextSchoolDay(today.plusDays(10)), "08:30")
        val id = post(
            owner, "/addons/events",
            mapOf(
                "kind" to "TRIP", "title" to text("رحلة المتحف المصري الكبير", "Grand Egyptian Museum trip"), "startsAt" to trip, "endsAt" to trip.plus(7, ChronoUnit.HOURS), "location" to "الجيزة",
                "fee" to money(25_000), "capacity" to 40, "consentDeadline" to trip.minus(2, ChronoUnit.DAYS), "audienceClassIds" to listOf(classA),
            ),
        ).id()
        post(tarek, "/addons/events/$id/consents", mapOf("studentId" to layla, "consent" to true))
        post(hany, "/addons/events/$id/consents", mapOf("studentId" to youssef, "consent" to false))
        val sports = at(nextSchoolDay(today.plusDays(16)), "09:00")
        post(owner, "/addons/events", mapOf("kind" to "EVENT", "title" to text("اليوم الرياضي", "Sports day"), "startsAt" to sports, "endsAt" to sports.plus(4, ChronoUnit.HOURS)))
        val off = post(owner, "/addons/events", mapOf("kind" to "COMPETITION", "title" to text("مسابقة الخط العربي", "Calligraphy contest"), "startsAt" to sports.plus(2, ChronoUnit.DAYS))).id()
        post(owner, "/addons/events/$off/cancel", mapOf("reason" to "تعارض مع الامتحانات"))

        val fields = listOf(
            mapOf("key" to "score", "type" to "RATING", "label" to text("تقييمك للمدرسة", "Rate the school"), "required" to true),
            mapOf("key" to "best", "type" to "SINGLE", "label" to text("أكثر ما أعجبك", "What you liked most"), "options" to listOf(text("المعلمون", "Teachers"), text("الأنشطة", "Activities"), text("المتابعة", "Follow-up"))),
            mapOf("key" to "note", "type" to "TEXTAREA", "label" to text("ملاحظات", "Notes")),
        )
        val survey = post(owner, "/addons/forms", mapOf("kind" to "SURVEY", "title" to text("رضا أولياء الأمور", "Parents' satisfaction"), "anonymous" to true, "audience" to listOf("PARENT"), "fields" to fields)).id()
        post(hany, "/addons/forms/$survey/responses", mapOf("answers" to mapOf("score" to 4, "best" to 0, "note" to "نحتاج أنشطة أكثر")))
        post(
            owner, "/addons/forms",
            mapOf("kind" to "FORM", "title" to text("اختيار النشاط المدرسي", "Choose your activity"), "audience" to listOf("STUDENT"), "fields" to listOf(mapOf("key" to "club", "type" to "SINGLE", "label" to text("النشاط", "Activity"), "required" to true, "options" to listOf(text("كرة القدم", "Football"), text("الرسم", "Drawing"), text("الروبوت", "Robotics"))))),
        )

        val template = post(
            owner, "/addons/certificates/templates",
            mapOf("title" to text("شهادة تقدير", "Certificate of merit"), "body" to "تشهد {{institution}} أن {{name}} تفوق في {{subject}}.", "locale" to "ar", "signatory" to "مديرة المدرسة"),
        ).id()
        post(owner, "/addons/certificates", mapOf("templateId" to template, "recipientIds" to listOf(layla, mariam), "fields" to mapOf("subject" to "الرياضيات")))
    }

    private fun staffDays() {
        put(owner, "/addons/hr/settings", mapOf("annualDays" to 21))
        val day = nextSchoolDay(today.plusDays(8))
        fun ask(token: String, kind: String, days: Long, reason: String) = post(token, "/addons/hr/leave-requests", mapOf("kind" to kind, "from" to day, "to" to day.plusDays(days), "reason" to reason)).id()
        post(owner, "/addons/hr/leave-requests/${ask(monaToken, "ANNUAL", 1, "ظرف عائلي")}/review", mapOf("decision" to "APPROVE", "comment" to "موافق"))
        post(owner, "/addons/hr/leave-requests/${ask(karimToken, "UNPAID", 5, "سفر")}/review", mapOf("decision" to "REJECT", "comment" to "فترة امتحانات"))
        ask(ahmedToken, "SICK", 0, "كشف طبي")
        listOf(ahmed, mona).forEach { post(owner, "/staff-attendance", mapOf("staffId" to it, "direction" to "IN")) }
    }

    private fun followUp() {
        post(
            ahmedToken, "/improvement-plans",
            mapOf(
                "studentId" to adam, "startsOn" to today, "reviewsOn" to today.plusDays(30), "parentVisible" to true,
                "goals" to listOf(mapOf("subjectId" to subjects.getValue("MATH"), "description" to text("إتقان جمع الكسور", "Master adding fractions"), "measure" to "٨ من ١٠ في الاختبار القصير", "followUps" to listOf(mapOf("dueOn" to today.plusDays(14))))),
            ),
        )
        post(manager, "/observations", mapOf("teacherId" to ahmed, "classSectionId" to classA, "subjectId" to subjects.getValue("MATH"), "observedOn" to today, "scores" to mapOf("planning" to 5, "delivery" to 4), "notes" to "عرض منظم ومشاركة جيدة"))
        val survey = post(
            owner, "/surveys",
            mapOf(
                "title" to text("رأيك في معلمك", "About your teacher"), "audience" to "BOTH", "opensOn" to today, "closesOn" to today.plusDays(21),
                "questions" to listOf(mapOf("key" to "clear", "text" to text("يشرح بوضوح", "Explains clearly")), mapOf("key" to "fair", "text" to text("يعامل الجميع بعدل", "Is fair to everyone"))),
            ),
        ).id()
        listOf(youssef, mariam).forEach { who -> post(pupilTokens.getValue(who), "/surveys/$survey/responses", mapOf("subjectTeacherId" to ahmed, "answers" to mapOf("clear" to 5, "fair" to 4))) }
        post(tarek, "/privacy/requests", mapOf("kind" to "ACCESS", "subjectUserId" to studentUser(layla), "details" to "نسخة من بيانات ابنتي"))
    }

    private fun tutoring() {
        val offering = post(
            owner, "/tutoring/offerings",
            mapOf(
                "branchId" to branch, "subjectId" to subjects.getValue("MATH"), "gradeNodeId" to nodes.getValue("G7"), "teacherId" to ahmed, "title" to text("مجموعة تقوية رياضيات", "Maths support group"),
                "pricing" to "PER_SESSION", "price" to money(8_000), "capacity" to 10, "teacherSharePct" to 60, "openToExternal" to false,
                "cancellationPolicy" to mapOf("fullRefundHoursBefore" to 24, "partialRefundHoursBefore" to 6, "partialRefundPct" to 50),
            ),
        ).id()
        val first = at(generateSequence(today.plusDays(2)) { it.plusDays(1) }.first { it.dayOfWeek.value == 2 }, "15:00")
        val sessions = post(owner, "/tutoring/offerings/$offering/sessions", (0L..2L).map { w -> first.plus(7 * w, ChronoUnit.DAYS).let { mapOf("startsAt" to it, "endsAt" to it.plusSeconds(3_600)) } })
        post(tarek, "/tutoring/bookings", mapOf("sessionId" to sessions.get(0).id(), "payAt" to "CENTER", "learnerId" to layla), idempotent = true)
    }

    private fun moves() {
        val gone = student("زياد عمرو", "Ziad Amr", today.minusYears(12).minusDays(100), "G7-B")
        post(owner, "/students/$gone/lifecycle", mapOf("action" to "WITHDRAW", "effectiveOn" to today, "reason" to "انتقال الأسرة إلى محافظة أخرى"))
        val moved = student("هنا مصطفى", "Hana Mostafa", today.minusYears(12).minusDays(120), "G7-B", female = true)
        post(owner, "/students/$moved/lifecycle", mapOf("action" to "TRANSFER_CLASS", "effectiveOn" to today, "targetClassId" to classes.getValue("G8-A").id(), "reason" to "طلب ولي الأمر"))
    }

    private fun pools(bank: List<String>) {
        fun pool(ar: String, en: String, questions: List<String>) = post(ahmedToken, "/question-pools", mapOf("subjectId" to subjects.getValue("MATH"), "name" to text(ar, en), "questionIds" to questions))
        pool("أسئلة اختيارية سريعة", "Quick objective questions", bank.take(6))
        pool("أسئلة تحتاج خطوات", "Questions with working", bank.drop(6))
    }

    private fun reports() {
        fun column(field: String, aggregation: String? = null) = listOfNotNull("field" to field, aggregation?.let { "aggregation" to it }).toMap()
        fun save(ar: String, en: String, source: String, columns: List<Map<String, String>>, roles: List<String>, more: Map<String, Any> = emptyMap()) =
            post(owner, "/reports", mapOf("name" to text(ar, en), "source" to source, "columns" to columns, "sharedWithRoles" to roles) + more)
        save(
            "المتأخرات حسب الفصل", "Overdue fees by class", "invoices", listOf(column("class"), column("number", "COUNT"), column("balance", "SUM")), listOf("accountant", "branch-manager"),
            mapOf("groupBy" to listOf("class"), "filters" to listOf(mapOf("field" to "status", "op" to "EQ", "value" to "OVERDUE")), "sort" to listOf(mapOf("field" to "balance_sum", "dir" to "DESC"))),
        )
        save(
            "التحصيل حسب طريقة الدفع", "Collections by payment method", "payments", listOf(column("method"), column("amount", "COUNT"), column("amount", "SUM")), listOf("accountant"),
            mapOf("groupBy" to listOf("method")),
        )
        save(
            "الغياب والتأخير حسب الطالب", "Absence by student", "attendance", listOf(column("class"), column("student"), column("absences", "SUM"), column("minutesLate", "SUM")), listOf("branch-manager", "supervisor"),
            mapOf("groupBy" to listOf("class", "student"), "sort" to listOf(mapOf("field" to "absences_sum", "dir" to "DESC"))),
        )
        save("نتائج المواد", "Subject results", "results", listOf("student", "subject", "period", "percent", "grade", "outcome").map { column(it) }, listOf("supervisor"))
    }

    /** The school's own report card; every other paper prints in the built-in layout. */
    private fun templates() {
        val starter = get(owner, "/document-templates/kinds").values().first { it.get("kind").asString() == "REPORT_CARD" }.get("starters").get("ar")
        post(
            owner, "/document-templates",
            mapOf(
                "kind" to "REPORT_CARD", "locale" to "ar", "name" to "شهادة المدرسة", "isDefault" to true,
                "html" to starter.get("html").asString() + "\n<p class=\"motto\">العلم نور</p>", "css" to starter.get("css").asString() + "\n.motto { margin-top: 10mm; text-align: center; color: #0F6E56; font-weight: 700; }",
            ),
        )
    }
}
