package app.taallam.mobile.ui

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Card
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import app.taallam.mobile.feature.analytics.AnalyticsIntent
import app.taallam.mobile.feature.analytics.AnalyticsStore
import app.taallam.mobile.feature.analytics.RangeChoice
import app.taallam.mobile.feature.analytics.WidgetView
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.analytics_class_average
import app.taallam.mobile.resources.analytics_no_data
import app.taallam.mobile.resources.analytics_range_QUARTER
import app.taallam.mobile.resources.analytics_range_YEAR
import app.taallam.mobile.resources.analytics_title
import app.taallam.mobile.resources.loading
import org.jetbrains.compose.resources.stringResource
import kotlin.math.roundToInt

/** Categorical slots 1 (the child, the class) and 2 (its comparison), stepped for light and dark surfaces. */
@Composable
private fun seriesColor(): Color = if (isSystemInDarkTheme()) Color(0xFF338CED) else Color(0xFF257DE0)

private fun format(v: Double?, unit: String?): String = when {
    v == null -> "—"
    unit == "percent" -> "${(v * 10).roundToInt() / 10.0}%"
    unit?.startsWith("minor:") == true -> "${(v / 100).roundToInt()} ${unit.removePrefix("minor:")}"
    v == v.roundToInt().toDouble() -> v.roundToInt().toString()
    else -> ((v * 10).roundToInt() / 10.0).toString()
}

/** My dashboard (R30): levels against the class average, attendance and engagement; parents pick the child. */
@Composable
fun AnalyticsScreen(store: AnalyticsStore, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(AnalyticsIntent.Load) }
    val language = Locale.current.language
    ScreenColumn(stringResource(Res.string.analytics_title), onBack) {
        if (state.children.size > 1) {
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                state.children.forEach { c ->
                    FilterChip(selected = c.id == state.selected, onClick = { store.dispatch(AnalyticsIntent.SelectChild(c.id)) }, label = { Text(c.fullName.resolve(language)) })
                }
            }
        }
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            RangeChoice.entries.forEach { r ->
                FilterChip(
                    selected = r == state.range, onClick = { store.dispatch(AnalyticsIntent.SelectRange(r)) },
                    label = { Text(stringResource(if (r == RangeChoice.QUARTER) Res.string.analytics_range_QUARTER else Res.string.analytics_range_YEAR)) },
                )
            }
        }
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.loading) Text(stringResource(Res.string.loading))
        val kpis = state.widgets.filterIsInstance<WidgetView.Kpi>()
        if (kpis.isNotEmpty()) {
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                kpis.forEach { k ->
                    Card(Modifier.widthIn(min = 140.dp)) {
                        Column(Modifier.padding(12.dp)) {
                            Text(format(k.value, k.unit), style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Bold)
                            Text(k.title.resolve(language), style = MaterialTheme.typography.bodySmall)
                        }
                    }
                }
            }
        }
        state.widgets.forEach { w ->
            when (w) {
                is WidgetView.Bars -> BarsCard(w, language)
                is WidgetView.Line -> LineCard(w, language)
                is WidgetView.Items -> if (w.items.isNotEmpty()) Card(Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text(w.title.resolve(language), style = MaterialTheme.typography.titleSmall)
                        w.items.forEach { i -> Text("${i.title.resolve(language)} — ${i.detail.resolve(language)}") }
                    }
                }
                is WidgetView.Kpi -> Unit
            }
        }
    }
}

@Composable
private fun BarsCard(w: WidgetView.Bars, language: String) {
    val color = seriesColor()
    val ink = MaterialTheme.colorScheme.onSurface
    val track = MaterialTheme.colorScheme.surfaceVariant
    val top = if (w.unit == "percent") 100.0 else (w.bars.maxOfOrNull { maxOf(it.value ?: 0.0, it.compare ?: 0.0) } ?: 1.0).coerceAtLeast(1.0)
    val hasCompare = w.bars.any { it.compare != null }
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Text(w.title.resolve(language), style = MaterialTheme.typography.titleSmall)
            if (w.bars.isEmpty()) Text(stringResource(Res.string.analytics_no_data), style = MaterialTheme.typography.bodySmall)
            w.bars.forEach { b ->
                val label = b.label.resolve(language)
                val described = buildString {
                    append(label).append(": ").append(format(b.value, w.unit))
                    if (b.compare != null) append(" · ").append(format(b.compare, w.unit))
                }
                Column(Modifier.semantics { contentDescription = described }) {
                    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                        Text(label, style = MaterialTheme.typography.bodyMedium)
                        Text(format(b.value, w.unit), style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.Bold)
                    }
                    Box(Modifier.fillMaxWidth().height(12.dp).clip(RoundedCornerShape(4.dp)).background(track)) {
                        val fraction = ((b.value ?: 0.0) / top).coerceIn(0.0, 1.0).toFloat()
                        if (fraction > 0f) Box(Modifier.fillMaxWidth(fraction).fillMaxHeight().clip(RoundedCornerShape(4.dp)).background(color))
                        b.compare?.let { c ->
                            // A thin tick at the class average.
                            Box(Modifier.fillMaxWidth(((c / top).coerceIn(0.0, 1.0)).toFloat()).fillMaxHeight(), contentAlignment = Alignment.CenterEnd) {
                                Box(Modifier.width(3.dp).fillMaxHeight().background(ink))
                            }
                        }
                    }
                }
            }
            if (hasCompare) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    Box(Modifier.width(3.dp).height(12.dp).background(ink))
                    Text(stringResource(Res.string.analytics_class_average), style = MaterialTheme.typography.bodySmall)
                }
            }
        }
    }
}

@Composable
private fun LineCard(w: WidgetView.Line, language: String) {
    val color = seriesColor()
    val grid = MaterialTheme.colorScheme.outlineVariant
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    val values = w.points.mapNotNull { it.second }
    val top = if (w.unit == "percent") 100.0 else (values.maxOrNull() ?: 1.0).coerceAtLeast(1.0) * 1.1
    val last = w.points.lastOrNull { it.second != null }
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Text(w.title.resolve(language), style = MaterialTheme.typography.titleSmall)
            if (values.isEmpty()) {
                Text(stringResource(Res.string.analytics_no_data), style = MaterialTheme.typography.bodySmall)
                return@Column
            }
            val described = w.points.joinToString("، ") { "${it.first}: ${format(it.second, w.unit)}" }
            Canvas(Modifier.fillMaxWidth().height(140.dp).semantics { contentDescription = described }) {
                val n = w.points.size
                fun x(i: Int): Float {
                    val raw = if (n < 2) size.width / 2 else i * size.width / (n - 1)
                    return if (rtl) size.width - raw else raw
                }
                fun y(v: Double): Float = (size.height * (1 - v / top)).toFloat()
                listOf(0.0, 0.5, 1.0).forEach { f -> drawLine(grid, Offset(0f, y(top * f)), Offset(size.width, y(top * f)), strokeWidth = 1f) }
                val path = Path()
                var started = false
                w.points.forEachIndexed { i, (_, v) ->
                    if (v == null) return@forEachIndexed
                    if (!started) { path.moveTo(x(i), y(v)); started = true } else path.lineTo(x(i), y(v))
                }
                drawPath(path, color, style = Stroke(width = 2.dp.toPx(), cap = StrokeCap.Round, join = StrokeJoin.Round))
                w.points.forEachIndexed { i, (_, v) -> if (v != null) drawCircle(color, radius = 4.dp.toPx(), center = Offset(x(i), y(v))) }
            }
            last?.let { Text("${it.first}: ${format(it.second, w.unit)}", style = MaterialTheme.typography.bodySmall, modifier = Modifier.offset(0.dp, 0.dp)) }
        }
    }
}
