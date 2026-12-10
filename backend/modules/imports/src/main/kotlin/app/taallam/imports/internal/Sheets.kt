package app.taallam.imports.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.imports.ImportColumn
import app.taallam.platform.imports.ImportRow
import org.apache.poi.ss.usermodel.CellType
import org.apache.poi.ss.usermodel.DataFormatter
import org.apache.poi.ss.usermodel.DateUtil
import org.apache.poi.ss.usermodel.FillPatternType
import org.apache.poi.ss.usermodel.IndexedColors
import org.apache.poi.xssf.usermodel.XSSFWorkbook
import java.io.ByteArrayOutputStream
import java.io.InputStream
import java.math.BigDecimal

/** Reads the first sheet of an xlsx file or a UTF-8 CSV into rows keyed by column key. */
object SheetReader {
    const val MAX_ROWS = 20_000

    fun read(input: InputStream, mime: String, columns: List<ImportColumn>): List<ImportRow> {
        val raw = if (mime == "text/csv") readCsv(input) else readXlsx(input)
        if (raw.isEmpty()) throw DomainException("empty-file", "The file has no header row")
        val header = raw.first().map { it.trim() }
        val keys = header.map { h -> resolve(h, columns) }
        val missing = columns.filter { it.required }.map { it.key } - keys.filterNotNull().toSet()
        if (missing.isNotEmpty()) throw DomainException("missing-columns", "Required columns are missing: ${missing.joinToString()}")
        val rows = raw.drop(1).mapIndexedNotNull { i, cells ->
            val values = buildMap {
                keys.forEachIndexed { c, key -> if (key != null) cells.getOrNull(c)?.trim()?.takeIf { it.isNotEmpty() }?.let { put(key, it) } }
            }
            if (values.isEmpty()) null else ImportRow(i + 2, values)
        }
        if (rows.size > MAX_ROWS) throw DomainException("too-many-rows", "At most $MAX_ROWS rows per file")
        return rows
    }

    /** A header matches a column by key, Arabic or English label, or "label (key)" as written by the template. */
    private fun resolve(header: String, columns: List<ImportColumn>): String? {
        val inParens = Regex("""\(([A-Za-z0-9_]+)\)\s*$""").find(header)?.groupValues?.get(1)
        val h = header.lowercase()
        return columns.firstOrNull { c ->
            c.key.equals(inParens, true) || c.key.lowercase() == h || c.label.ar.trim() == header || c.label.en?.lowercase()?.trim() == h
        }?.key
    }

    private fun readXlsx(input: InputStream): List<List<String>> {
        val formatter = DataFormatter()
        XSSFWorkbook(input).use { wb ->
            val sheet = wb.getSheetAt(0)
            val out = ArrayList<List<String>>()
            for (r in sheet.firstRowNum..sheet.lastRowNum) {
                val row = sheet.getRow(r)
                if (row == null) { out.add(emptyList()); continue }
                val last = row.lastCellNum.toInt().coerceAtLeast(0)
                out.add((0 until last).map { c ->
                    val cell = row.getCell(c) ?: return@map ""
                    val type = if (cell.cellType == CellType.FORMULA) cell.cachedFormulaResultType else cell.cellType
                    when {
                        type == CellType.NUMERIC && DateUtil.isCellDateFormatted(cell) -> cell.localDateTimeCellValue.toLocalDate().toString()
                        // Long numbers (phones, national IDs) must not come back in scientific notation.
                        type == CellType.NUMERIC -> BigDecimal.valueOf(cell.numericCellValue).stripTrailingZeros().toPlainString()
                        else -> formatter.formatCellValue(cell)
                    }
                })
                if (out.size > SheetReader.MAX_ROWS + 1) break
            }
            return out
        }
    }

    /** RFC 4180 CSV (quoted fields, doubled quotes, CRLF), comma or semicolon separated, optional UTF-8 BOM. */
    fun readCsv(input: InputStream): List<List<String>> {
        val text = input.readBytes().toString(Charsets.UTF_8).removePrefix("﻿")
        val firstLine = text.substringBefore('\n')
        val sep = if (firstLine.count { it == ';' } > firstLine.count { it == ',' }) ';' else ','
        val rows = ArrayList<List<String>>()
        var row = ArrayList<String>()
        val field = StringBuilder()
        var quoted = false
        var i = 0
        while (i < text.length) {
            val c = text[i]
            if (quoted) {
                if (c == '"') {
                    if (i + 1 < text.length && text[i + 1] == '"') { field.append('"'); i++ } else quoted = false
                } else field.append(c)
            } else when (c) {
                '"' -> quoted = true
                sep -> { row += field.toString(); field.clear() }
                '\r' -> Unit
                '\n' -> { row += field.toString(); field.clear(); rows += row; row = ArrayList() }
                else -> field.append(c)
            }
            i++
        }
        if (field.isNotEmpty() || row.isNotEmpty()) { row += field.toString(); rows += row }
        return rows
    }
}

/** Generates the xlsx template of an entity: a data sheet with headers, and an instructions sheet. */
object TemplateWriter {
    fun write(columns: List<ImportColumn>, locale: String): ByteArray {
        val en = locale.startsWith("en")
        XSSFWorkbook().use { wb ->
            val bold = wb.createFont().apply { this.bold = true }
            val required = wb.createCellStyle().apply {
                setFont(bold); fillForegroundColor = IndexedColors.LIGHT_YELLOW.index; fillPattern = FillPatternType.SOLID_FOREGROUND
            }
            val optional = wb.createCellStyle().apply { setFont(bold) }
            val data = wb.createSheet(if (en) "Data" else "البيانات")
            if (!en) data.isRightToLeft = true
            val header = data.createRow(0)
            columns.forEachIndexed { i, c ->
                header.createCell(i).apply { setCellValue("${c.label.resolve(locale)} (${c.key})"); cellStyle = if (c.required) required else optional }
                data.setColumnWidth(i, 22 * 256)
            }
            val help = wb.createSheet(if (en) "Instructions" else "تعليمات")
            if (!en) help.isRightToLeft = true
            val titles = if (en) listOf("Column", "Required", "Example") else listOf("العمود", "إلزامي", "مثال")
            help.createRow(0).also { r -> titles.forEachIndexed { i, t -> r.createCell(i).apply { setCellValue(t); cellStyle = optional } } }
            columns.forEachIndexed { i, c ->
                help.createRow(i + 1).also { r ->
                    r.createCell(0).setCellValue("${c.label.resolve(locale)} (${c.key})")
                    r.createCell(1).setCellValue(if (c.required) (if (en) "Yes" else "نعم") else (if (en) "No" else "لا"))
                    r.createCell(2).setCellValue(c.example)
                }
            }
            (0..2).forEach { help.setColumnWidth(it, 30 * 256) }
            return ByteArrayOutputStream().also { wb.write(it) }.toByteArray()
        }
    }
}
