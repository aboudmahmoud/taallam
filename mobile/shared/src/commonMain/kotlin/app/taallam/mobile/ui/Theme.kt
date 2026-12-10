package app.taallam.mobile.ui

import androidx.compose.material3.ColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.luminance

/**
 * A branded build (Q10): the app opens on this institution's sign-in, without asking for a code. The platform's own app
 * has no brand. Values come from mobile/brands/<name>.properties.
 */
data class Brand(val tenantCode: String, val primaryColor: String? = null)

private val Default = Color(0xFF0F6E56)

/** "#RRGGBB" to a colour; anything else is ignored. */
internal fun parseColor(hex: String?): Color? =
    hex?.takeIf { Regex("^#[0-9a-fA-F]{6}$").matches(it) }?.let { Color(0xFF000000L or it.drop(1).toLong(16)) }

/** Text on the brand colour is whichever of white and near-black reads better (WCAG contrast). */
internal fun textOn(background: Color): Color {
    val dark = Color(0xFF1C2321)
    val l = background.luminance() + 0.05f
    return if (1.05f / l >= l / (dark.luminance() + 0.05f)) Color.White else dark
}

internal fun brandScheme(vararg candidates: String?): ColorScheme {
    val primary = candidates.firstNotNullOfOrNull(::parseColor) ?: Default
    return lightColorScheme(primary = primary, onPrimary = textOn(primary))
}
