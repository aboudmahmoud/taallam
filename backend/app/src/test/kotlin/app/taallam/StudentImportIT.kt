package app.taallam

import app.taallam.testsupport.School
import app.taallam.testsupport.SchoolTest
import org.apache.poi.xssf.usermodel.XSSFWorkbook
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.io.ByteArrayInputStream
import java.io.ByteArrayOutputStream
import java.time.LocalDate

/** AT-2.2: a 500-row Arabic xlsx with 7 invalid rows; dry run reports exactly those; commit imports 493 in < 30 s. */
class StudentImportIT : SchoolTest() {

    private val headers = listOf(
        "fullNameAr", "fullNameEn", "birthDate", "gender", "nationalId", "classCode", "guardianName", "guardianPhone", "guardianRelation",
    )

    /** Indexes (0-based data rows) that are made invalid, each in a different way. */
    private val invalid = mapOf(
        8 to "fullNameAr", 48 to "birthDate", 98 to "gender", 148 to "guardianPhone", 198 to "nationalId", 248 to "nationalId", 298 to "classCode",
    )

    private data class Row(val values: Map<String, Any?>)

    private fun rows(): List<Row> = (0 until 500).map { i ->
        val birth = LocalDate.of(2012 + i % 8, 1 + i % 12, 1 + i % 28)
        val nid = "3" + "%02d%02d%02d".format(birth.year % 100, birth.monthValue, birth.dayOfMonth) + "01" + "%04d".format(i) + "1"
        // Two siblings per guardian: phones repeat for i and i+1.
        val phone = "010" + "%08d".format(10_000_000 + i / 2)
        val values = mutableMapOf<String, Any?>(
            "fullNameAr" to "طالب رقم ${i + 1} محمد", "fullNameEn" to "Student ${i + 1}",
            // Half the dates are real Excel date cells, half are day-first text.
            "birthDate" to if (i % 2 == 0) birth else "%d/%d/%d".format(birth.dayOfMonth, birth.monthValue, birth.year),
            "gender" to if (i % 2 == 0) "ذكر" else "أنثى", "nationalId" to nid,
            "classCode" to if (i < 150) listOf("G1-A", "G1-B", "G1-C", "G2-A", "G2-B", "G2-C")[i % 6] else null,
            "guardianName" to "ولي أمر ${i / 2}", "guardianPhone" to phone, "guardianRelation" to if (i % 3 == 0) "أم" else "أب",
        )
        when (i) {
            8 -> values["fullNameAr"] = null
            48 -> values["birthDate"] = "31/02/2015"
            98 -> values["gender"] = "X"
            148 -> values["guardianPhone"] = "12345"
            198 -> values["nationalId"] = "123"
            248 -> values["nationalId"] = "3" + "%02d%02d%02d".format(LocalDate.of(2012 + 247 % 8, 1 + 247 % 12, 1 + 247 % 28).let { it.year % 100 }, 1 + 247 % 12, 1 + 247 % 28) + "01" + "%04d".format(247) + "1"
            298 -> values["classCode"] = "G9-Z"
        }
        Row(values)
    }

    private fun xlsx(rows: List<Row>): ByteArray = XSSFWorkbook().use { wb ->
        val sheet = wb.createSheet("الطلاب")
        val dateStyle = wb.createCellStyle().apply { dataFormat = wb.creationHelper.createDataFormat().getFormat("yyyy-mm-dd") }
        // Arabic header labels, as a school would type them.
        val labels = mapOf(
            "fullNameAr" to "الاسم بالعربية", "fullNameEn" to "الاسم بالإنجليزية", "birthDate" to "تاريخ الميلاد", "gender" to "النوع",
            "nationalId" to "الرقم القومي", "classCode" to "رمز الفصل", "guardianName" to "اسم ولي الأمر", "guardianPhone" to "هاتف ولي الأمر",
            "guardianRelation" to "صلة القرابة",
        )
        sheet.createRow(0).also { r -> headers.forEachIndexed { c, h -> r.createCell(c).setCellValue(labels.getValue(h)) } }
        rows.forEachIndexed { i, row ->
            val r = sheet.createRow(i + 1)
            headers.forEachIndexed { c, h ->
                when (val v = row.values[h]) {
                    null -> Unit
                    is LocalDate -> r.createCell(c).apply { setCellValue(v); cellStyle = dateStyle }
                    else -> r.createCell(c).setCellValue(v.toString())
                }
            }
        }
        ByteArrayOutputStream().also { wb.write(it) }.toByteArray()
    }

    private fun countAll(path: String, token: String): Int {
        var cursor: String? = null
        var n = 0
        do {
            val sep = if (path.contains('?')) "&" else "?"
            val page = call("GET", "$path${sep}limit=200" + (cursor?.let { "&cursor=$it" } ?: ""), token = token).expect(200)
            n += page.get("items").size()
            cursor = page.get("nextCursor")?.takeIf { !it.isNull }?.asString()
        } while (cursor != null)
        return n
    }

    @Test
    fun `500 row arabic import - dry run reports the 7 invalid rows, commit imports 493`() {
        provision("import-alpha", "+201000003001")
        val (token, _) = loginOtp("import-alpha", "+201000003001")
        val s: School = setupSchool(token, gradeCodes = setOf("G1", "G2"), subjectCodes = setOf("MATH"))
        val data = rows()
        val fileId = upload(token, "طلاب.xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", xlsx(data))

        val dry = call("POST", "/api/v1/imports", mapOf("entity" to "STUDENTS", "fileId" to fileId, "dryRun" to true, "options" to mapOf("academicYearId" to s.yearId)), token).expect(202)
        assertThat(awaitJob(token, dry.get("id").asString()).get("status").asString()).isEqualTo("SUCCEEDED")
        val report = call("GET", "/api/v1/imports/${dry.get("id").asString()}/report", token = token).expect(200)
        assertThat(report.get("total").asInt()).isEqualTo(500)
        assertThat(report.get("invalid").asInt()).isEqualTo(7)
        assertThat(report.get("valid").asInt()).isEqualTo(493)
        val badRows = report.get("rows").values().filter { it.get("status").asString() == "INVALID" }
        assertThat(badRows.map { it.get("row").asInt() }).containsExactlyInAnyOrderElementsOf(invalid.keys.map { it + 2 })
        badRows.forEach { r ->
            val expectedColumn = invalid.getValue(r.get("row").asInt() - 2)
            assertThat(r.get("errors").values().map { it.get("column").asString() }).contains(expectedColumn)
        }
        // A dry run writes nothing.
        assertThat(countAll("/api/v1/students", token)).isZero()

        val started = System.nanoTime()
        val commit = call("POST", "/api/v1/imports/${dry.get("id").asString()}/commit", mapOf("skipInvalidRows" to true), token).expect(202)
        val job = awaitJob(token, commit.get("id").asString(), timeoutMs = 120_000)
        val seconds = (System.nanoTime() - started) / 1e9
        assertThat(job.get("status").asString()).isEqualTo("SUCCEEDED")
        assertThat(seconds).isLessThan(30.0)
        val result = call("GET", "/api/v1/imports/${commit.get("id").asString()}/report", token = token).expect(200)
        assertThat(result.get("committed").asInt()).isEqualTo(493)

        assertThat(countAll("/api/v1/students", token)).isEqualTo(493)
        // Guardians are de-duplicated by phone: siblings share one guardian record.
        val validPhones = data.filterIndexed { i, _ -> i !in invalid.keys }.map { it.values["guardianPhone"] }.toSet()
        assertThat(countAll("/api/v1/guardians", token)).isEqualTo(validPhones.size)
        val enrolled = call("GET", "/api/v1/classes?academicYearId=${s.yearId}", token = token).expect(200).values().sumOf { it.get("enrolledCount").asInt() }
        assertThat(enrolled).isEqualTo(150 - invalid.keys.count { it < 150 })

        // Siblings appear on each other's profile.
        val first = call("GET", "/api/v1/students?q=Student%201&limit=200", token = token).expect(200).get("items").values()
            .first { it.get("fullName").get("en").asString() == "Student 1" }.get("id").asString()
        val profile = call("GET", "/api/v1/students/$first", token = token).expect(200)
        assertThat(profile.get("siblings").values().map { it.get("fullName").get("en").asString() }).containsExactly("Student 2")
        assertThat(profile.get("nationalIdMasked").asString()).startsWith("**********")
    }

    @Test
    fun `templates are generated with labelled headers`() {
        provision("import-beta", "+201000003002")
        val (token, _) = loginOtp("import-beta", "+201000003002")
        val (status, bytes) = getBytes("/api/v1/imports/templates/STUDENTS?locale=ar", token)
        assertThat(status).isEqualTo(200)
        XSSFWorkbook(ByteArrayInputStream(bytes)).use { wb ->
            val header = wb.getSheetAt(0).getRow(0)
            val texts = (0 until header.lastCellNum).map { header.getCell(it).stringCellValue }
            assertThat(texts).contains("الاسم بالعربية (fullNameAr)", "هاتف ولي الأمر (guardianPhone)")
        }
        assertThat(call("GET", "/api/v1/imports/templates/OPENING_BALANCES", token = token).status).isEqualTo(422)
    }

    @Test
    fun `an upload that is not really a spreadsheet is rejected`() {
        provision("import-gamma", "+201000003003")
        val (token, _) = loginOtp("import-gamma", "+201000003003")
        val ticket = call("POST", "/api/v1/files", mapOf("fileName" to "x.xlsx", "mime" to "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "size" to 20, "purpose" to "IMPORT"), token).expect(201)
        val put = java.net.http.HttpRequest.newBuilder(java.net.URI.create(ticket.get("uploadUrl").asString()))
            .header("Authorization", "Bearer $token").header("Content-Type", "application/octet-stream")
            .PUT(java.net.http.HttpRequest.BodyPublishers.ofByteArray("MZ this is no zip!!".toByteArray())).build()
        val res = java.net.http.HttpClient.newHttpClient().send(put, java.net.http.HttpResponse.BodyHandlers.ofString())
        assertThat(res.statusCode()).isEqualTo(422)
        assertThat(res.body()).contains("file-rejected")
        val info = call("GET", "/api/v1/files/${ticket.get("fileId").asString()}", token = token).expect(200)
        assertThat(info.get("status").asString()).isEqualTo("REJECTED")
    }
}
