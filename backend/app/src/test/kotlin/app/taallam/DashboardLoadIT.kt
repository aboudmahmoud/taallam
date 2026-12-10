package app.taallam

import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.junit.jupiter.api.condition.DisabledIfEnvironmentVariable
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.ConcurrentLinkedQueue
import java.util.concurrent.Executors
import java.util.concurrent.ThreadLocalRandom

/**
 * AT-9.3: dashboards and reports answer in p95 < 2 s for a school of 5,000 students, under the request mix and think time
 * of `load/k6/dashboards-5000.js` (50 members of staff). The read models are filled directly: 8 subjects × 8 assessments
 * per class (320,000 marks) and 120 school days of attendance (600,000 rows).
 *
 * A measurement of the machine as much as of the code, so it does not run on GitHub's shared 4-core runners. There the
 * target is missed (p95 about 10 s, see ADR-0020); run it on the hardware whose capacity you want to know.
 */
@DisabledIfEnvironmentVariable(named = "GITHUB_ACTIONS", matches = "true", disabledReason = "measures the machine")
class DashboardLoadIT : SchoolTest() {
    @Autowired lateinit var jdbc: JdbcTemplate
    @Autowired lateinit var tx: TenantTransactions

    private val users = 50
    private val seconds = 20L

    @Test
    fun `dashboards answer within two seconds for 5000 students`() {
        val code = "analytics-load"
        provision(code, "+201000009301")
        val (owner, _) = loginOtp(code, "+201000009301")
        val today = schoolToday()
        val s = setupSchool(owner, yearStart = today.minusDays(200), yearEnd = today.plusDays(160), gradeCodes = setOf("G1"))
        val tenant = tenancy.findTenantIdByCode(code)!!
        val subject = s.subjects.values.first()
        val realClass = s.classes.values.first()

        tx.asSystem(tenant) {
            jdbc.execute("create temp table load_class on commit drop as select n, case when n = 0 then '$realClass'::uuid else gen_random_uuid() end id from generate_series(0, 199) n")
            jdbc.execute("create temp table load_student on commit drop as select g.k n, gen_random_uuid() id, c.id class_id from generate_series(0, 4999) g(k) join load_class c on c.n = g.k % 200")
            jdbc.execute("create temp table load_subject on commit drop as select n, case when n = 0 then '$subject'::uuid else gen_random_uuid() end id from generate_series(0, 7) n")
            jdbc.update(
                """insert into analytics.assessment_fact(tenant_id, assessment_id, subject_id, group_id, class_section_id, branch_id, academic_year_id, grading_period_id, category,
                     held_on, effective_on, max_marks)
                   select ?, gen_random_uuid(), s.id, c.id, c.id, ?::uuid, ?::uuid, gen_random_uuid(), 'QUIZ', ?::date - k * 20, ?::date - k * 20, 10
                   from load_class c cross join load_subject s cross join generate_series(0, 7) k""",
                tenant, s.branchId, s.yearId, today, today,
            )
            val marks = jdbc.update(
                """insert into analytics.mark_fact(tenant_id, assessment_id, student_id, subject_id, group_id, effective_on, academic_year_id, earned, possible, counted)
                   select a.tenant_id, a.assessment_id, st.id, a.subject_id, a.group_id, a.effective_on, a.academic_year_id, round((random() * 10)::numeric, 1), 10, true
                   from analytics.assessment_fact a join load_student st on st.class_id = a.group_id""",
            )
            val attendance = jdbc.update(
                """insert into analytics.attendance_fact(tenant_id, session_id, student_id, on_date, class_section_id, branch_id, status)
                   select ?, d.sid, st.id, d.day, st.class_id, ?::uuid, case when random() < 0.93 then 'PRESENT' else 'ABSENT' end
                   from load_student st join (select c.id class_id, ?::date - k as day, gen_random_uuid() sid from load_class c cross join generate_series(0, 119) k) d on d.class_id = st.class_id""",
                tenant, s.branchId, today,
            )
            assertThat(marks).isEqualTo(320_000)
            assertThat(attendance).isEqualTo(600_000)
        }
        // What autovacuum does on a live server; without statistics the planner guesses, and the result depends on when it ran.
        analyze()
        val students = tx.asSystem(tenant) { jdbc.queryForList("select distinct student_id from analytics.mark_fact limit 200", String::class.java) }

        val mix: List<Pair<Double, () -> Pair<String, String>>> = listOf(
            0.25 to { "dashboard-branch" to "/api/v1/dashboards/branch?scopeId=${s.branchId}" },
            0.40 to { "dashboard-institution" to "/api/v1/dashboards/institution" },
            0.60 to { "dashboard-class" to "/api/v1/dashboards/class?scopeId=$realClass" },
            0.75 to { "subject-analytics" to "/api/v1/analytics/subjects?subjectId=$subject&periodKind=RANGE" },
            0.95 to { "student-subjects" to "/api/v1/analytics/students/${students.random()}/subjects?periodKind=RANGE" },
            1.00 to { "early-warnings" to "/api/v1/analytics/early-warnings?classId=$realClass" },
        )
        mix.forEach { (_, r) -> call("GET", r().second, token = owner).expect(200) } // warm-up: JIT and the plan cache

        val times = ConcurrentHashMap<String, ConcurrentLinkedQueue<Long>>()
        val failures = ConcurrentLinkedQueue<String>()
        val end = System.nanoTime() + seconds * 1_000_000_000
        Executors.newVirtualThreadPerTaskExecutor().use { pool ->
            repeat(users) {
                pool.submit {
                    Thread.sleep(ThreadLocalRandom.current().nextLong(2_000))
                    while (System.nanoTime() < end) {
                        val roll = Math.random()
                        val (name, path) = mix.first { roll < it.first }.second()
                        val start = System.nanoTime()
                        val res = runCatching { call("GET", path, token = owner) }
                        times.computeIfAbsent(name) { ConcurrentLinkedQueue() }.add((System.nanoTime() - start) / 1_000_000)
                        if (res.getOrNull()?.status != 200) failures += "$name: ${res.getOrNull()?.status ?: res.exceptionOrNull()}"
                        Thread.sleep(1_000 + ThreadLocalRandom.current().nextLong(2_000))
                    }
                }
            }
        }
        fun p95(v: Collection<Long>) = v.sorted()[((v.size * 95 + 99) / 100 - 1).coerceAtLeast(0)]
        val report = times.entries.sortedBy { it.key }.joinToString("\n") { (k, v) -> "$k n=${v.size} p50=${v.sorted()[v.size / 2]}ms p95=${p95(v)}ms max=${v.max()}ms" }
        println("AT-9.3\n$report")
        assertThat(failures).isEmpty()
        assertThat(times.values).allSatisfy { v -> assertThat(p95(v)).describedAs(report).isLessThan(2_000) }
    }
}
