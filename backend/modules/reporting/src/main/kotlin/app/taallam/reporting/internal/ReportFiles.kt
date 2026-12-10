package app.taallam.reporting.internal

import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.documents.RendererUnavailableException
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.DomainException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import org.apache.poi.ss.usermodel.HorizontalAlignment
import org.apache.poi.xssf.streaming.SXSSFWorkbook
import org.springframework.stereotype.Component
import java.io.ByteArrayOutputStream
import java.math.BigDecimal
import java.time.Clock
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter

enum class FileFormat(val extension: String, val mime: String) {
    XLSX("xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"),
    CSV("csv", "text/csv"),
    PDF("pdf", "application/pdf");

    companion object {
        fun of(s: String?): FileFormat = entries.firstOrNull { it.name == s?.uppercase() } ?: throw DomainException("unsupported-format", "Format is XLSX, CSV or PDF")
    }
}

/** Writes a table as a spreadsheet, CSV or PDF page. */
object TableWriter {
    private fun TableColumn.title(english: Boolean) = if (english) label.en ?: label.ar else label.ar

    fun csv(t: TableReport, english: Boolean): ByteArray {
        val sb = StringBuilder("﻿") // so that Excel reads Arabic as UTF-8
        fun line(cells: List<String>) = cells.joinTo(sb, ",", postfix = "\r\n") { c -> if (c.any { it in ",\"\r\n" }) "\"${c.replace("\"", "\"\"")}\"" else c }
        line(t.columns.map { safe(it.title(english)) })
        t.rows.forEach { r -> line(t.columns.map { c -> r[c.key].let { v -> if (v is String) safe(v) else plain(v, c.type) } }) }
        return sb.toString().toByteArray(Charsets.UTF_8)
    }

    /** A spreadsheet runs a cell that starts like a formula, so such text gets a leading apostrophe. Phone numbers (+20…) stay as they are. */
    private fun safe(s: String): String = if (s.isNotEmpty() && s[0] in "=+-@\t\r" && !NUMBER_LIKE.matches(s)) "'$s" else s

    fun xlsx(title: String, t: TableReport, english: Boolean): ByteArray = SXSSFWorkbook(200).use { wb ->
        val sheet = wb.createSheet(title.replace(Regex("[\\\\/?*\\[\\]:]"), " ").take(31).ifBlank { "Report" })
        sheet.isRightToLeft = !english
        val bold = wb.createFont().apply { this.bold = true }
        val head = wb.createCellStyle().apply { setFont(bold); alignment = HorizontalAlignment.CENTER }
        val money = wb.createCellStyle().apply { dataFormat = wb.createDataFormat().getFormat("#,##0.00") }
        val boldMoney = wb.createCellStyle().apply { setFont(bold); dataFormat = money.dataFormat }
        sheet.createFreezePane(0, 1)
        sheet.createRow(0).let { row -> t.columns.forEachIndexed { i, c -> row.createCell(i).apply { setCellValue(c.title(english)); cellStyle = head } } }
        fun write(n: Int, data: Map<String, Any?>, total: Boolean) {
            val row = sheet.createRow(n)
            t.columns.forEachIndexed { i, c ->
                val v = data[c.key] ?: return@forEachIndexed
                val cell = row.createCell(i)
                when {
                    c.type == "MONEY" && v is Number -> { cell.setCellValue(v.toLong() / 100.0); cell.cellStyle = if (total) boldMoney else money }
                    v is Number -> { cell.setCellValue(v.toDouble()); if (total) cell.cellStyle = head }
                    else -> cell.setCellValue(v.toString())
                }
            }
        }
        t.rows.forEachIndexed { n, r -> write(n + 1, r, false) }
        if (showTotals(t)) write(t.rows.size + 1, t.totals, true)
        t.columns.indices.forEach { sheet.setColumnWidth(it, 22 * 256) }
        ByteArrayOutputStream().also { wb.write(it) }.toByteArray()
    }

    fun html(title: String, t: TableReport, english: Boolean): String {
        val sb = StringBuilder("<h1>").append(Html.esc(title)).append("</h1>")
        if (t.from != null) sb.append("<p class=\"range\"><span dir=\"ltr\">").append(t.from).append(" – ").append(t.to).append("</span></p>")
        sb.append("<table><thead><tr>")
        t.columns.forEach { sb.append("<th>").append(Html.esc(it.title(english))).append("</th>") }
        sb.append("</tr></thead><tbody>")
        fun row(r: Map<String, Any?>, css: String) {
            sb.append("<tr class=\"").append(css).append("\">")
            t.columns.forEach { c -> sb.append("<td><bdi>").append(Html.esc(plain(r[c.key], c.type))).append("</bdi></td>") }
            sb.append("</tr>")
        }
        t.rows.forEach { row(it, "") }
        if (showTotals(t)) row(t.totals, "total")
        return sb.append("</tbody></table>").toString()
    }

    const val CSS = "h1{font-size:15pt;margin:0 0 2mm}.range{color:#555;margin:0 0 4mm}table{width:100%;border-collapse:collapse;font-size:9.5pt}" +
        "th,td{border:1px solid #999;padding:3px 5px;text-align:start}th{background:#eee}tr{break-inside:avoid}thead{display:table-header-group}.total td{font-weight:700;background:#f6f6f6}"

    private val NUMBER_LIKE = Regex("[+-]?[0-9. ]+")

    private fun showTotals(t: TableReport) = t.totals.isNotEmpty() && t.rows.size > 1

    private fun plain(v: Any?, type: String): String = when {
        v == null -> ""
        type == "MONEY" && v is Number -> BigDecimal.valueOf(v.toLong(), 2).toPlainString()
        v is BigDecimal -> v.stripTrailingZeros().toPlainString()
        else -> v.toString()
    }
}

/** Builds report files in the background, in the caller's own scope, and keeps a record of who took what out. */
@Component
class ReportFiles(
    private val engine: ReportEngine,
    private val documents: DocumentsApi,
    private val files: FilesApi,
    private val jobs: JobService,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
    private val clock: Clock,
) {
    fun start(jobKind: String, title: String, spec: ReportSpec, format: FileFormat): JobView {
        engine.validate(spec)
        if (format == FileFormat.PDF && !documents.available) throw RendererUnavailableException()
        return jobs.start(jobKind) { progress ->
            val english = TaallamContext.require().locale.language == "en"
            val table = tx.newTransaction { engine.run(spec) }
            progress.update(50)
            val bytes = when (format) {
                FileFormat.CSV -> TableWriter.csv(table, english)
                FileFormat.XLSX -> TableWriter.xlsx(title, table, english)
                FileFormat.PDF -> pdf(title, table, english)
            }
            progress.update(90)
            val name = "${spec.source}-${STAMP.format(clock.instant())}.${format.extension}"
            val file = tx.newTransaction {
                files.store(name, format.mime, FilePurpose.GENERATED, bytes).also { f ->
                    audit.record(
                        "common.export", "File", f.id,
                        after = mapOf(
                            "source" to spec.source, "format" to format.name, "rows" to table.rows.size, "columns" to spec.columns.map { it.key() },
                            "filters" to spec.filters.map { "${it.field} ${it.op}" },
                        ),
                    )
                }
            }
            JobOutcome(file.id, mapOf("rows" to table.rows.size, "fileName" to file.fileName))
        }
    }

    private fun pdf(title: String, table: TableReport, english: Boolean): ByteArray {
        if (table.rows.size > PDF_ROWS) throw DomainException("report-too-large", "A PDF holds at most $PDF_ROWS rows; use Excel or narrow the filters", mapOf("maxRows" to PDF_ROWS))
        return documents.renderPdf(documents.page(title, if (english) "en" else "ar", TableWriter.html(title, table, english), TableWriter.CSS, landscape = table.columns.size > 5))
    }

    companion object {
        const val PDF_ROWS = 5_000
        private val STAMP = DateTimeFormatter.ofPattern("yyyyMMdd-HHmmss").withZone(ZoneOffset.UTC)
    }
}
