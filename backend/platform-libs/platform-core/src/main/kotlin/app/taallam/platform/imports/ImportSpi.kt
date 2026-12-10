package app.taallam.platform.imports

import app.taallam.kernel.LocalizedText
import java.util.UUID

/** One column of an import template. [key] is matched against the header row, as are the Arabic and English labels. */
data class ImportColumn(val key: String, val label: LocalizedText, val required: Boolean = false, val example: String = "")

/** One data row: values by column key (trimmed, blank → absent) and its 1-based spreadsheet row number. */
data class ImportRow(val number: Int, val values: Map<String, String>) {
    operator fun get(key: String): String? = values[key]
}

data class ImportError(val column: String, val code: String, val message: String)

enum class ImportRowOutcome { CREATED, UPDATED, SKIPPED }

data class ImportCommitted(val outcome: ImportRowOutcome, val id: UUID?)

/**
 * Handles one importable entity (ImportEntity in the contract). Modules contribute handlers as Spring beans; the
 * import engine (imports module) reads the file, calls [open] once per run, then validates and commits row by row.
 */
interface ImportHandler {
    val entity: String
    val columns: List<ImportColumn>

    /** Validates run options (e.g. academicYearId) and returns per-run state, so cross-row rules (duplicates) work. */
    fun open(options: Map<String, Any?>): ImportSession
}

interface ImportSession {
    /** Returns all problems of the row; an empty list means the row can be committed. Must not write. */
    fun validate(row: ImportRow): List<ImportError>

    /** Writes the row. Runs inside a transaction in the caller's tenant; throwing skips the row. */
    fun commit(row: ImportRow): ImportCommitted
}

/** Common field checks for handlers. */
object ImportChecks {
    private val phone = Regex("""^\+[1-9]\d{7,14}$""")

    fun required(row: ImportRow, keys: List<String>): List<ImportError> =
        keys.filter { row[it].isNullOrBlank() }.map { ImportError(it, "required", "Value is required") }

    /** Normalizes local Egyptian mobile formats (01xxxxxxxxx) and Arabic-Indic digits to E.164. */
    fun normalizePhone(raw: String?): String? {
        if (raw.isNullOrBlank()) return null
        val s = latinDigits(raw).filterNot { it.isWhitespace() || it == '-' }
        return when {
            phone.matches(s) -> s
            s.matches(Regex("""^00[1-9]\d{7,14}$""")) -> "+" + s.drop(2)
            s.matches(Regex("""^01[0125]\d{8}$""")) -> "+2$s"
            s.matches(Regex("""^1[0125]\d{8}$""")) -> "+20$s"
            else -> null
        }
    }

    /** ISO (2015-03-21), day-first (21/3/2015, 21-03-2015) or Excel date cells (already ISO); Arabic-Indic digits allowed. */
    fun parseDate(raw: String?): java.time.LocalDate? {
        if (raw.isNullOrBlank()) return null
        val s = latinDigits(raw).trim().substringBefore('T').substringBefore(' ')
        Regex("""^(\d{4})-(\d{1,2})-(\d{1,2})$""").matchEntire(s)?.let { m ->
            return runCatching { java.time.LocalDate.of(m.groupValues[1].toInt(), m.groupValues[2].toInt(), m.groupValues[3].toInt()) }.getOrNull()
        }
        Regex("""^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$""").matchEntire(s)?.let { m ->
            return runCatching { java.time.LocalDate.of(m.groupValues[3].toInt(), m.groupValues[2].toInt(), m.groupValues[1].toInt()) }.getOrNull()
        }
        return null
    }

    fun parseInt(raw: String?): Int? = raw?.let { latinDigits(it).trim().removeSuffix(".0").toIntOrNull() }

    fun latinDigits(s: String): String = buildString {
        for (c in s) append(
            when (c) {
                in '٠'..'٩' -> '0' + (c - '٠')
                in '۰'..'۹' -> '0' + (c - '۰')
                else -> c
            },
        )
    }
}
