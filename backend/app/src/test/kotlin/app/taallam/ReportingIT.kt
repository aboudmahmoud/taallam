package app.taallam

import app.taallam.testsupport.FinanceTest
import org.apache.poi.ss.usermodel.WorkbookFactory
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import tools.jackson.databind.JsonNode
import java.net.URI

/** M35: global search, general export and the report builder, all within the caller's permissions and scope. */
class ReportingIT : FinanceTest() {
    private fun code(r: Response) = r.body?.get("code")?.asString()

    private fun download(token: String, job: JsonNode): ByteArray {
        val done = awaitJob(token, job.get("id").asString())
        assertThat(done.get("status").asString()).withFailMessage { done.toString() }.isEqualTo("SUCCEEDED")
        val url = URI(call("GET", "/api/v1/files/${done.get("resultFileId").asString()}", token = token).expect(200).get("downloadUrl").asString())
        return getBytes(url.rawPath + "?" + url.rawQuery, token).also { assertThat(it.first).isEqualTo(200) }.second
    }

    @Test
    fun `search, reports and exports stay inside the caller's scope`() {
        val today = schoolToday()
        val f = feeSchool("reporting", "+201000003401")
        val owner = f.s.token
        val ahmed = createStudent(f.s, "أحمد عبد الرحمٰن").also { enroll(f.s, it, "G1-A", today.minusDays(30)) }
        val fatma = createStudent(f.s, "فاطمة الزهراء", gender = "FEMALE").also { enroll(f.s, it, "G1-B", today.minusDays(30)) }
        createStudent(f.s, "=2+5").also { enroll(f.s, it, "G1-A", today.minusDays(30)) }
        guardian(owner, ahmed, "+201034010001", "والد أحمد")
        assign(f, studentIds = listOf(ahmed, fatma))
        val teacher = createStaff(f.s, "المعلم كريم", "+201034010009", listOf("MATH"))
        call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to f.s.yearId, "teacherId" to teacher, "subjectId" to f.s.subjects["MATH"], "classSectionId" to f.s.classes["G1-A"], "validFrom" to today.minusDays(30)), owner,
        ).expect(201)
        val teacherUser = call("GET", "/api/v1/staff/$teacher", token = owner).expect(200).get("userId").asString()
        grantRole(owner, teacherUser, "teacher", "ASSIGNMENTS", teacher)
        val teacherToken = loginOtp("reporting", "+201034010009").first
        val parent = loginOtp("reporting", "+201034010001").first
        val office = createStaff(f.s, "منى الحسابات", "+201034010008")
        grantRole(owner, call("GET", "/api/v1/staff/$office", token = owner).expect(200).get("userId").asString(), "accountant", "BRANCH", f.s.branchId)
        val accountant = loginOtp("reporting", "+201034010008").first

        // ── search ──
        fun search(token: String, q: String, more: String = "") = call("GET", "/api/v1/search?q=${java.net.URLEncoder.encode(q, "UTF-8")}$more", token = token).expect(200).values().toList()
        fun students(token: String, q: String) = search(token, q, "&types=STUDENT").map { it.get("id").asString() }
        listOf("احمد", "أحمد عبد الرحمن", "أَحْمَد", "عبد الرحم").forEach { assertThat(students(owner, it)).describedAs(it).containsExactly(ahmed) }
        listOf("فاطمه", "الزهراء").forEach { assertThat(students(owner, it)).describedAs(it).containsExactly(fatma) }
        assertThat(students(teacherToken, "احمد")).containsExactly(ahmed)
        assertThat(students(teacherToken, "فاطمة")).isEmpty() // G1-B is not their class
        assertThat(students(parent, "فاطمة")).isEmpty()
        assertThat(search(parent, "كريم", "&types=STAFF")).isEmpty()
        val mixed = search(owner, "أحمد")
        assertThat(mixed.map { it.get("type").asString() }).contains("STUDENT", "GUARDIAN")
        assertThat(mixed.first { it.get("type").asString() == "STUDENT" }.get("deepLink").asString()).isEqualTo("/students/$ahmed")
        val number = invoicesOf(owner, ahmed).first().get("number").asString()
        assertThat(search(owner, number).map { it.get("type").asString() }).containsExactly("INVOICE")
        assertThat(search(teacherToken, number)).isEmpty()
        assertThat(search(owner, "رياض", "&types=SUBJECT")).isNotEmpty()
        assertThat(code(call("GET", "/api/v1/search?q=%20%25", token = owner))).isEqualTo("query-too-short")
        assertThat(code(call("GET", "/api/v1/search?q=abc&types=NOPE", token = owner))).isEqualTo("unknown-type")
        assertThat(call("GET", "/api/v1/search?q=abc").status).isEqualTo(401)

        // ── sources follow permissions ──
        fun sources(token: String, path: String = "/api/v1/reports/sources") = call("GET", path, token = token).expect(200).values().map { it.get("key").asString() }
        assertThat(sources(owner)).contains("students", "staff", "classes", "attendance", "results", "homework", "invoices", "payments", "tickets")
        assertThat(sources(accountant)).contains("invoices", "payments").doesNotContain("results")
        assertThat(call("GET", "/api/v1/reports/sources", token = teacherToken).status).isEqualTo(403)
        assertThat(sources(teacherToken, "/api/v1/exports/sources")).contains("students").doesNotContain("invoices", "payments")

        // ── reports ──
        val definition = mapOf(
            "name" to mapOf("ar" to "المتبقي لكل فصل", "en" to "Balance per class"), "source" to "invoices",
            "columns" to listOf(mapOf("field" to "class"), mapOf("field" to "number", "aggregation" to "COUNT"), mapOf("field" to "balance", "aggregation" to "SUM")),
            "groupBy" to listOf("class"), "sort" to listOf(mapOf("field" to "balance_sum", "dir" to "DESC")), "sharedWithRoles" to listOf("accountant"),
        )
        val preview = call("POST", "/api/v1/reports/preview", definition, owner).expect(200)
        assertThat(preview.get("rows").size()).isEqualTo(2)
        assertThat(preview.get("rows").values().sumOf { it.get("number_count").asInt() }).isEqualTo(6)
        assertThat(preview.get("rows").values().map { it.get("balance_sum").asLong() }).containsExactly(3_150_000, 3_150_000)
        assertThat(preview.get("totals").get("balance_sum").asLong()).isEqualTo(6_300_000)
        assertThat(preview.get("currency").asString()).isEqualTo("EGP")
        val saved = call("POST", "/api/v1/reports", definition, owner).expect(201)
        val id = saved.get("id").asString()
        assertThat(call("GET", "/api/v1/reports", token = accountant).expect(200).values().single().get("mine").asBoolean()).isFalse()
        assertThat(call("POST", "/api/v1/reports/$id/run", emptyMap<String, Any>(), accountant).expect(200).get("totals").get("balance_sum").asLong()).isEqualTo(6_300_000)
        // A run may narrow the report: only what is due later than next month.
        val later = call("POST", "/api/v1/reports/$id/run", mapOf("dueOn" to mapOf("op" to "GT", "value" to today.plusDays(30))), accountant).expect(200)
        assertThat(later.get("totals").get("balance_sum").asLong()).isEqualTo(1_890_000)
        assertThat(code(call("PUT", "/api/v1/reports/$id", definition, accountant))).isEqualTo("report-read-only")
        assertThat(call("GET", "/api/v1/reports/$id", token = teacherToken).status).isEqualTo(403)
        fun bad(change: Map<String, Any?>) = assertThat(code(call("POST", "/api/v1/reports/preview", definition + change, owner))).describedAs(change.toString())
        bad(mapOf("source" to "identity.user")).isEqualTo("unknown-source")
        bad(mapOf("columns" to listOf(mapOf("field" to "class; drop table x")))).isEqualTo("invalid-report")
        bad(mapOf("columns" to listOf(mapOf("field" to "number")))).isEqualTo("invalid-report") // neither grouped nor aggregated
        bad(mapOf("columns" to listOf(mapOf("field" to "class"), mapOf("field" to "student", "aggregation" to "SUM")))).isEqualTo("invalid-report")
        bad(mapOf("filters" to listOf(mapOf("field" to "dueOn", "op" to "GTE", "value" to "yesterday")))).isEqualTo("invalid-report")
        bad(mapOf("filters" to listOf(mapOf("field" to "status", "op" to "EQ", "value" to "NOPE")))).isEqualTo("invalid-report")
        // Arabic text filters forgive hamza and ta marbuta, and dates group by month.
        val byMonth = call(
            "POST", "/api/v1/reports/preview",
            mapOf(
                "source" to "invoices", "columns" to listOf(mapOf("field" to "dueOn.month"), mapOf("field" to "total", "aggregation" to "SUM")), "groupBy" to listOf("dueOn.month"),
                "filters" to listOf(mapOf("field" to "student", "op" to "CONTAINS", "value" to "فاطمه")),
            ), owner,
        ).expect(200)
        assertThat(byMonth.get("totals").get("total_sum").asLong()).isEqualTo(3_150_000)
        assertThat(byMonth.get("rows").values().map { it.get("dueOn.month").asString() }).isSorted().allMatch { it.matches(Regex("\\d{4}-\\d{2}")) }

        // Another institution finds, sees and runs nothing of this one.
        provision("reporting-other", "+201000003402")
        val stranger = loginOtp("reporting-other", "+201000003402").first
        assertThat(search(stranger, "أحمد عبد")).isEmpty()
        assertThat(call("POST", "/api/v1/reports/$id/run", emptyMap<String, Any>(), stranger).status).isEqualTo(404)
        assertThat(call("POST", "/api/v1/reports/preview", definition, stranger).expect(200).get("rows").size()).isZero()

        // ── files ──
        val csv = download(teacherToken, call("POST", "/api/v1/exports", mapOf("entity" to "students", "format" to "CSV", "columns" to listOf("name", "gender", "class")), teacherToken).expect(202)).toString(Charsets.UTF_8)
        assertThat(csv).startsWith("\uFEFFStudent name,Gender,Class\r\n").contains("أحمد عبد الرحمٰن,Male", "'=2+5").doesNotContain("فاطمة")
        val xlsx = download(accountant, call("POST", "/api/v1/reports/$id/run?format=XLSX", emptyMap<String, Any>(), accountant).expect(202))
        WorkbookFactory.create(xlsx.inputStream()).use { wb ->
            val sheet = wb.getSheetAt(0)
            assertThat(sheet.sheetName).isEqualTo("Balance per class")
            assertThat(sheet.getRow(0).getCell(2).stringCellValue).isEqualTo("Total: Balance")
            assertThat(sheet.getRow(3).getCell(2).numericCellValue).isEqualTo(63_000.0)
        }
        assertThat(code(call("POST", "/api/v1/exports", mapOf("entity" to "invoices", "format" to "CSV"), teacherToken))).isEqualTo("unknown-source")
        assertThat(code(call("POST", "/api/v1/exports", mapOf("entity" to "students", "format" to "DOCX"), owner))).isEqualTo("unsupported-format")
        assertThat(call("POST", "/api/v1/exports", mapOf("entity" to "students", "format" to "CSV"), parent).status).isEqualTo(403)
        val audit = call("GET", "/api/v1/audit-events?action=common.export", token = owner).expect(200).get("items").values()
        assertThat(audit.map { it.get("after").get("source").asString() }).contains("students", "invoices")

        val renamed = call("PUT", "/api/v1/reports/$id", definition + mapOf("sharedWithRoles" to emptyList<String>()), owner, mapOf("If-Match" to "\"0\"")).expect(200)
        assertThat(renamed.get("version").asLong()).isEqualTo(1)
        assertThat(call("PUT", "/api/v1/reports/$id", definition, owner, mapOf("If-Match" to "\"0\"")).status).isEqualTo(412)
        assertThat(call("GET", "/api/v1/reports/$id", token = accountant).status).isEqualTo(404)
        call("DELETE", "/api/v1/reports/$id", token = owner).expect(204)
        assertThat(call("GET", "/api/v1/reports", token = owner).expect(200).size()).isZero()
    }

    @Test
    fun `every source runs with all its columns`() {
        provision("reporting-all", "+201000003403")
        val owner = loginOtp("reporting-all", "+201000003403").first
        call("GET", "/api/v1/reports/sources", token = owner).expect(200).values().forEach { s ->
            val columns = s.get("fields").values().map { mapOf("field" to it.get("key").asString()) }
            call("POST", "/api/v1/reports/preview", mapOf("source" to s.get("key").asString(), "columns" to columns), owner).expect(200)
        }
    }
}
