package de.therapano.admin.ui

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Shapes
import androidx.compose.material3.Typography
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

@Immutable
class Palette(
    val bg: Color, val surface: Color, val card: Color, val line: Color, val tx: Color, val tx2: Color, val tx3: Color,
    val accent: Color, val accent2: Color, val teal: Color, val amber: Color, val red: Color, val green: Color, val dark: Boolean,
) {
    val brand get() = Brush.linearGradient(listOf(accent2, teal))
    val brandSoft get() = Brush.linearGradient(listOf(accent.copy(alpha = .22f), teal.copy(alpha = .16f)))
}

val DarkPalette = Palette(
    bg = Color(0xFF07090F), surface = Color(0xFF0D1220), card = Color(0xFF131A2D), line = Color(0xFF212B46),
    tx = Color(0xFFECF0FB), tx2 = Color(0xFF9DB0CE), tx3 = Color(0xFF6C7DA0),
    accent = Color(0xFF818CF8), accent2 = Color(0xFF4F8CFF), teal = Color(0xFF2DD4BF), amber = Color(0xFFFBBF24),
    red = Color(0xFFF87171), green = Color(0xFF34D399), dark = true,
)
val LightPalette = Palette(
    bg = Color(0xFFF2F4FB), surface = Color(0xFFFFFFFF), card = Color(0xFFFFFFFF), line = Color(0xFFE1E6F2),
    tx = Color(0xFF0F172A), tx2 = Color(0xFF52607A), tx3 = Color(0xFF8592AC),
    accent = Color(0xFF4F46E5), accent2 = Color(0xFF2563EB), teal = Color(0xFF0D9488), amber = Color(0xFFB45309),
    red = Color(0xFFDC2626), green = Color(0xFF059669), dark = false,
)

val LocalPalette = staticCompositionLocalOf { DarkPalette }
object P { val c: Palette @Composable get() = LocalPalette.current }

private val Sans = FontFamily.SansSerif
private fun t(size: Int, w: FontWeight, ls: Double = 0.0, lh: Int = 0) =
    TextStyle(fontFamily = Sans, fontSize = size.sp, fontWeight = w, letterSpacing = ls.sp, lineHeight = if (lh == 0) (size * 1.3).sp else lh.sp)

private val Type = Typography(
    displayLarge = t(44, FontWeight.ExtraBold, -1.2), headlineLarge = t(30, FontWeight.ExtraBold, -0.8), headlineMedium = t(24, FontWeight.ExtraBold, -0.5),
    titleLarge = t(20, FontWeight.Bold, -0.3), titleMedium = t(16, FontWeight.Bold, -0.1), titleSmall = t(14, FontWeight.SemiBold),
    bodyLarge = t(16, FontWeight.Normal, 0.0, 23), bodyMedium = t(14, FontWeight.Normal, 0.0, 20), bodySmall = t(12, FontWeight.Normal, 0.0, 16),
    labelLarge = t(14, FontWeight.SemiBold), labelMedium = t(12, FontWeight.SemiBold, 0.3), labelSmall = t(10, FontWeight.Bold, 0.8),
)

@Composable
fun AdminTheme(dark: Boolean = isSystemInDarkTheme(), content: @Composable () -> Unit) {
    val p = if (dark) DarkPalette else LightPalette
    val scheme = if (dark) darkColorScheme(primary = p.accent, onPrimary = Color(0xFF06101F), secondary = p.teal, background = p.bg, surface = p.surface,
        onSurface = p.tx, onBackground = p.tx, surfaceVariant = p.card, onSurfaceVariant = p.tx2, outline = p.line, error = p.red)
    else lightColorScheme(primary = p.accent, onPrimary = Color.White, secondary = p.teal, background = p.bg, surface = p.surface,
        onSurface = p.tx, onBackground = p.tx, surfaceVariant = p.card, onSurfaceVariant = p.tx2, outline = p.line, error = p.red)
    androidx.compose.runtime.CompositionLocalProvider(LocalPalette provides p) {
        MaterialTheme(colorScheme = scheme, typography = Type, shapes = Shapes(
            extraSmall = androidx.compose.foundation.shape.RoundedCornerShape(8.dp), small = androidx.compose.foundation.shape.RoundedCornerShape(12.dp),
            medium = androidx.compose.foundation.shape.RoundedCornerShape(16.dp), large = androidx.compose.foundation.shape.RoundedCornerShape(22.dp),
            extraLarge = androidx.compose.foundation.shape.RoundedCornerShape(28.dp)), content = content)
    }
}

fun statusColor(p: Palette, s: String): Color = when (s) {
    "active", "paid", "resolved" -> p.green
    "trial", "trialing", "in_progress" -> p.accent
    "pending", "open", "draft" -> p.amber
    "suspended", "overdue" -> p.red
    "paused" -> p.accent2
    else -> p.tx3
}
