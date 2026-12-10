package app.taallam.mobile.ui

import androidx.compose.material3.ColorScheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.lerp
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

/** The institution's colour on calm surfaces, light or dark. In the dark the colour is lightened, so it still reads as text and icons. */
internal fun brandScheme(dark: Boolean, vararg candidates: String?): ColorScheme {
    val brand = candidates.firstNotNullOfOrNull(::parseColor) ?: Default
    if (dark) {
        val primary = lerp(brand, Color.White, 0.5f)
        val ground = Color(0xFF101514)
        val card = Color(0xFF1B2321)
        val container = lerp(brand, Color.Black, 0.45f)
        val onContainer = lerp(brand, Color.White, 0.85f)
        return darkColorScheme(
            primary = primary, onPrimary = textOn(primary), primaryContainer = container, onPrimaryContainer = onContainer,
            secondaryContainer = container, onSecondaryContainer = onContainer, tertiary = Color(0xFFE8C27A),
            background = ground, surface = ground, surfaceContainerLowest = ground, surfaceContainerLow = card, surfaceContainer = card,
            surfaceContainerHigh = card, surfaceContainerHighest = card, onSurfaceVariant = Color(0xFFB4C0BC), outline = Color(0xFF7F8C88), outlineVariant = Color(0xFF36413E),
        )
    }
    val container = lerp(brand, Color.White, 0.88f)
    val onContainer = lerp(brand, Color.Black, 0.35f)
    val ground = Color(0xFFF4F7F6)
    return lightColorScheme(
        primary = brand, onPrimary = textOn(brand), primaryContainer = container, onPrimaryContainer = onContainer,
        secondaryContainer = container, onSecondaryContainer = onContainer, tertiary = Color(0xFF7A5200),
        background = ground, surface = ground, surfaceContainerLowest = Color.White, surfaceContainerLow = Color.White, surfaceContainer = Color.White,
        surfaceContainerHigh = Color.White, surfaceContainerHighest = Color.White, onSurface = Color(0xFF1C2321), onBackground = Color(0xFF1C2321),
        onSurfaceVariant = Color(0xFF51605B), outline = Color(0xFF7B8985), outlineVariant = Color(0xFFD5DEDB),
    )
}
