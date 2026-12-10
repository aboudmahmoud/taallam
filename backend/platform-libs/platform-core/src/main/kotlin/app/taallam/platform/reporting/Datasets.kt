package app.taallam.platform.reporting

import app.taallam.kernel.LocalizedText
import java.time.LocalDate

/** MONEY values are minor units ([Long]); PERCENT is 0–100; DATE is a [LocalDate]; ENUM values are codes with [DatasetField.options]. */
enum class FieldType { STRING, NUMBER, MONEY, DATE, PERCENT, ENUM }

/**
 * A column a report or an export can show. With [permission], callers without it neither see the field in the list of
 * sources nor may use it (a guardian's phone, for example).
 */
data class DatasetField(
    val key: String,
    val label: LocalizedText,
    val type: FieldType = FieldType.STRING,
    val options: Map<String, LocalizedText> = emptyMap(),
    val permission: String? = null,
) {
    companion object {
        /** Codes of an ENUM field with their Arabic and English names. */
        fun codes(vararg items: Triple<String, String, String>): Map<String, LocalizedText> = items.associate { it.first to LocalizedText(it.second, it.third) }
    }
}

/** Short form for field lists. */
fun field(key: String, ar: String, en: String, type: FieldType = FieldType.STRING, options: Map<String, LocalizedText> = emptyMap(), permission: String? = null) =
    DatasetField(key, LocalizedText(ar, en), type, options, permission)

/**
 * A list of records the report builder and the general export read (M35). The module that owns the records provides it
 * and applies the caller's data scope in [rows], exactly as its own screens do; the reporting module then filters,
 * groups and sorts what it received, so a wrong filter can never widen access.
 */
interface Dataset {
    val key: String
    val label: LocalizedText

    /** The permission the module's own list requires. */
    val permission: String
    val fields: List<DatasetField>

    /** The date field that limits how much is read; without a filter on it the last [defaultDays] days are read. */
    val dateField: String? get() = null
    val defaultDays: Long get() = 365

    /** Rows in the caller's scope, with field keys; text may be [LocalizedText]. Stops at [DatasetQuery.maxRows] + 1 rows. */
    fun rows(query: DatasetQuery): List<Map<String, Any?>>
}

/** The date range asked for (only for datasets with a [Dataset.dateField]) and the most rows the caller can use. */
data class DatasetQuery(val from: LocalDate, val to: LocalDate, val maxRows: Int)
