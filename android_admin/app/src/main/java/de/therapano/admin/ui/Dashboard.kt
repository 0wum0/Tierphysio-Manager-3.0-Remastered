package de.therapano.admin.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Business
import androidx.compose.material.icons.rounded.Chat
import androidx.compose.material.icons.rounded.HourglassBottom
import androidx.compose.material.icons.rounded.Payments
import androidx.compose.material.icons.rounded.PersonAdd
import androidx.compose.material.icons.rounded.TrendingUp
import androidx.compose.material.icons.rounded.Warning
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import de.therapano.admin.data.Api
import de.therapano.admin.data.Dashboard
import de.therapano.admin.data.Point
import de.therapano.admin.data.Store
import de.therapano.admin.data.dateDe
import de.therapano.admin.data.money
import de.therapano.admin.data.num
import de.therapano.admin.data.statusDe
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

@Composable
fun DashboardScreen(onTenant: (Int) -> Unit, onTenants: (String) -> Unit, onSupport: () -> Unit, onSettings: () -> Unit) {
    val l = rememberLoader { Api.dashboard() }
    LoaderBox(l, skeleton = { DashSkeleton() }) { d -> DashContent(d, onTenant, onTenants, onSupport, onSettings) }
}

@Composable
private fun DashSkeleton() {
    Column(Modifier.statusBarsPadding().padding(16.dp), verticalArrangement = Arrangement.spacedBy(14.dp)) {
        Skeleton(Modifier.fillMaxWidth().height(60.dp)); Skeleton(Modifier.fillMaxWidth().height(170.dp), 28.dp)
        Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) { Skeleton(Modifier.weight(1f).height(110.dp), 22.dp); Skeleton(Modifier.weight(1f).height(110.dp), 22.dp) }
        Skeleton(Modifier.fillMaxWidth().height(200.dp), 22.dp)
    }
}

private val donutColors @Composable get() = listOf(P.c.accent2, P.c.teal, P.c.accent, P.c.amber, P.c.red, P.c.green)

@Composable
private fun DashContent(d: Dashboard, onTenant: (Int) -> Unit, onTenants: (String) -> Unit, onSupport: () -> Unit, onSettings: () -> Unit) {
    val p = P.c; val s = d.stats
    val hello = remember2 { val h = java.util.Calendar.getInstance().get(java.util.Calendar.HOUR_OF_DAY); if (h < 11) "Guten Morgen" else if (h < 18) "Hallo" else "Guten Abend" }
    LazyColumn(Modifier.fillMaxSize().statusBarsPadding(), contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 12.dp, bottom = 120.dp), verticalArrangement = Arrangement.spacedBy(14.dp)) {
        item {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f)) {
                    Text("$hello, ${Store.adminName.substringBefore(' ').ifBlank { "Admin" }}", style = MaterialTheme.typography.headlineMedium, color = p.tx)
                    Text(SimpleDateFormat("EEEE, d. MMMM", Locale.GERMANY).format(Date()), color = p.tx2, style = MaterialTheme.typography.bodyMedium)
                }
                Box(Modifier.clickable(onClick = onSettings)) { Avatar(Store.adminName, 46.dp) }
            }
        }
        item {
            Column(Modifier.fillMaxWidth().clip(RoundedCornerShape(28.dp)).background(Brush.linearGradient(listOf(Color(0xFF3B5BDB), Color(0xFF4F8CFF), Color(0xFF2DD4BF)))).padding(22.dp)) {
                Text("WIEDERKEHRENDER UMSATZ / MONAT", color = Color.White.copy(alpha = .78f), fontSize = 11.sp, fontWeight = FontWeight.Bold, letterSpacing = 1.sp)
                Spacer(Modifier.height(6.dp))
                CountUp(s.mrr, ::money, style = MaterialTheme.typography.displayLarge, color = Color.White)
                Spacer(Modifier.height(12.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                    HeroChip("Jahr", money(s.arr)); HeroChip("Bezahlt (Monat)", money(s.paidThisMonth))
                }
            }
        }
        item {
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                Kpi("Praxen", s.total.toDouble(), Icons.Rounded.Business, p.accent2, "+${s.newThisMonth} im Monat", Modifier.weight(1f)) { onTenants("") }
                Kpi("Zahlende Kunden", s.activeSubs.toDouble(), Icons.Rounded.Payments, p.green, "${s.trial} in Testphase", Modifier.weight(1f)) { onTenants("active") }
            }
        }
        item {
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                Kpi("Testphase", s.trial.toDouble(), Icons.Rounded.HourglassBottom, p.accent, "${s.trialExpiring} enden bald", Modifier.weight(1f)) { onTenants("trial") }
                Kpi("Support offen", s.openFeedback.toDouble(), Icons.Rounded.Chat, p.amber, "${s.unreadFeedback} ungelesen", Modifier.weight(1f), onSupport)
            }
        }
        if (s.pending > 0) item { Alert(Icons.Rounded.PersonAdd, p.accent2, "${s.pending} ${if (s.pending == 1) "Registrierung wartet" else "Registrierungen warten"} auf Freigabe", "Ansehen") { onTenants("pending") } }
        if (s.suspended > 0) item { Alert(Icons.Rounded.Warning, p.red, "${s.suspended} ${if (s.suspended == 1) "Praxis ist" else "Praxen sind"} gesperrt", "Ansehen") { onTenants("suspended") } }
        if (d.trials.isNotEmpty()) item {
            Column(Modifier.fillMaxWidth().card(22.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                Text("Testphase endet bald", style = MaterialTheme.typography.titleMedium, color = p.tx)
                d.trials.forEach { (name, days) ->
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text(name, color = p.tx, modifier = Modifier.weight(1f), maxLines = 1)
                        Text(if (days <= 0) "heute" else if (days == 1) "morgen" else "in $days Tagen", color = if (days <= 2) p.red else p.amber, fontWeight = FontWeight.Bold, fontSize = 13.sp)
                    }
                }
            }
        }
        item {
            Column(Modifier.fillMaxWidth().card(24.dp, 18.dp)) {
                Row(verticalAlignment = Alignment.CenterVertically) { IconChip(Icons.Rounded.TrendingUp, p.accent2, 34.dp); Spacer(Modifier.width(10.dp))
                    Column { Text("Umsatzverlauf", style = MaterialTheme.typography.titleMedium, color = p.tx); Text("Letzte 12 Monate · aktive Abos", color = p.tx2, fontSize = 12.sp) } }
                Spacer(Modifier.height(14.dp)); LineChart(d.revenue)
            }
        }
        item {
            Column(Modifier.fillMaxWidth().card(24.dp, 18.dp)) {
                Row(verticalAlignment = Alignment.CenterVertically) { IconChip(Icons.Rounded.PersonAdd, p.teal, 34.dp); Spacer(Modifier.width(10.dp))
                    Column { Text("Neuregistrierungen", style = MaterialTheme.typography.titleMedium, color = p.tx); Text("Neue Praxen pro Monat", color = p.tx2, fontSize = 12.sp) } }
                Spacer(Modifier.height(14.dp)); BarChart(d.registrations)
            }
        }
        item {
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                DonutCard("Tarife", d.plans, Modifier.weight(1f))
                DonutCard("Status", d.statuses, Modifier.weight(1f), ::statusDe)
            }
        }
        item { SectionTitle("Neueste Praxen") }
        items(d.recent) { t -> TenantCard(t) { onTenant(t.id) } }
    }
}

@Composable private fun <T> remember2(f: () -> T): T = androidx.compose.runtime.remember { f() }

@Composable
private fun HeroChip(label: String, value: String) {
    Column(Modifier.clip(RoundedCornerShape(14.dp)).background(Color.White.copy(alpha = .16f)).padding(horizontal = 12.dp, vertical = 8.dp)) {
        Text(label, color = Color.White.copy(alpha = .75f), fontSize = 11.sp); Text(value, color = Color.White, fontWeight = FontWeight.Bold, fontSize = 15.sp)
    }
}

@Composable
private fun Kpi(label: String, value: Double, icon: ImageVector, tint: Color, sub: String, modifier: Modifier, onClick: () -> Unit) {
    Column(modifier.card(22.dp, 16.dp, onClick)) {
        IconChip(icon, tint, 38.dp); Spacer(Modifier.height(12.dp))
        CountUp(value, { num(it.toInt()) }, style = MaterialTheme.typography.headlineMedium)
        Text(label, color = P.c.tx, fontWeight = FontWeight.SemiBold, fontSize = 13.sp); Text(sub, color = P.c.tx2, fontSize = 12.sp)
    }
}

@Composable
private fun Alert(icon: ImageVector, tint: Color, text: String, action: String, onClick: () -> Unit) {
    Row(Modifier.fillMaxWidth().clip(RoundedCornerShape(18.dp)).background(tint.copy(alpha = .13f)).clickable(onClick = onClick).padding(14.dp), verticalAlignment = Alignment.CenterVertically) {
        Icon(icon, null, tint = tint); Spacer(Modifier.width(12.dp))
        Text(text, color = P.c.tx, modifier = Modifier.weight(1f), fontWeight = FontWeight.SemiBold, fontSize = 14.sp)
        Text(action, color = tint, fontWeight = FontWeight.Bold, fontSize = 13.sp)
    }
}

@Composable
private fun DonutCard(title: String, pts: List<Point>, modifier: Modifier, labelOf: (String) -> String = { it }) {
    Column(modifier.card(24.dp, 16.dp), horizontalAlignment = Alignment.CenterHorizontally) {
        Text(title, style = MaterialTheme.typography.titleMedium, color = P.c.tx, modifier = Modifier.align(Alignment.Start))
        Spacer(Modifier.height(12.dp))
        Donut(pts, donutColors, size = 112.dp, center = num(pts.sumOf { it.value }.toInt()))
        Spacer(Modifier.height(14.dp)); Legend(pts, donutColors, labelOf)
    }
}

@Composable
fun TenantCard(t: de.therapano.admin.data.TenantRow, onClick: () -> Unit) {
    val p = P.c; val warn = t.status == "suspended" || t.status == "cancelled"
    Row(Modifier.fillMaxWidth().card(22.dp, 0.dp, onClick).background(if (warn) statusColor(p, t.status).copy(alpha = .06f) else Color.Transparent), verticalAlignment = Alignment.CenterVertically) {
        if (warn) Box(Modifier.width(4.dp).height(72.dp).background(statusColor(p, t.status)))
        Row(Modifier.padding(14.dp).weight(1f), verticalAlignment = Alignment.CenterVertically) {
            Avatar(t.name, 46.dp, statusColor(p, t.status))
            Spacer(Modifier.width(12.dp))
            Column(Modifier.weight(1f)) {
                Text(t.name, color = p.tx, fontWeight = FontWeight.Bold, fontSize = 15.sp, maxLines = 1)
                Text(listOf(t.owner, t.city).filter { it.isNotBlank() }.joinToString(" · "), color = p.tx2, fontSize = 12.sp, maxLines = 1)
                Spacer(Modifier.height(6.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(6.dp), verticalAlignment = Alignment.CenterVertically) {
                    StatusPill(t.status); t.plan?.let { Text(it, color = p.tx3, fontSize = 11.sp, fontWeight = FontWeight.SemiBold) }
                }
            }
            Text(dateDe(t.createdAt).take(6), color = p.tx3, fontSize = 11.sp)
        }
    }
}
