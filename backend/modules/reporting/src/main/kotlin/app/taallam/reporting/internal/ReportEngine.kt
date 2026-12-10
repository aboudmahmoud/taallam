package app.taallam.reporting.internal

import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.reporting.Dataset
import app.taallam.platform.reporting.DatasetField
import app.taallam.platform.reporting.DatasetQuery
import app.taallam.platform.reporting.FieldType
import app.taallam.platform.search.SearchText
import app.taallam.platform.search.inLocale
import app.taallam.platform.security.Authz
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Component
import java.math.BigDecimal
import java.math.RoundingMode
import java.text.Collator
import java.time.Clock
import java.time.LocalDate
import java.time.ZoneId

enum class Aggregation { COUNT, SUM, AVG, MIN, MAX }
enum class FilterOp { EQ, NE, IN, GT, GTE, LT, LTE, BETWEEN, CONTAINS }
enum class SortDir { ASC, DESC }

data class ReportColumn(val field: String, val aggregation: Aggregation? = null)
data class ReportFilter(val field: String, val op: FilterOp = FilterOp.EQ, val value: Any? = null)
data class ReportSort(val field: String, val dir: SortDir = SortDir.ASC)

/** The column's key in the result: the field, or the field and its aggregation (`amount_sum`). */
internal fun ReportColumn.key(): String = aggregation?.let { "${field}_${it.name.lowercase()}" } ?: field

/** What to read and how to lay it out: the part of contract schema ReportDefinition the engine needs. */
data class ReportSpec(
    val source: String,
    val columns: List<ReportColumn>,
    val filters: List<ReportFilter> = emptyList(),
    val groupBy: List<String> = emptyList(),
    val sort: List<ReportSort> = emptyList(),
)

/** Contract schema ReportSource. */
data class ReportSourceDto(val key: String, val label: LocalizedText, val dateField: String?, val defaultDays: Long?, val fields: List<ReportFieldDto>)

data class ReportFieldDto(
    val key: String,
    val label: LocalizedText,
    val type: String,
    val filterable: Boolean,
    val groupable: Boolean,
    val aggregations: List<Aggregation>,
    val options: List<OptionDto>?,
)

data class OptionDto(val value: String, val label: LocalizedText)

data class TableColumn(val key: String, val label: LocalizedText, val type: String)

/** Contract schema TabularReport: text is in the caller's language, MONEY is minor units, dates are ISO. */
data class TableReport(
    val columns: List<TableColumn>,
    val rows: List<Map<String, Any?>>,
    val totals: Map<String, Any?>,
    val currency: String,
    val totalRows: Int = rows.size,
    val truncated: Boolean = false,
    val from: LocalDate? = null,
    val to: LocalDate? = null,
)

/**
 * Runs a report over a module's [Dataset]. The module returns rows in the caller's scope only; this class never builds
 * SQL, so a definition can name nothing but the dataset's own fields. Every DATE field also gets a `.month` field
 * (`2026-12`) for grouping.
 */
@Component
class ReportEngine(datasets: List<Dataset>, private val tenancy: TenancyApi, private val clock: Clock) {
    private val datasets = datasets.sortedBy { d -> ORDER.indexOf(d.key).let { if (it < 0) ORDER.size else it } }.associateBy { it.key }

    init {
        require(this.datasets.size == datasets.size) { "Two datasets share a key" }
    }

    fun sources(): List<ReportSourceDto> = datasets.values.filter { Authz.has(it.permission) }.map { d ->
        ReportSourceDto(
            d.key, d.label, d.dateField, d.dateField?.let { d.defaultDays },
            fieldsOf(d).values.map { f ->
                ReportFieldDto(f.key, f.label, f.type.name, true, f.type !in MEASURES, aggregationsOf(f.type), f.options.map { OptionDto(it.key, it.value) }.ifEmpty { null })
            },
        )
    }

    fun canRead(source: String): Boolean = datasets[source]?.let { Authz.has(it.permission) } == true

    /** Checks a definition against the fields the caller may use. */
    fun validate(spec: ReportSpec) {
        val fields = fieldsOf(dataset(spec.source))
        if (spec.columns.isEmpty() || spec.columns.size > 40) bad("columns", "Choose 1 to 40 columns")
        if (spec.filters.size > 20) bad("filters", "At most 20 filters")
        if (spec.groupBy.size > 5 || spec.sort.size > 5) bad("groupBy", "At most 5 groups and 5 sort keys")
        val grouped = grouped(spec)
        spec.columns.forEach { c ->
            val f = fields[c.field] ?: bad("columns", "Unknown column ${c.field}")
            if (c.aggregation != null && c.aggregation !in aggregationsOf(f.type)) bad("columns", "${c.aggregation} is not available for ${c.field}")
            if (grouped && c.aggregation == null && c.field !in spec.groupBy) bad("columns", "${c.field} needs an aggregation, or group by it")
        }
        val keys = spec.columns.map { it.key() }
        if (keys.size != keys.toSet().size) bad("columns", "A column is listed twice")
        spec.groupBy.forEach { g -> if ((fields[g] ?: bad("groupBy", "Unknown field $g")).type in MEASURES) bad("groupBy", "$g cannot be grouped") }
        spec.sort.forEach { s -> if (s.field !in keys && (grouped || s.field !in fields)) bad("sort", "Sort by a column of the report, not ${s.field}") }
        spec.filters.forEach { matcher(it, fields[it.field] ?: bad("filters", "Unknown field ${it.field}")) }
    }

    fun run(spec: ReportSpec): TableReport {
        validate(spec)
        val d = dataset(spec.source)
        val fields = fieldsOf(d)
        val ctx = TaallamContext.require()
        val settings = tenancy.tenantInfo(ctx.requireTenant())?.settings
        val range = d.dateField?.let { f -> dateRange(spec.filters.filter { it.field == f }, d.defaultDays, settings?.timeZone) }
        val raw = d.rows(DatasetQuery(range?.first ?: LocalDate.EPOCH, range?.second ?: LocalDate.EPOCH, MAX_ROWS))
        if (raw.size > MAX_ROWS) throw DomainException("report-too-large", "More than $MAX_ROWS records match; narrow the dates", mapOf("maxRows" to MAX_ROWS))

        val used = (spec.columns.map { it.field } + spec.groupBy + spec.sort.map { it.field }.filter { it in fields } + spec.filters.map { it.field }).toSet()
        val tests = spec.filters.map { it.field to matcher(it, fields.getValue(it.field)) }
        val kept = raw.map { r -> used.associateWith { k -> value(r, k, ctx.locale) } }.filter { r -> tests.all { (k, test) -> test(r[k]) } }

        // Each line keeps the record it came from, so a list can be sorted by a field it does not show.
        val lines: List<Pair<Map<String, Any?>, Map<String, Any?>>> = if (!grouped(spec)) {
            kept.map { r -> spec.columns.associate { it.key() to r[it.field] } to r }
        } else {
            val groups = if (spec.groupBy.isEmpty()) listOf(kept) else kept.groupBy { r -> spec.groupBy.map { r[it] } }.values.toList()
            groups.map { group ->
                spec.columns.associate { c -> c.key() to if (c.aggregation == null) group.first()[c.field] else aggregate(c.aggregation, group.map { it[c.field] }, fields.getValue(c.field).type) } to emptyMap()
            }
        }
        val keys = spec.columns.map { it.key() }
        val order = spec.sort.ifEmpty { spec.groupBy.filter { it in keys }.map { ReportSort(it) } }
        val collator = Collator.getInstance(ctx.locale)
        val sorted = if (order.isEmpty()) lines else lines.sortedWith { a, b ->
            order.firstNotNullOfOrNull { s ->
                fun of(x: Pair<Map<String, Any?>, Map<String, Any?>>) = if (s.field in x.first) x.first[s.field] else x.second[s.field]
                compare(of(a), of(b), s.dir, collator).takeIf { it != 0 }
            } ?: 0
        }

        val columns = spec.columns.map { c ->
            val f = fields.getValue(c.field)
            val type = when {
                c.aggregation == Aggregation.COUNT -> FieldType.NUMBER
                f.type == FieldType.ENUM -> FieldType.STRING
                else -> f.type
            }
            TableColumn(c.key(), c.aggregation?.let { label(it, f.label) } ?: f.label, type.name)
        }
        val codes = spec.columns.filter { it.aggregation == null }.associate { it.key() to fields.getValue(it.field).options }
        val rows = sorted.map { (r, _) -> r.mapValues { (k, v) -> codes[k]?.get(v)?.inLocale(ctx.locale) ?: if (v is LocalDate) v.toString() else v } }
        val totals = spec.columns.filter { c ->
            c.aggregation == Aggregation.SUM || c.aggregation == Aggregation.COUNT || (c.aggregation == null && fields.getValue(c.field).type == FieldType.MONEY)
        }.associate { c -> c.key() to total(rows.map { it[c.key()] }, whole = c.aggregation == Aggregation.COUNT || fields.getValue(c.field).type == FieldType.MONEY) }
        return TableReport(columns, rows, totals, settings?.currency ?: "EGP", from = range?.first, to = range?.second)
    }

    private fun value(r: Map<String, Any?>, key: String, locale: java.util.Locale): Any? {
        val v = if (key.endsWith(MONTH)) (r[key.removeSuffix(MONTH)] as LocalDate?)?.toString()?.take(7) else r[key]
        return if (v is LocalizedText) v.inLocale(locale) else v
    }

    private fun dataset(key: String): Dataset = datasets[key]?.takeIf { Authz.has(it.permission) }
        ?: throw DomainException("unknown-source", "There is no such data source, or you may not read it", mapOf("field" to "source"))

    private fun fieldsOf(d: Dataset): Map<String, DatasetField> = d.fields.filter { f -> f.permission?.let(Authz::has) ?: true }.flatMap { f ->
        if (f.type != FieldType.DATE) listOf(f) else listOf(f, DatasetField(f.key + MONTH, LocalizedText("شهر: ${f.label.ar}", f.label.en?.let { "Month: $it" })))
    }.associateBy { it.key }

    /** The days to read: what the filters say; an open start goes back [defaultDays], an open end takes everything later. */
    private fun dateRange(filters: List<ReportFilter>, defaultDays: Long, zone: String?): Pair<LocalDate, LocalDate> {
        val starts = ArrayList<LocalDate>()
        val ends = ArrayList<LocalDate>()
        filters.forEach { f ->
            when (f.op) {
                FilterOp.EQ -> date(f.value).let { starts += it; ends += it }
                FilterOp.GT, FilterOp.GTE -> starts += date(f.value)
                FilterOp.LT, FilterOp.LTE -> ends += date(f.value)
                FilterOp.BETWEEN -> pair(f).let { (a, b) -> starts += date(a); ends += date(b) }
                FilterOp.IN -> list(f).map(::date).let { starts += it.min(); ends += it.max() }
                FilterOp.NE, FilterOp.CONTAINS -> Unit
            }
        }
        val today = LocalDate.now(clock.withZone(runCatching { ZoneId.of(zone) }.getOrDefault(ZoneId.of("Africa/Cairo"))))
        val to = ends.minOrNull()
        return (starts.maxOrNull() ?: minOf(to ?: today, today).minusDays(defaultDays)) to (to ?: today.plusYears(1))
    }

    private fun matcher(f: ReportFilter, field: DatasetField): (Any?) -> Boolean {
        if (f.value == null) bad("filters", "${f.field}: a value is needed")
        fun typed(v: Any?): Any = when (field.type) {
            FieldType.STRING -> SearchText.normalize(v?.toString() ?: "")
            FieldType.ENUM -> v.toString().uppercase().also { if (it !in field.options) bad("filters", "${f.field}: unknown value $v") }
            FieldType.DATE -> date(v)
            FieldType.NUMBER, FieldType.MONEY, FieldType.PERCENT -> v?.toString()?.trim()?.toBigDecimalOrNull() ?: bad("filters", "${f.field}: $v is not a number")
        }
        fun stored(v: Any?): Any? = when (field.type) {
            FieldType.STRING -> v?.let { SearchText.normalize(it.toString()) }
            FieldType.ENUM, FieldType.DATE -> v
            else -> v?.let { BigDecimal(it.toString()) }
        }

        // Null when the record has no value: it then matches nothing but NE.
        @Suppress("UNCHECKED_CAST")
        fun cmp(v: Any?, x: Any): Int? = stored(v)?.let { (it as Comparable<Any>).compareTo(x) }
        fun test(x: Any, ok: (Int) -> Boolean): (Any?) -> Boolean = { v -> cmp(v, x)?.let(ok) == true }
        return when (f.op) {
            FilterOp.EQ -> test(typed(f.value)) { it == 0 }
            FilterOp.NE -> typed(f.value).let { x -> { v -> cmp(v, x) != 0 } }
            FilterOp.GT -> test(typed(f.value)) { it > 0 }
            FilterOp.GTE -> test(typed(f.value)) { it >= 0 }
            FilterOp.LT -> test(typed(f.value)) { it < 0 }
            FilterOp.LTE -> test(typed(f.value)) { it <= 0 }
            FilterOp.IN -> list(f).map(::typed).let { xs -> { v -> xs.any { cmp(v, it) == 0 } } }
            FilterOp.BETWEEN -> {
                val (a, b) = pair(f)
                val low = test(typed(a)) { it >= 0 }
                val high = test(typed(b)) { it <= 0 };
                { v -> low(v) && high(v) }
            }
            FilterOp.CONTAINS -> {
                if (field.type != FieldType.STRING) bad("filters", "${f.field}: contains works on text only")
                val x = typed(f.value) as String;
                { v -> (stored(v) as String?)?.contains(x) == true }
            }
        }
    }

    private fun date(v: Any?): LocalDate = runCatching { LocalDate.parse(v.toString()) }.getOrElse { bad("filters", "$v is not a date (YYYY-MM-DD)") }

    private fun list(f: ReportFilter): List<Any?> = (f.value as? List<*>)?.takeIf { it.isNotEmpty() && it.size <= 200 } ?: bad("filters", "${f.field}: give a list of 1 to 200 values")

    private fun pair(f: ReportFilter): Pair<Any?, Any?> = (f.value as? List<*>)?.takeIf { it.size == 2 }?.let { it[0] to it[1] } ?: bad("filters", "${f.field}: give two values")

    private fun aggregate(a: Aggregation, values: List<Any?>, type: FieldType): Any? {
        val present = values.filterNotNull()
        if (a == Aggregation.COUNT) return present.size
        if (present.isEmpty()) return null
        if (type == FieldType.DATE) return present.map { it as LocalDate }.let { if (a == Aggregation.MIN) it.min() else it.max() }
        val numbers = present.map { BigDecimal(it.toString()) }
        val r = when (a) {
            Aggregation.SUM -> numbers.reduce(BigDecimal::add)
            Aggregation.AVG -> numbers.reduce(BigDecimal::add).divide(BigDecimal(numbers.size), 2, RoundingMode.HALF_UP)
            Aggregation.MIN -> numbers.min()
            else -> numbers.max()
        }
        return if (type == FieldType.MONEY) r.setScale(0, RoundingMode.HALF_UP).toLong() else r
    }

    private fun total(values: List<Any?>, whole: Boolean): Any = values.filterNotNull().fold(BigDecimal.ZERO) { acc, v -> acc + BigDecimal(v.toString()) }.let { if (whole) it.toLong() else it }

    /** Blanks come last in both directions. */
    private fun compare(a: Any?, b: Any?, dir: SortDir, collator: Collator): Int {
        if (a == null || b == null) return (if (a == null) 1 else 0) - (if (b == null) 1 else 0)
        val c = when {
            a is Number && b is Number -> BigDecimal(a.toString()).compareTo(BigDecimal(b.toString()))
            a is LocalDate && b is LocalDate -> a.compareTo(b)
            else -> collator.compare(a.toString(), b.toString())
        }
        return if (dir == SortDir.DESC) -c else c
    }

    private fun label(a: Aggregation, l: LocalizedText): LocalizedText {
        val (ar, en) = when (a) {
            Aggregation.COUNT -> "عدد" to "Count"
            Aggregation.SUM -> "مجموع" to "Total"
            Aggregation.AVG -> "متوسط" to "Average"
            Aggregation.MIN -> "أقل" to "Lowest"
            Aggregation.MAX -> "أعلى" to "Highest"
        }
        return LocalizedText("$ar: ${l.ar}", l.en?.let { "$en: $it" })
    }

    private fun aggregationsOf(t: FieldType): List<Aggregation> = when (t) {
        FieldType.NUMBER, FieldType.MONEY -> Aggregation.entries
        FieldType.PERCENT -> listOf(Aggregation.AVG, Aggregation.MIN, Aggregation.MAX, Aggregation.COUNT)
        FieldType.DATE -> listOf(Aggregation.MIN, Aggregation.MAX, Aggregation.COUNT)
        FieldType.STRING, FieldType.ENUM -> listOf(Aggregation.COUNT)
    }

    private fun grouped(s: ReportSpec) = s.groupBy.isNotEmpty() || s.columns.any { it.aggregation != null }

    private fun bad(field: String, message: String): Nothing = throw DomainException("invalid-report", message, mapOf("field" to field))

    companion object {
        const val MAX_ROWS = 50_000
        const val MONTH = ".month"
        private val MEASURES = setOf(FieldType.NUMBER, FieldType.MONEY, FieldType.PERCENT)
        private val ORDER = listOf("students", "staff", "classes", "attendance", "results", "homework", "invoices", "payments", "tickets")
    }
}
