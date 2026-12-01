package de.therapano.admin.ui

import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.CloudOff
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import de.therapano.admin.data.Point
import de.therapano.admin.data.moneyShort
import de.therapano.admin.data.statusDe

sealed interface UiState<out T> {
    data object Loading : UiState<Nothing>
    data class Error(val msg: String) : UiState<Nothing>
    data class Data<T>(val v: T) : UiState<T>
}

@Composable
fun Modifier.card(radius: Dp = 22.dp, padding: Dp = 0.dp, onClick: (() -> Unit)? = null): Modifier {
    val p = P.c
    val shape = RoundedCornerShape(radius)
    var m = this.clip(shape).background(p.card).border(1.dp, p.line, shape)
    if (onClick != null) m = m.clickable(onClick = onClick)
    return m.padding(padding)
}

@Composable
fun SectionTitle(text: String, modifier: Modifier = Modifier, trailing: (@Composable () -> Unit)? = null) {
    Row(modifier.fillMaxWidth().padding(horizontal = 4.dp), verticalAlignment = Alignment.CenterVertically) {
        Text(text, style = MaterialTheme.typography.titleMedium, color = P.c.tx, modifier = Modifier.weight(1f))
        trailing?.invoke()
    }
}

@Composable
fun StatusPill(status: String, label: String = statusDe(status)) {
    val c = statusColor(P.c, status)
    Box(Modifier.clip(RoundedCornerShape(50)).background(c.copy(alpha = .16f)).padding(horizontal = 10.dp, vertical = 4.dp)) {
        Text(label, color = c, fontSize = 11.sp, fontWeight = FontWeight.Bold)
    }
}

@Composable
fun IconChip(icon: ImageVector, tint: Color, size: Dp = 40.dp) {
    Box(Modifier.size(size).clip(RoundedCornerShape(size / 3)).background(tint.copy(alpha = .15f)), contentAlignment = Alignment.Center) {
        Icon(icon, null, tint = tint, modifier = Modifier.size(size * 0.55f))
    }
}

@Composable
fun Avatar(text: String, size: Dp = 44.dp, tint: Color = P.c.accent) {
    Box(Modifier.size(size).clip(CircleShape).background(Brush.linearGradient(listOf(tint.copy(alpha = .35f), tint.copy(alpha = .15f)))).border(1.dp, tint.copy(alpha = .4f), CircleShape),
        contentAlignment = Alignment.Center) {
        Text(text.trim().take(1).uppercase().ifBlank { "?" }, color = tint, fontWeight = FontWeight.ExtraBold, fontSize = (size.value * 0.4).sp)
    }
}

/** Zahl, die beim Erscheinen hochzählt. */
@Composable
fun CountUp(value: Double, format: (Double) -> String, modifier: Modifier = Modifier, style: androidx.compose.ui.text.TextStyle = MaterialTheme.typography.headlineMedium, color: Color = P.c.tx) {
    val anim = remember { Animatable(0f) }
    LaunchedEffect(value) { anim.animateTo(1f, tween(900, easing = FastOutSlowInEasing)) }
    Text(format(value * anim.value), modifier, style = style, color = color)
}

@Composable
fun Skeleton(modifier: Modifier = Modifier, radius: Dp = 16.dp) {
    val t = rememberInfiniteTransition(label = "sk")
    val a by t.animateFloat(.35f, .75f, infiniteRepeatable(tween(900, easing = LinearEasing), RepeatMode.Reverse), label = "a")
    Box(modifier.clip(RoundedCornerShape(radius)).background(P.c.line.copy(alpha = a)))
}

@Composable
fun LoadingList(rows: Int = 5) {
    Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
        repeat(rows) { Skeleton(Modifier.fillMaxWidth().height(72.dp), 20.dp) }
    }
}

@Composable
fun ErrorView(msg: String, onRetry: () -> Unit) {
    Column(Modifier.fillMaxSize().padding(32.dp), horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Center) {
        Box(Modifier.size(88.dp).clip(CircleShape).background(P.c.accent.copy(alpha = .12f)), contentAlignment = Alignment.Center) {
            Icon(Icons.Rounded.CloudOff, null, tint = P.c.accent, modifier = Modifier.size(40.dp))
        }
        Spacer(Modifier.height(18.dp))
        Text("Das hat nicht geklappt", style = MaterialTheme.typography.titleLarge, color = P.c.tx)
        Spacer(Modifier.height(6.dp))
        Text(msg, color = P.c.tx2, textAlign = TextAlign.Center, style = MaterialTheme.typography.bodyMedium)
        Spacer(Modifier.height(20.dp))
        GradientButton("Erneut versuchen", onRetry)
    }
}

@Composable
fun EmptyView(title: String, text: String, icon: ImageVector) {
    Column(Modifier.fillMaxWidth().padding(36.dp), horizontalAlignment = Alignment.CenterHorizontally) {
        Box(Modifier.size(76.dp).clip(CircleShape).background(P.c.brandSoft), contentAlignment = Alignment.Center) {
            Icon(icon, null, tint = P.c.accent, modifier = Modifier.size(34.dp))
        }
        Spacer(Modifier.height(14.dp))
        Text(title, style = MaterialTheme.typography.titleMedium, color = P.c.tx)
        Spacer(Modifier.height(4.dp))
        Text(text, color = P.c.tx2, textAlign = TextAlign.Center, style = MaterialTheme.typography.bodyMedium)
    }
}

@Composable
fun GradientButton(text: String, onClick: () -> Unit, modifier: Modifier = Modifier, enabled: Boolean = true, loading: Boolean = false) {
    Box(modifier.height(50.dp).clip(RoundedCornerShape(16.dp))
        .background(if (enabled) P.c.brand else Brush.linearGradient(listOf(P.c.line, P.c.line)))
        .clickable(enabled = enabled && !loading, onClick = onClick).padding(horizontal = 26.dp), contentAlignment = Alignment.Center) {
        if (loading) androidx.compose.material3.CircularProgressIndicator(Modifier.size(22.dp), color = Color(0xFF06101F), strokeWidth = 2.5.dp)
        else Text(text, color = if (enabled) Color(0xFF06101F) else P.c.tx3, fontWeight = FontWeight.ExtraBold, fontSize = 15.sp)
    }
}

// ── Diagramme (eigene Canvas-Zeichnung, animiert) ───────────────────────────
@Composable
fun LineChart(points: List<Point>, modifier: Modifier = Modifier, height: Dp = 150.dp, money: Boolean = true) {
    val p = P.c
    val prog = remember { Animatable(0f) }
    LaunchedEffect(points) { prog.snapTo(0f); prog.animateTo(1f, tween(1100, easing = FastOutSlowInEasing)) }
    val max = (points.maxOfOrNull { it.value } ?: 1.0).coerceAtLeast(1.0)
    Column(modifier) {
        Canvas(Modifier.fillMaxWidth().height(height)) {
            if (points.size < 2) return@Canvas
            val w = size.width; val h = size.height - 8.dp.toPx()
            val dx = w / (points.size - 1)
            fun y(v: Double) = (h - (v / max * h * 0.9)).toFloat() + 4.dp.toPx()
            for (g in 0..3) { val yy = h * g / 3f + 4.dp.toPx(); drawLine(p.line, Offset(0f, yy), Offset(w, yy), 1f) }
            val line = Path(); val area = Path()
            points.forEachIndexed { i, pt ->
                val x = i * dx; val yy = y(pt.value)
                if (i == 0) { line.moveTo(x, yy); area.moveTo(x, h + 4.dp.toPx()); area.lineTo(x, yy) }
                else { val px = (i - 1) * dx; val py = y(points[i - 1].value); val cx = (px + x) / 2; line.cubicTo(cx, py, cx, yy, x, yy); area.cubicTo(cx, py, cx, yy, x, yy) }
            }
            area.lineTo(w, h + 4.dp.toPx()); area.close()
            val clipW = w * prog.value
            drawContext.canvas.save(); drawContext.canvas.clipRect(0f, 0f, clipW, size.height)
            run {
                drawPath(area, Brush.verticalGradient(listOf(p.accent2.copy(alpha = .32f), Color.Transparent)))
                drawPath(line, Brush.horizontalGradient(listOf(p.accent2, p.teal)), style = Stroke(3.5.dp.toPx(), cap = StrokeCap.Round))
            }
            drawContext.canvas.restore()
            val last = points.last(); val lx = (points.size - 1) * dx
            if (prog.value > 0.98f) { drawCircle(p.teal.copy(alpha = .25f), 9.dp.toPx(), Offset(lx, y(last.value))); drawCircle(p.teal, 4.5.dp.toPx(), Offset(lx, y(last.value))) }
        }
        Row(Modifier.fillMaxWidth().padding(top = 6.dp), horizontalArrangement = Arrangement.SpaceBetween) {
            points.filterIndexed { i, _ -> i % 3 == 0 || i == points.lastIndex }.forEach { Text(it.label, color = p.tx3, fontSize = 10.sp) }
        }
    }
}

@Composable
fun BarChart(points: List<Point>, modifier: Modifier = Modifier, height: Dp = 130.dp) {
    val p = P.c
    val prog = remember { Animatable(0f) }
    LaunchedEffect(points) { prog.snapTo(0f); prog.animateTo(1f, tween(900, easing = FastOutSlowInEasing)) }
    val max = (points.maxOfOrNull { it.value } ?: 1.0).coerceAtLeast(1.0)
    Column(modifier) {
        Canvas(Modifier.fillMaxWidth().height(height)) {
            if (points.isEmpty()) return@Canvas
            val gap = 6.dp.toPx(); val bw = (size.width - gap * (points.size - 1)) / points.size
            points.forEachIndexed { i, pt ->
                val bh = (pt.value / max * size.height * 0.92).toFloat() * prog.value
                val x = i * (bw + gap)
                drawRoundRect(p.line.copy(alpha = .5f), Offset(x, 0f), Size(bw, size.height), androidx.compose.ui.geometry.CornerRadius(7.dp.toPx()))
                if (bh > 0.5f) drawRoundRect(Brush.verticalGradient(listOf(p.teal, p.accent2), startY = size.height - bh, endY = size.height),
                    Offset(x, size.height - bh), Size(bw, bh), androidx.compose.ui.geometry.CornerRadius(7.dp.toPx()))
            }
        }
        Row(Modifier.fillMaxWidth().padding(top = 6.dp), horizontalArrangement = Arrangement.SpaceBetween) {
            points.filterIndexed { i, _ -> i % 3 == 0 || i == points.lastIndex }.forEach { Text(it.label, color = p.tx3, fontSize = 10.sp) }
        }
    }
}

@Composable
fun Donut(points: List<Point>, colors: List<Color>, modifier: Modifier = Modifier, size: Dp = 120.dp, center: String = "") {
    val prog = remember { Animatable(0f) }
    LaunchedEffect(points) { prog.snapTo(0f); prog.animateTo(1f, tween(1000, easing = FastOutSlowInEasing)) }
    val total = points.sumOf { it.value }.coerceAtLeast(1.0)
    Box(modifier.size(size), contentAlignment = Alignment.Center) {
        Canvas(Modifier.fillMaxSize()) {
            val sw = 16.dp.toPx(); val inset = sw / 2
            var start = -90f
            points.forEachIndexed { i, pt ->
                val sweep = (pt.value / total * 360f).toFloat() * prog.value
                drawArc(colors[i % colors.size], start, (sweep - 2f).coerceAtLeast(0f), false, Offset(inset, inset), Size(this.size.width - sw, this.size.height - sw), style = Stroke(sw, cap = StrokeCap.Round))
                start += sweep
            }
        }
        if (center.isNotBlank()) Text(center, style = MaterialTheme.typography.titleLarge, color = P.c.tx)
    }
}

@Composable
fun Legend(points: List<Point>, colors: List<Color>, labelOf: (String) -> String = { it }) {
    Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
        points.forEachIndexed { i, pt ->
            Row(verticalAlignment = Alignment.CenterVertically) {
                Box(Modifier.size(9.dp).clip(CircleShape).background(colors[i % colors.size])); Spacer(Modifier.width(8.dp))
                Text(labelOf(pt.label), color = P.c.tx2, fontSize = 13.sp, modifier = Modifier.weight(1f)); Spacer(Modifier.width(10.dp))
                Text(pt.value.toInt().toString(), color = P.c.tx, fontWeight = FontWeight.Bold, fontSize = 13.sp)
            }
        }
    }
}

fun moneyAxis(v: Double) = moneyShort(v)
